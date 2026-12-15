<?php

declare(strict_types=1);

namespace EmailScheduleTest\Transport;

use PHPUnit\Framework\TestCase;
use Solcre\EmailSchedule\Entity\ScheduleEmail;
use Solcre\EmailSchedule\Exception\BaseException;
use Solcre\EmailSchedule\Service\EmailService;
use Solcre\EmailSchedule\Transport\AwsSqsTransport;

/**
 * A Bcc recipient never shows up where another recipient can see it.
 */
final class AwsSqsTransportTest extends TestCase
{
    /** @param list<array{string, int}> $addresses */
    private static function payloads(array $addresses): array
    {
        $email = new ScheduleEmail();
        $email->setEmailFrom(['email' => 'from@example.com', 'name' => 'From']);
        $email->setAddresses(array_map(static fn (array $a) => ['email' => $a[0], 'name' => null, 'type' => $a[1]], $addresses));
        $email->setCharset('UTF-8');
        $email->setSubject('subject');
        $email->setContent('<p>body</p>');

        return AwsSqsTransport::payloads($email);
    }

    public function testBccOnlyRecipientsGetOneMessageEach(): void
    {
        $payloads = self::payloads([
            ['a@example.com', EmailService::TYPE_BCC],
            ['b@example.com', EmailService::TYPE_BCC],
        ]);

        self::assertSame([['a@example.com'], ['b@example.com']], array_column($payloads, 'toAddresses'));
        self::assertSame([[], []], array_column($payloads, 'bccAddresses'));
        self::assertSame([[], []], array_column($payloads, 'ccAddresses'));
    }

    public function testBccStaysHiddenNextToCcOnlyRecipients(): void
    {
        $payloads = self::payloads([
            ['cc@example.com', EmailService::TYPE_CC],
            ['hidden@example.com', EmailService::TYPE_BCC],
        ]);

        self::assertCount(1, $payloads);
        self::assertSame(['cc@example.com'], $payloads[0]['toAddresses']);
        self::assertSame(['hidden@example.com'], $payloads[0]['bccAddresses']);
    }

    public function testAMailWithToIsOneMessageAsBefore(): void
    {
        $payloads = self::payloads([
            ['to@example.com', EmailService::TYPE_TO],
            ['cc@example.com', EmailService::TYPE_CC],
            ['bcc@example.com', EmailService::TYPE_BCC],
            ['reply@example.com', EmailService::TYPE_REPLAY_TO],
        ]);

        self::assertSame([[
            'toAddresses' => ['to@example.com'],
            'ccAddresses' => ['cc@example.com'],
            'bccAddresses' => ['bcc@example.com'],
            'replyToAddresses' => ['reply@example.com'],
            'subject' => 'subject',
            'body' => '<p>body</p>',
        ]], $payloads);
    }

    public function testAMailWithoutRecipientsIsRefused(): void
    {
        $this->expectException(BaseException::class);

        self::payloads([['reply@example.com', EmailService::TYPE_REPLAY_TO]]);
    }
}
