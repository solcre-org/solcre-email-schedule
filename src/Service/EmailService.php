<?php

namespace Solcre\EmailSchedule\Service;

use Exception;
use PHPMailer\PHPMailer\PHPMailer;
use Psr\Log\LoggerInterface;
use Solcre\EmailSchedule\Entity\EmailAddress;
use Solcre\EmailSchedule\Entity\ScheduleEmail;
use Solcre\EmailSchedule\Entity\SmtpAccount;
use Solcre\EmailSchedule\Exception\BaseException;
use Solcre\EmailSchedule\Interfaces\TemplateInterface;
use Solcre\EmailSchedule\Module;
use function array_merge;
use function in_array;
use function is_array;

class EmailService extends LoggerService
{
    public const TEMPLATE_ENGINE_SMARTY = 'Smarty';

    public const TYPE_FROM = 1;
    public const TYPE_TO = 2;
    public const TYPE_CC = 3;
    public const TYPE_BCC = 4;
    public const TYPE_REPLAY_TO = 5;

    protected $configuration;
    protected ScheduleEmailService $scheduleEmailService;
    protected TemplateInterface $templateService;
    protected $smtpAccount;
    protected PHPMailer $mailer;

    public function __construct(PHPMailer $mailer, $configuration, ScheduleEmailService $scheduleEmailService, TemplateInterface $templateService, ?LoggerInterface $logger)
    {
        parent::__construct($logger);
        $this->mailer = $mailer;
        $this->configuration = $configuration;
        $this->scheduleEmailService = $scheduleEmailService;
        $this->templateService = $templateService;
        $this->smtpAccount = null;
    }

    public function sendTpl(array $vars, $templateName, array $addresses, string $subject, $charset = 'UTF-8', $altText = '', $from = null): ?bool
    {
        try {
            $scheduleEmail = $this->saveEmail($vars, $templateName, $addresses, $subject, $charset, $altText, $from);
            $from = $this->getFromEmail($scheduleEmail->getEmailFrom());
            $addresses = $this->generateAddresses($scheduleEmail->getAddresses());

            return $this->send($from, $addresses, $scheduleEmail->getContent(), $scheduleEmail->getCharset(), $scheduleEmail->getSubject(), $scheduleEmail->getAltText());
        } catch (Exception $e) {
            $this->logMessage($e, ['EMAIL-SERVICE-SEND-TPL']);
            unset($e);

            return false;
        }
    }

    public function getFromEmail($from = null, $fromName = null): EmailAddress
    {
        if (empty($from) || ! $this->validateEmail($from)) {
            $from = $this->configuration[Module::CONFIG_KEY]['DEFAULT_FROM_EMAIL'];
            $fromName = $this->configuration[Module::CONFIG_KEY]['DEFAULT_FROM_NAME_EMAIL'] ?? null;
        }

        return new EmailAddress($from, $fromName, self::TYPE_FROM);
    }

