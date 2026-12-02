<?php

namespace App\Service;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class SmtpEmailService
{
    public function __construct(
        #[Autowire('%env(default:smtp_host_default:SMTP_HOST)%')]
        private readonly string $host,
        #[Autowire('%env(default:smtp_port_default:SMTP_PORT)%')]
        private readonly string $port,
        #[Autowire('%env(default:smtp_encryption_default:SMTP_ENCRYPTION)%')]
        private readonly string $encryption,
        #[Autowire('%env(default:smtp_username_default:SMTP_USERNAME)%')]
        private readonly string $username,
        #[Autowire('%env(default:smtp_password_default:SMTP_PASSWORD)%')]
        private readonly string $password,
        #[Autowire('%env(default:smtp_from_email_default:SMTP_FROM_EMAIL)%')]
        private readonly string $fromEmail,
        #[Autowire('%env(default:smtp_from_name_default:SMTP_FROM_NAME)%')]
        private readonly string $fromName,
    ) {
    }

    public function send(string $to, string $subject, string $text): void
    {
        $port = filter_var($this->port, FILTER_VALIDATE_INT);
        $encryption = strtolower($this->encryption);
        if ($this->host === '' || $port === false || $port < 1 || $port > 65535
            || !in_array($encryption, ['tls', 'ssl'], true)
            || $this->username === '' || $this->password === ''
            || filter_var($this->fromEmail, FILTER_VALIDATE_EMAIL) === false
            || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new EmailDeliveryException('La configuration SMTP est incomplète ou invalide.');
        }

        try {
            $mailer = new PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = $this->host;
            $mailer->SMTPAuth = true;
            $mailer->Username = $this->username;
            $mailer->Password = $this->password;
            $mailer->SMTPSecure = $encryption === 'ssl'
                ? PHPMailer::ENCRYPTION_SMTPS
                : PHPMailer::ENCRYPTION_STARTTLS;
            $mailer->Port = $port;
            $mailer->Timeout = 15;
            $mailer->CharSet = PHPMailer::CHARSET_UTF8;
            $mailer->setFrom($this->fromEmail, $this->fromName);
            $mailer->addAddress($to);
            $mailer->Subject = $subject;
            $mailer->Body = $text;
            $mailer->isHTML(false);
            $mailer->send();
        } catch (PHPMailerException $exception) {
            throw new EmailDeliveryException('L’envoi du courriel via SMTP a échoué.', previous: $exception);
        }
    }
}
