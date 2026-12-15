<?php

declare(strict_types=1);

namespace EmailScheduleTest\Transport;

use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Solcre\EmailSchedule\Entity\ScheduleEmail;
use Solcre\EmailSchedule\Exception\BaseException;
use Solcre\EmailSchedule\Service\EmailService;
use Solcre\EmailSchedule\Transport\SmtpTransport;

/**
 * Each send mails only its own recipients, and every SMTP connection is encrypted
 * unless the config opts out with ALLOW_UNENCRYPTED_SMTP.
 */
final class SmtpTransportTest extends TestCase
{
    private function transport(PHPMailer $mailer, array $smtp = [], bool $allowUnencrypted = false): SmtpTransport
    {
        $smtp += ['ACTIVE' => 1, 'HOST' => 'smtp.example.com', 'USERNAME' => 'user', 'PASSWORD' => 'secret', 'PORT' => 587, 'DEBUG' => 0];
        if ($allowUnencrypted) {
            $smtp['ALLOW_UNENCRYPTED_SMTP'] = true;
        }

        return new SmtpTransport($mailer, ['solcre_email_schedule' => ['transport' => ['smtp' => $smtp]]]);
    }

    private function mailer(bool ...$results): PHPMailer
    {
        $mailer = $this->getMockBuilder(PHPMailer::class)->onlyMethods(['send'])->getMock();
        $mailer->method('send')->willReturnOnConsecutiveCalls(...($results ?: [true]));

        return $mailer;
    }

    /** @param list<array{string, int}> $addresses */
    private static function email(array $addresses): ScheduleEmail
    {
        $email = new ScheduleEmail();
        $email->setEmailFrom(['email' => 'from@example.com', 'name' => 'From']);
        $email->setAddresses(array_map(static fn (array $a) => ['email' => $a[0], 'name' => null, 'type' => $a[1]], $addresses));
        $email->setCharset('UTF-8');
        $email->setAltText('body');
        $email->setSubject('subject');
        $email->setContent('<p>body</p>');

        return $email;
    }

    private static function emails(array $phpMailerAddresses): array
    {
        return array_map(static fn (array $address) => $address[0], array_values($phpMailerAddresses));
    }

    public function testASecondMailDoesNotCarryTheFirstMailsRecipients(): void
    {
        $mailer = $this->mailer(true, true);
        $transport = $this->transport($mailer);

        $transport->send(self::email([
            ['first-to@example.com', EmailService::TYPE_TO],
            ['first-cc@example.com', EmailService::TYPE_CC],
            ['first-bcc@example.com', EmailService::TYPE_BCC],
            ['first-reply@example.com', EmailService::TYPE_REPLAY_TO],
        ]));
        $transport->send(self::email([['second-to@example.com', EmailService::TYPE_TO]]));

        self::assertSame(['second-to@example.com'], self::emails($mailer->getToAddresses()));
        self::assertSame([], self::emails($mailer->getCcAddresses()));
        self::assertSame([], self::emails($mailer->getBccAddresses()));
        self::assertSame([], self::emails($mailer->getReplyToAddresses()));
    }

    public function testAFailedMailLeavesNoRecipientForTheNextOne(): void
    {
        $mailer = $this->mailer(false, true);
        $transport = $this->transport($mailer);

        try {
            $transport->send(self::email([
                ['failed-to@example.com', EmailService::TYPE_TO],
                ['failed-bcc@example.com', EmailService::TYPE_BCC],
            ]));
            self::fail('A failed send must throw');
        } catch (BaseException) {
        }
        $transport->send(self::email([['second-to@example.com', EmailService::TYPE_TO]]));

        self::assertSame(['second-to@example.com'], self::emails($mailer->getToAddresses()));
        self::assertSame([], self::emails($mailer->getBccAddresses()));
    }

    private function secureAfterSend(array $smtp, bool $allowUnencrypted = false): PHPMailer
    {
        $mailer = $this->mailer();
        $this->transport($mailer, $smtp, $allowUnencrypted)->send(self::email([['to@example.com', EmailService::TYPE_TO]]));

        return $mailer;
    }

    public function testNoSecureRequiresStartTls(): void
    {
        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $this->secureAfterSend([])->SMTPSecure);
    }

    public function testEmptySecureRequiresStartTls(): void
    {
        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $this->secureAfterSend(['SECURE' => ''])->SMTPSecure);
    }

    public function testSslUsesImplicitTlsWhateverItsCase(): void
    {
        self::assertSame(PHPMailer::ENCRYPTION_SMTPS, $this->secureAfterSend(['SECURE' => 'SSL'])->SMTPSecure);
    }

    public function testPort465UsesImplicitTls(): void
    {
        self::assertSame(PHPMailer::ENCRYPTION_SMTPS, $this->secureAfterSend(['PORT' => 465])->SMTPSecure);
    }

    public function testTheOptOutAllowsPlaintextOnlyWithoutSecure(): void
    {
        $plain = $this->secureAfterSend(['SECURE' => ''], true);
        self::assertSame('', $plain->SMTPSecure);
        self::assertFalse($plain->SMTPAutoTLS);

        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $this->secureAfterSend(['SECURE' => 'tls'], true)->SMTPSecure);
    }

    public function testCertificatesAreVerified(): void
    {
        $options = $this->secureAfterSend([])->SMTPOptions['ssl'] ?? [];

        self::assertNotFalse($options['verify_peer'] ?? true);
        self::assertNotFalse($options['verify_peer_name'] ?? true);
        self::assertNotTrue($options['allow_self_signed'] ?? false);
    }
}
