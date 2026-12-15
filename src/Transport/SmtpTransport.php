<?php

declare(strict_types=1);

namespace Solcre\EmailSchedule\Transport;

use Exception;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use Solcre\EmailSchedule\Entity\ScheduleEmail;
use Solcre\EmailSchedule\Exception\BaseException;
use Solcre\EmailSchedule\Interfaces\TransportInterface;
use Solcre\EmailSchedule\Module;
use Solcre\EmailSchedule\Service\EmailService;

class SmtpTransport implements TransportInterface
{
    private PHPMailer $mailer;
    private array $configuration;

    public function __construct(PHPMailer $mailer, array $configuration)
    {
        $this->mailer = $mailer;
        $this->configuration = $configuration;
    }

    /**
     * @throws BaseException
     */
    public function send(ScheduleEmail $scheduleEmail): bool
    {
        try {
            // One PHPMailer serves the whole batch: a failed send must not hand its recipients to the next mail.
            $this->clearRecipients();
            $this->mailer->CharSet = $scheduleEmail->getCharset();

            $from = $scheduleEmail->getEmailFrom();
            $this->mailer->setFrom($from['email'], $from['name'] ?? '');

            foreach ($scheduleEmail->getAddresses() as $address) {
                $name = $address->getName() ?? '';
                switch ($address->getType()) {
                    case EmailService::TYPE_CC:
                        $this->mailer->addCC($address->getEmail(), $name);
                        break;
                    case EmailService::TYPE_BCC:
                        $this->mailer->addBCC($address->getEmail(), $name);
                        break;
                    case EmailService::TYPE_REPLAY_TO:
                        $this->mailer->addReplyTo($address->getEmail(), $name);
                        break;
                    case EmailService::TYPE_TO:
                    default:
                        $this->mailer->addAddress($address->getEmail(), $name);
                        break;
                }
            }

            $this->mailer->Subject = $scheduleEmail->getSubject();
            $this->mailer->AltBody = $scheduleEmail->getAltText() ?? '';
            $this->mailer->msgHTML($scheduleEmail->getContent());

            $this->setSmtpCredentials();

            if (!$this->mailer->send()) {
                throw new BaseException($this->mailer->ErrorInfo, 400);
            }

            return true;
        } catch (Exception $e) {
            throw new BaseException($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    private function setSmtpCredentials(): void
    {
        $configuration = $this->configuration[Module::CONFIG_KEY]['transport']['smtp'];
        $isSMTP = (bool) $configuration['ACTIVE'];

        if ($isSMTP) {
            $this->mailer->isSMTP();
            $this->mailer->SMTPAuth = true;
            $this->mailer->SMTPDebug = (int) $configuration['DEBUG'] === 1 ? SMTP::DEBUG_SERVER : SMTP::DEBUG_OFF;
            $this->mailer->Host = $configuration['HOST'];
            $this->mailer->Username = $configuration['USERNAME'];
            $this->mailer->Password = $configuration['PASSWORD'];
            $this->mailer->Port = (int) $configuration['PORT'];
            $this->setEncryption(strtolower(trim((string) ($configuration['SECURE'] ?? ''))), ($configuration['ALLOW_UNENCRYPTED_SMTP'] ?? false) === true);
        }
    }

    /**
     * 'ssl' or port 465 is implicit TLS; anything else requires STARTTLS, so a stripped STARTTLS fails the
     * send instead of sending the login in clear text. Plaintext only with ALLOW_UNENCRYPTED_SMTP and no SECURE.
     */
    private function setEncryption(string $secure, bool $allowUnencrypted): void
    {
        if ($secure === '' && $allowUnencrypted) {
            $this->mailer->SMTPSecure = '';
            $this->mailer->SMTPAutoTLS = false;

            return;
        }

        $implicitTls = $secure === PHPMailer::ENCRYPTION_SMTPS || $this->mailer->Port === 465;
        $this->mailer->SMTPSecure = $implicitTls ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    }

    private function clearRecipients(): void
    {
        $this->mailer->clearAllRecipients();
        $this->mailer->clearAttachments();
        $this->mailer->clearReplyTos();
    }
}
