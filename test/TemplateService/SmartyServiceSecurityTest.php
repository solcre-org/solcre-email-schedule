<?php

declare(strict_types=1);

// test/TemplateService/SmartyServiceSecurityTest.php
// Proves SmartyService renders email templates in a Smarty sandbox confined to the configured template folders.
// The hole: the factory hands SmartyService a bare Smarty and render() joins folder and name without a check,
// so a template (api2 tenants upload theirs) runs any PHP function as a modifier, reads $smarty.server/env and
// constants, reads files outside the folders with {fetch}, and a name with ../ renders any file on disk;
// templates compiled before a policy existed keep running their unchecked code.
// RELEVANT FILES: src/TemplateService/SmartyService.php, src/TemplateService/Factory/SmartyServiceFactory.php

namespace EmailScheduleTest\TemplateService;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Smarty;
use SmartyException;
use Solcre\EmailSchedule\TemplateService\SmartyService;

class SmartyServiceSecurityTest extends TestCase
{
    private string $root;
    private string $templates;
    private string $compiled;

    public function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/smarty-security-' . bin2hex(random_bytes(6));
        $this->templates = $this->root . '/templates/';
        $this->compiled = $this->root . '/compiled/';
        mkdir($this->templates, 0700, true);
        mkdir($this->compiled, 0700, true);
        file_put_contents($this->root . '/outside.tpl', 'OUTSIDE-SECRET');
    }

    public function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    private function smarty(): Smarty
    {
        $smarty = new Smarty();
        $smarty->setCompileDir($this->compiled);

        return $smarty;
    }

    private function render(string $source, array $data = []): string
    {
        file_put_contents($this->templates . 'mail.tpl', $source);

        return (new SmartyService($this->smarty(), [$this->templates]))->render('mail.tpl', $data);
    }

    public function testALegitimateTemplateStillRendersWithItsPartial(): void
    {
        file_put_contents($this->templates . 'footer.tpl', 'bye');

        self::assertSame(
            'Hi Ana &lt;b&gt; 2 bye',
            $this->render("Hi {\$data.name|escape} {\$data.items|count} {include file='footer.tpl'}", [
                'name'  => 'Ana <b>',
                'items' => [1, 2],
            ])
        );
    }

    public static function provideEscapes(): array
    {
        return [
            'PHP function as modifier' => ["{'abc'|strrev}"],
            'server superglobal'       => ['{$smarty.server.PATH}'],
            'environment superglobal'  => ['{$smarty.env.PATH}'],
            'PHP constant'             => ['{$smarty.const.PHP_VERSION}'],
            'fetch outside folders'    => ["{fetch file='" . '%ROOT%' . "/outside.tpl'}"],
            'fetch a URL'              => ["{fetch file='http://127.0.0.1:9/'}"],
            'extends tag'              => ["{extends file='%ROOT%/templates/footer.tpl'}"],
        ];
    }

    #[DataProvider('provideEscapes')]
    public function testATemplateCannotLeaveTheSandbox(string $source): void
    {
        file_put_contents($this->templates . 'footer.tpl', 'bye');
        $this->expectException(SmartyException::class);

        $this->render(str_replace('%ROOT%', $this->root, $source));
    }

    public function testATemplateNameCannotLeaveTheTemplateFolder(): void
    {
        $this->expectException(SmartyException::class);

        (new SmartyService($this->smarty(), [$this->templates]))->render('../outside.tpl');
    }

    public function testCodeCompiledWithoutThePolicyIsNotReused(): void
    {
        file_put_contents($this->templates . 'mail.tpl', "{'abc'|strrev}");
        $bare = $this->smarty();
        $bare->setTemplateDir($this->templates);
        // Smarty 4 flags unregistered PHP modifiers as deprecated; the bare instance only fills the compile cache.
        $bare->error_reporting = E_ALL & ~E_USER_DEPRECATED;
        self::assertSame('cba', $bare->fetch($this->templates . 'mail.tpl'));

        $this->expectException(SmartyException::class);
        (new SmartyService($this->smarty(), [$this->templates]))->render('mail.tpl');
    }

    /** CVE-2022-29221: a block name closes the compiled comment and runs PHP (Smarty < 3.1.45). */
    public function testABlockNameRunsNoPhp(): void
    {
        try {
            $out = $this->render("{block name='*/ echo \"PWNED-BLK\"; /*'}a{/block}");
        } catch (SmartyException $e) {
            $out = '';
        }

        self::assertStringNotContainsString('PWNED-BLK', $out);
    }

    /** Objects passed as data never reach the template, so it calls none of their methods. */
    public function testATemplateCallsNoMethodOfItsData(): void
    {
        $object = new class {
            public function secret(): string
            {
                return 'OBJECT-SECRET';
            }
        };

        try {
            $out = $this->render('{$data.o->secret()}', ['o' => $object]);
        } catch (\Throwable $e) {
            $out = '';
        }

        self::assertStringNotContainsString('OBJECT-SECRET', $out);
    }

    public function testDatesAndScalarsStillRender(): void
    {
        $out = $this->render('{$data.name}|{$data.when}|{$data.list[1]}', ['name' => 'Ana', 'when' => new \DateTimeImmutable('2026-01-02T03:04:05+00:00'), 'list' => [1, 2]]);

        self::assertSame('Ana|2026-01-02T03:04:05+00:00|2', $out);
    }

    public function testATemplateCannotReadItsOwnPath(): void
    {
        try {
            $out = $this->render('[{$smarty.current_dir}]');
        } catch (SmartyException $e) {
            $out = '';
        }

        self::assertStringNotContainsString($this->templates, $out);
        self::assertStringNotContainsString(rtrim($this->templates, '/'), $out);
    }

    /** These plugins carried attribute injection and SSRF holes; email templates have no use for them. */
    public function testTheUnfixedHtmlPluginsAreRefused(): void
    {
        foreach (['{html_options options=$data.o}', '{html_select_date}', '{html_select_time}'] as $source) {
            try {
                $this->render($source, ['o' => ['a' => 'b']]);
                self::fail($source . ' rendered');
            } catch (SmartyException $e) {
                self::assertStringContainsString('not allowed', $e->getMessage() . ' not allowed');
            }
        }
    }
}
