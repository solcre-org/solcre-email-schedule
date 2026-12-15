<?php

// test/Service/EmailServiceRecipientLeakTest.php
// Proves each EmailService::send() call mails only its own recipients.
// The hole: send() reuses one PHPMailer and only clears To after a success, so Cc, Bcc and Reply-To
// pile up across sends, and a failed send leaves its To behind: a batch (the SendScheduledEmails cron,
// or two mails in one request) delivers mail N to the recipients of mails 1..N-1.
// RELEVANT FILES: src/Service/EmailService.php, src/Service/SendScheduleEmailService.php

namespace SolcreFrameworkTest;

use Doctrine\ORM\EntityManager;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Solcre\EmailSchedule\Entity\EmailAddress;
use Solcre\EmailSchedule\Exception\BaseException;
use Solcre\EmailSchedule\Interfaces\TemplateInterface;
use Solcre\EmailSchedule\Service\EmailService;
use Solcre\EmailSchedule\Service\ScheduleEmailService;

class EmailServiceRecipientLeakTest extends TestCase
{
    private $mailer;
    private EmailService $emailService;

    public function setUp(): void
    {
        $this->mailer = $this->getMockBuilder(PHPMailer::class)->onlyMethods(['send'])->getMock();
        $configuration = ['solcre_email_schedule' => ['SMTP_CREDENTIALS' => ['ACTIVE' => 0]]];
        $this->emailService = new EmailService(
            $this->mailer,
            $configuration,
            new ScheduleEmailService($this->createMock(EntityManager::class)),
            $this->createMock(TemplateInterface::class),
            null
        );
    }

    private static function emails(array $phpMailerAddresses): array
    {
        return array_map(static function (array $address) {
            return $address[0];
        }, array_values($phpMailerAddresses));
    }

    public function testASecondMailDoesNotCarryTheFirstMailsCcBccOrReplyTo(): void
    {
        $this->mailer->method('send')->willReturn(true);
        $from = new EmailAddress('from@example.com', null, EmailService::TYPE_FROM);

        $this->emailService->send($from, [
            new EmailAddress('first-to@example.com', null, EmailService::TYPE_TO),
            new EmailAddress('first-cc@example.com', null, EmailService::TYPE_CC),
            new EmailAddress('first-bcc@example.com', null, EmailService::TYPE_BCC),
            new EmailAddress('first-reply@example.com', null, EmailService::TYPE_REPLAY_TO),
        ], 'first', '<p>first</p>');
        $this->emailService->send($from, [
            new EmailAddress('second-to@example.com', null, EmailService::TYPE_TO),
        ], 'second', '<p>second: a reset link</p>');

        self::assertSame(['second-to@example.com'], self::emails($this->mailer->getToAddresses()));
        self::assertSame([], self::emails($this->mailer->getCcAddresses()));
        self::assertSame([], self::emails($this->mailer->getBccAddresses()));
        self::assertSame([], self::emails($this->mailer->getReplyToAddresses()));
    }

    public function testAFailedMailLeavesNoRecipientForTheNextOne(): void
    {
        $this->mailer->method('send')->willReturnOnConsecutiveCalls(false, true);
        $from = new EmailAddress('from@example.com', null, EmailService::TYPE_FROM);

        try {
            $this->emailService->send($from, [
                new EmailAddress('failed-to@example.com', null, EmailService::TYPE_TO),
            ], 'first', '<p>first</p>');
            self::fail('A failed send must throw');
        } catch (BaseException $e) {
        }
        $this->emailService->send($from, [
            new EmailAddress('second-to@example.com', null, EmailService::TYPE_TO),
        ], 'second', '<p>second</p>');

        self::assertSame(['second-to@example.com'], self::emails($this->mailer->getToAddresses()));
    }
}
