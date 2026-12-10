<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

final class EmailNotificationService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly SmtpEmailService $emailSender,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function notify(string $userId, string $eventKey, string $subject, string $message): void
    {
        $user = $this->connection->fetchAssociative(
            'SELECT email, first_name FROM users WHERE id = :id',
            ['id' => $userId],
        );
        if (!$user) {
            return;
        }

        $this->connection->executeStatement(
            'INSERT INTO user_notifications (id, user_id, event_key, title, message)
             VALUES (:id, :user, :event, :title, :message)
             ON CONFLICT (user_id, event_key) DO NOTHING',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'user' => $userId,
                'event' => $eventKey,
                'title' => $subject,
                'message' => $message,
            ],
        );

        $inserted = $this->connection->executeStatement(
            'INSERT INTO notification_deliveries (event_key, user_id)
             VALUES (:event, :user) ON CONFLICT (event_key) DO NOTHING',
            ['event' => $eventKey, 'user' => $userId],
        );
        if ($inserted === 0) {
            return;
        }

        try {
            $this->emailSender->send(
                $user['email'],
                $subject,
                sprintf(
                    "Bonjour %s,\n\n%s\n\nConnectez-vous à samakalpè pour en savoir plus.",
                    $user['first_name'],
                    $message,
                ),
            );
        } catch (EmailDeliveryException $exception) {
            $this->connection->delete('notification_deliveries', ['event_key' => $eventKey]);
            $this->logger->error('Notification email could not be sent.', [
                'event' => $eventKey,
                'exception' => $exception,
            ]);
        }
    }

}
