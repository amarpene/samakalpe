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

    public function notifyBudgetThresholds(string $userId, string $transactionId): void
    {
        $this->sendBudgetThresholdEvents($userId, $this->collectBudgetThresholdEvents($userId, $transactionId));
    }

    public function collectBudgetThresholdEvents(string $userId, string $transactionId): array
    {
        $transaction = $this->connection->fetchAssociative(
            'SELECT type, category_id, transaction_date, amount_minor
             FROM financial_transactions
             WHERE id = :id AND user_id = :user AND deleted_at IS NULL',
            ['id' => $transactionId, 'user' => $userId],
        );
        if (!$transaction || $transaction['type'] !== 'EXPENSE') {
            return [];
        }

        $budgets = $this->connection->fetchAllAssociative(
            'SELECT b.id, b.name, b.amount_minor, b.alert_threshold, b.start_date, b.end_date,
                    COALESCE(SUM(t.amount_minor), 0) AS previous_spending
             FROM budgets b
             LEFT JOIN financial_transactions t ON t.user_id = b.user_id
                AND t.type = \'EXPENSE\' AND t.deleted_at IS NULL
                AND t.transaction_date BETWEEN b.start_date AND b.end_date
                AND t.id <> :transaction
                AND (b.category_id IS NULL OR t.category_id = b.category_id)
                AND (b.theme_id IS NULL OR EXISTS (
                    SELECT 1 FROM transaction_themes tt
                    WHERE tt.transaction_id = t.id AND tt.theme_id = b.theme_id
                ))
             WHERE b.user_id = :user
                AND b.start_date <= :date AND b.end_date >= :date
                AND (b.category_id IS NULL OR b.category_id = :category)
                AND (b.theme_id IS NULL OR EXISTS (
                    SELECT 1 FROM transaction_themes tt
                    WHERE tt.transaction_id = :transaction AND tt.theme_id = b.theme_id
                ))
             GROUP BY b.id',
            [
                'transaction' => $transactionId,
                'user' => $userId,
                'date' => $transaction['transaction_date'],
                'category' => $transaction['category_id'],
            ],
        );

        $events = [];
        foreach ($budgets as $budget) {
            $limit = (int) $budget['amount_minor'];
            $previous = (int) $budget['previous_spending'];
            $current = $previous + (int) $transaction['amount_minor'];
            $thresholds = [(int) $budget['alert_threshold'], 100];

            foreach (array_unique($thresholds) as $threshold) {
                if ($threshold < 1 || $threshold > 100) {
                    continue;
                }
                $triggerAmount = (int) ceil($limit * $threshold / 100);
                if ($previous >= $triggerAmount || $current < $triggerAmount) {
                    continue;
                }

                $events[] = [
                    'eventKey' => sprintf('budget:%s:%d:%s:%s:%s', $budget['id'], $threshold, $budget['amount_minor'], $budget['start_date'], $budget['end_date']),
                    'subject' => $threshold === 100 ? 'Un budget samakalpè a été dépassé' : 'Un budget samakalpè approche de sa limite',
                    'message' => sprintf('Le budget « %s » vient d’atteindre %d %% de son montant prévu.', $budget['name'], $threshold),
                ];
            }
        }

        return $events;
    }

    public function sendBudgetThresholdEvents(string $userId, array $events): void
    {
        foreach ($events as $event) {
            $this->notify($userId, $event['eventKey'], $event['subject'], $event['message']);
        }
    }
}
