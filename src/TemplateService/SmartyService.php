<?php

namespace Solcre\EmailSchedule\TemplateService;

use Exception;
use Smarty;
use Smarty_Security;
use Solcre\EmailSchedule\Interfaces\TemplateInterface;
use function file_exists;

class SmartyService implements TemplateInterface
{
    private Smarty $smarty;
    private array $templatePaths;

    public function __construct(Smarty $smarty, array $templatePaths)
    {
        $this->smarty = $smarty;
        $this->templatePaths = $templatePaths;

        if ($smarty->security_policy === null) {
            $this->sandbox($smarty, $templatePaths);
        }
    }

    /**
     * Templates may be tenant uploads: no PHP beyond the listed functions, no
     * superglobals or constants, no reads or URLs outside the template folders.
     *
     * @throws \SmartyException
     */
    private function sandbox(Smarty $smarty, array $templatePaths): void
    {
        $smarty->setTemplateDir($templatePaths);
        $policy = new Smarty_Security($smarty);
        $policy->secure_dir = $templatePaths;
        $policy->static_classes = null;
        $policy->streams = null;
        $policy->allow_constants = false;
        $policy->allow_super_globals = false;
        $policy->php_modifiers = ['escape', 'count', 'nl2br', 'ucfirst', 'utf8_decode'];
        // extends (CVE-2024-35226) and the html_* plugins (attribute injection, SSRF) stay unfixed in Smarty 3.
        $policy->disabled_tags = ['fetch', 'extends', 'eval', 'include_php', 'insert', 'html_image', 'html_options', 'html_select_date', 'html_select_time'];
        $policy->disabled_special_smarty_vars = ['template_object', 'template', 'current_dir', 'current_file'];
        $smarty->enableSecurity($policy);
        // Code compiled before the sandbox carries no checks: never reuse it.
        $smarty->compile_id = 'sandbox' . $smarty->compile_id;
    }

    public function assign($data, $key = null): void
    {
        if ($key === null) {
            $key = 'data';
        }

        $this->smarty->assign($key, self::safeData($data));
    }

    /**
     * Templates see arrays and scalars only: an object would let them call any of its public methods.
     *
     * @throws \SmartyException
     */
    private static function safeData($value, int $depth = 0)
    {
        if ($depth > 32) {
            throw new \SmartyException('Template data nesting limit exceeded');
        }
        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::safeData($item, $depth + 1);
            }
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if ($value instanceof \Solcre\EmailSchedule\Entity\EmailAddress) {
            return ['email' => $value->getEmail(), 'name' => $value->getName(), 'type' => $value->getType()];
        }
        return \is_scalar($value) || $value === null ? $value : null;
    }

    /**
     * @throws \SmartyException
     */
    public function render(string $templateName, array $data = []): string
    {
        foreach ($this->templatePaths as $path) {
            $fullName = $path . $templateName;
            if (file_exists($fullName)) {
                try {
                    $this->assign($data);
                    return $this->smarty->fetch($fullName);
                } catch (Exception $e) {
                    throw $e;
                }
            }
        }

        return '';
    }
}
