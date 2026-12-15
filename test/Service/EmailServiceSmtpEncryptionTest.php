<?php

// test/Service/EmailServiceSmtpEncryptionTest.php
// Proves every SMTP connection EmailService opens is encrypted unless the config explicitly opts out
// with ALLOW_UNENCRYPTED_SMTP => true: STARTTLS is required (the send fails instead of going plaintext),
// SECURE 'ssl' or port 465 gives implicit TLS, and certificate verification is never turned off.
// The hole: the config path left SMTPSecure empty unless SECURE was set and relied on SMTPAutoTLS, and
// SmtpAccount(isTls: false) set SMTPAutoTLS off, so a man in the middle could strip STARTTLS (or there
// was none) and read the SMTP login in clear text.
// RELEVANT FILES: src/Service/EmailService.php, src/Entity/SmtpAccount.php, config/solcre_email_schedule.local.php.dist, README.md

namespace SolcreFrameworkTest;

use Doctrine\ORM\EntityManager;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Solcre\EmailSchedule\Entity\EmailAddress;
use Solcre\EmailSchedule\Entity\SmtpAccount;
use Solcre\EmailSchedule\Interfaces\TemplateInterface;
use Solcre\EmailSchedule\Service\EmailService;
use Solcre\EmailSchedule\Service\ScheduleEmailService;

class EmailServiceSmtpEncryptionTest extends TestCase
{
    private function sendWith(array $smtpCredentials, ?SmtpAccount $account = null, bool $allowUnencrypted = false): PHPMailer
    {
        $mailer = $this->getMockBuilder(PHPMailer::class)->onlyMethods(['send'])->getMock();
        $mailer->method('send')->willReturn(true);
        $configuration = ['solcre_email_schedule' => ['SMTP_CREDENTIALS' => $smtpCredentials + [
            'ACTIVE'   => 1,
            'HOST'     => 'smtp.example.com',
            'USERNAME' => 'user',
            'PASSWORD' => 'secret',
            'PORT'     => 587,
            'DEBUG'    => 0,
        ]]];
        if ($allowUnencrypted) {
            $configuration['solcre_email_schedule']['ALLOW_UNENCRYPTED_SMTP'] = true;
        }
        $service = new EmailService(
            $mailer,
            $configuration,
            new ScheduleEmailService($this->createMock(EntityManager::class)),
            $this->createMock(TemplateInterface::class),
            null
        );
        if ($account !== null) {
            $service->setSmtpAccount($account);
        }

        $service->send(
            new EmailAddress('from@example.com', null, EmailService::TYPE_FROM),
            [new EmailAddress('to@example.com', null, EmailService::TYPE_TO)],
            'subject',
            '<p>body</p>'
        );

        return $mailer;
    }

    private static function assertVerifiesCertificates(PHPMailer $mailer): void
    {
        $options = $mailer->SMTPOptions['ssl'] ?? [];
        foreach (['verify_peer', 'verify_peer_name'] as $option) {
            self::assertNotFalse($options[$option] ?? true, $option . ' must stay on');
        }
        self::assertNotTrue($options['allow_self_signed'] ?? false, 'allow_self_signed must stay off');
    }

    public function testConfigWithoutSecureRequiresStartTls(): void
    {
        $mailer = $this->sendWith([]);

        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $mailer->SMTPSecure);
        self::assertVerifiesCertificates($mailer);
    }

    public function testConfigWithEmptySecureRequiresStartTls(): void
    {
        $mailer = $this->sendWith(['SECURE' => '']);

        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $mailer->SMTPSecure);
    }

    public function testConfigWithSslSecureUsesImplicitTls(): void
    {
        $mailer = $this->sendWith(['SECURE' => 'ssl']);

        self::assertSame(PHPMailer::ENCRYPTION_SMTPS, $mailer->SMTPSecure);
        self::assertVerifiesCertificates($mailer);
    }

    public function testConfigOnPort465UsesImplicitTls(): void
    {
        $mailer = $this->sendWith(['PORT' => 465]);

        self::assertSame(PHPMailer::ENCRYPTION_SMTPS, $mailer->SMTPSecure);
    }

    public function testConfigOptOutAllowsPlaintext(): void
    {
        $mailer = $this->sendWith(['SECURE' => ''], null, true);

        self::assertSame('', $mailer->SMTPSecure);
    }

    public function testConfigOptOutStillHonoursAnExplicitSecure(): void
    {
        $mailer = $this->sendWith(['SECURE' => 'tls'], null, true);

        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $mailer->SMTPSecure);
    }

    public function testSmtpAccountRequiresStartTls(): void
    {
        $mailer = $this->sendWith([], new SmtpAccount('smtp.tenant.example', 'user', 'secret', 587));

        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $mailer->SMTPSecure);
        self::assertVerifiesCertificates($mailer);
    }

    public function testSmtpAccountOnPort465UsesImplicitTls(): void
    {
        $mailer = $this->sendWith([], new SmtpAccount('smtp.tenant.example', 'user', 'secret', 465));

        self::assertSame(PHPMailer::ENCRYPTION_SMTPS, $mailer->SMTPSecure);
    }

    public function testSmtpAccountWithoutTlsStillRequiresStartTlsWithoutTheOptOut(): void
    {
        $mailer = $this->sendWith([], new SmtpAccount('smtp.tenant.example', 'user', 'secret', 587, false));

        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $mailer->SMTPSecure);
    }

    public function testSmtpAccountWithoutTlsAndTheOptOutAllowsPlaintext(): void
    {
        $mailer = $this->sendWith([], new SmtpAccount('smtp.tenant.example', 'user', 'secret', 25, false), true);

        self::assertSame('', $mailer->SMTPSecure);
        self::assertFalse($mailer->SMTPAutoTLS);
    }

    public function testConfigSecureIsCaseInsensitive(): void
    {
        $mailer = $this->sendWith(['SECURE' => 'SSL']);

        self::assertSame(PHPMailer::ENCRYPTION_SMTPS, $mailer->SMTPSecure);
    }
}