    private function validateEmail($email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function generateAddresses(array $addresses): array
    {
        $emailAddresses = [];
        foreach ($addresses as $address) {
            if ($address instanceof EmailAddress) {
                $emailAddresses[] = $address;
                continue;
            }

            if (is_array($address)) {
                $email = $address['email'] ?? null;
                $type = $address['type'] ?? null;
                $name = $address['name'] ?? null;

                if ($this->validateEmail($email) && $this->validateEmailType($type)) {
                    $emailAddresses[] = new EmailAddress($email, $name, $type);
                }
            }
        }

        return $emailAddresses;
    }

    private function validateEmailType(int $type): bool
    {
        $types = [
            self::TYPE_TO,
            self::TYPE_CC,
            self::TYPE_BCC,
            self::TYPE_REPLAY_TO
        ];

        return in_array($type, $types, true);
    }

    private function getRenderTemplate(array $data, string $templatePath): string
    {
        return $this->templateService->render($templatePath, $this->mergeDefaultVariables($data));
    }

    private function mergeDefaultVariables(array $data = []): array
    {
        $defaultVariables = $this->getDefaultVariables();

        if (! empty($data)) {
            return array_merge($defaultVariables, $data);
        }
        return $defaultVariables;
    }

    private function getDefaultVariables(): array
    {
        return $this->configuration[Module::CONFIG_KEY]['DEFAULT_VARIABLES'];
    }

    /**
     * @throws \Solcre\EmailSchedule\Exception\BaseException
     */
    /**
     */
    /**
     * @throws \Solcre\EmailSchedule\Exception\BaseException
     */
    public function saveEmail(array $vars, $templateName, array $addresses, string $subject, $charset = 'UTF-8', $altText = '', $from = null): ScheduleEmail
    {
        $from = $this->getFromEmail($from);
        if ($from === null) {
            throw new BaseException('From must not be empty', 422);
        }

        $addresses = $this->generateAddresses($addresses);

        if (empty($addresses)) {
            throw new BaseException('Addresses must not be empty', 422);
        }

        $content = $this->getRenderTemplate($vars, $templateName);

        $data = [];
        $data['from'] = [
            'name'  => $from->getName(),
            'email' => $from->getEmail(),
            'type'  => $from->getType()
        ];
        $data['content'] = $content;
        $data['charset'] = $charset;
        $data['subject'] = $subject;
        $data['altText'] = $altText ?? 'To view the message, please use an HTML compatible email viewer!';

        foreach ($addresses as $address) {
            if ($address instanceof EmailAddress) {
                switch ($address->getType()) {
                    case self::TYPE_CC:
                        $data['addresses'][] = [
                            'name'  => $address->getName(),
                            'email' => $address->getEmail(),
                            'type'  => self::TYPE_CC
                        ];
                        break;
                    case self::TYPE_BCC:
                        $data['addresses'][] = [
                            'name'  => $address->getName(),
                            'email' => $address->getEmail(),
                            'type'  => self::TYPE_BCC
                        ];
                        break;
                    case self::TYPE_REPLAY_TO:
                        $data['addresses'][] = [
                            'name'  => $address->getName(),
                            'email' => $address->getEmail(),
                            'type'  => self::TYPE_REPLAY_TO
                        ];
                        break;
                    case self::TYPE_TO:
                    default:
                        $data['addresses'][] = [
                            'name'  => $address->getName(),
                            'email' => $address->getEmail(),
                            'type'  => self::TYPE_TO
                        ];
                        break;
                }
            }
        }

        return $this->scheduleEmailService->add($data);
    }

    /**
     * @throws \Solcre\EmailSchedule\Exception\BaseException
     */
    public function send(EmailAddress $from, array $addresses, string $subject, string $content, string $charset = PHPMailer::CHARSET_UTF8, $altText = 'To view the message, please use an HTML compatible email viewer!'): ?bool
    {
        try {
            // One mailer serves every send: drop the previous mail's recipients.
            $this->mailer->clearAllRecipients();
            $this->mailer->clearReplyTos();
            $this->mailer->CharSet = $charset;
            $this->mailer->setFrom($from->getEmail(), $from->getName());

            foreach ($addresses as $address) {
                switch ($address->getType()) {
                    case self::TYPE_CC:
                        $this->mailer->addCC($address->getEmail(), $address->getName());
                        break;
                    case self::TYPE_BCC:
                        $this->mailer->addBCC($address->getEmail(), $address->getName());
                        break;
                    case self::TYPE_REPLAY_TO:
                        $this->mailer->addReplyTo($address->getEmail(), $address->getName());
                        break;
                    case self::TYPE_TO:
                    default:
                        $this->mailer->addAddress($address->getEmail(), $address->getName());
                        break;
                }
            }

            $this->mailer->Subject = $subject;
            $this->mailer->AltBody = $altText;
            $this->mailer->msgHTML($content);

            $this->setSmtpCredentials();

            if (! $this->mailer->send()) {
                throw new BaseException($this->mailer->ErrorInfo, 400);
            }

            return true;
        } catch (Exception $e) {
            throw new BaseException($e->getMessage(), $e->getCode());
        }
    }

    private function setSmtpCredentials(): void
    {
        if ($this->smtpAccount instanceof SmtpAccount) {
            $this->mailer->isSMTP();
            $this->mailer->SMTPAuth = true;
            $this->setEncryption($this->smtpAccount->getIsTls() ? PHPMailer::ENCRYPTION_STARTTLS : '', $this->smtpAccount->getPort(), false);
            $this->mailer->Host = $this->smtpAccount->getHost();
            $this->mailer->Port = $this->smtpAccount->getPort();
            $this->mailer->Username = $this->smtpAccount->getUsername();
            $this->mailer->Password = $this->smtpAccount->getPassword();
        } else {
            $isSMTP = (boolean)$this->configuration[Module::CONFIG_KEY]['SMTP_CREDENTIALS']['ACTIVE'];
            if ($isSMTP) {
                $this->mailer->isSMTP();
                $this->mailer->SMTPAuth = true;
                $this->mailer->SMTPDebug = $this->configuration[Module::CONFIG_KEY]['SMTP_CREDENTIALS']['DEBUG'];
                $this->mailer->Host = $this->configuration[Module::CONFIG_KEY]['SMTP_CREDENTIALS']['HOST'];
                $this->mailer->Username = $this->configuration[Module::CONFIG_KEY]['SMTP_CREDENTIALS']['USERNAME'];
                $this->mailer->Password = $this->configuration[Module::CONFIG_KEY]['SMTP_CREDENTIALS']['PASSWORD'];
                $this->mailer->Port = $this->configuration[Module::CONFIG_KEY]['SMTP_CREDENTIALS']['PORT'];
                $this->setEncryption((string)($this->configuration[Module::CONFIG_KEY]['SMTP_CREDENTIALS']['SECURE'] ?? ''), $this->mailer->Port, true);
            }
        }
    }

    // Plaintext only on an explicit opt-out: otherwise STARTTLS is required, so a stripped STARTTLS fails the send.
    private function setEncryption(string $secure, $port, bool $autoTlsWhenUnencrypted): void
    {
        $secure = \strtolower(\trim($secure));
        if ($secure === '' && ($this->configuration[Module::CONFIG_KEY]['ALLOW_UNENCRYPTED_SMTP'] ?? false) === true) {
            $this->mailer->SMTPSecure = '';
            $this->mailer->SMTPAutoTLS = $autoTlsWhenUnencrypted;
            return;
        }

        $implicitTls = $secure === PHPMailer::ENCRYPTION_SMTPS || (int)$port === 465;
        $this->mailer->SMTPSecure = $implicitTls ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    }

    public function setSmtpAccount(SmtpAccount $smtpAccount): void
    {
        $this->smtpAccount = $smtpAccount;
    }

    /**
     * @return TemplateInterface
     */
    public function getTemplateService(): TemplateInterface
    {
        return $this->templateService;
    }
}
