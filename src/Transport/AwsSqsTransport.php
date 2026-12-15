<?php

declare(strict_types=1);

namespace Solcre\EmailSchedule\Transport;

use Aws\Exception\AwsException;
use Aws\Result;
use Aws\Ses\SesClient;
use Aws\Sqs\SqsClient;
use Solcre\EmailSchedule\Entity\ScheduleEmail;
use Solcre\EmailSchedule\Exception\BaseException;
use Solcre\EmailSchedule\Interfaces\TransportInterface;
use Solcre\EmailSchedule\Service\EmailService;
use function json_encode;
use function in_array;

class AwsSqsTransport implements TransportInterface
{
    private string $queueUrl;
    private string $region;

    public function __construct(string $queueUrl, string $region)
    {
        $this->queueUrl = $queueUrl;
        $this->region = $region;
    }

    private function isEmailVerified(string $email): bool
    {
        $sesClient = new SesClient([
            'region' => $this->region,
            'version' => '2010-12-01',
        ]);

        $list = $sesClient->listVerifiedEmailAddresses();
        if ($list instanceof Result) {
            return in_array($email, $list->get('VerifiedEmailAddresses'), true);
        }

        return false;
    }

    /**
     * @throws AwsException
     * @throws BaseException
     */
    public function send(ScheduleEmail $scheduleEmail): bool
    {
        $payloads = self::payloads($scheduleEmail);

        $client = new SqsClient([
            'region' => $this->region,
            'version' => '2012-11-05',
        ]);

        $fromEmail = $scheduleEmail->getEmailFrom()['email'] ?? null;
        $verifiedFrom = $fromEmail !== null && $this->isEmailVerified($fromEmail);

        foreach ($payloads as $data) {
            if ($verifiedFrom) {
                $data['from'] = $fromEmail;
            }

            $result = $client->sendMessage([
                'MessageBody' => json_encode($data),
                'QueueUrl' => $this->queueUrl,
                'MessageGroupId' => 'Message-' . $scheduleEmail->getId(),
                'ContentBasedDeduplication' => true,
            ]);

            if (($result['@metadata']['statusCode'] ?? null) !== 200) {
                return false;
            }
        }

        return true;
    }

    /**
     * The queue messages for one mail. With no To, Cc recipients move to To; Bcc-only recipients get one
     * message each, so none of them sees the others.
     *
     * @return list<array{toAddresses: string[], ccAddresses: string[], bccAddresses: string[], replyToAddresses: string[], subject: string, body: string}>
     * @throws BaseException
     */
    public static function payloads(ScheduleEmail $scheduleEmail): array
    {
        $byType = [EmailService::TYPE_TO => [], EmailService::TYPE_CC => [], EmailService::TYPE_BCC => [], EmailService::TYPE_REPLAY_TO => []];
        foreach ($scheduleEmail->getAddresses() as $address) {
            $type = isset($byType[$address->getType()]) ? $address->getType() : EmailService::TYPE_TO;
            $byType[$type][] = $address->getEmail();
        }

        $message = static fn (array $to, array $cc, array $bcc): array => [
            'toAddresses' => $to,
            'ccAddresses' => $cc,
            'bccAddresses' => $bcc,
            'replyToAddresses' => $byType[EmailService::TYPE_REPLAY_TO],
            'subject' => $scheduleEmail->getSubject(),
            'body' => $scheduleEmail->getContent(),
        ];

        if ($byType[EmailService::TYPE_TO] !== []) {
            return [$message($byType[EmailService::TYPE_TO], $byType[EmailService::TYPE_CC], $byType[EmailService::TYPE_BCC])];
        }
        if ($byType[EmailService::TYPE_CC] !== []) {
            return [$message($byType[EmailService::TYPE_CC], [], $byType[EmailService::TYPE_BCC])];
        }
        if ($byType[EmailService::TYPE_BCC] !== []) {
            return array_map(static fn (string $bcc): array => $message([$bcc], [], []), $byType[EmailService::TYPE_BCC]);
        }

        throw new BaseException('Recipient required', 400);
    }
}
