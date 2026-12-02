<?php

namespace App\Controller;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1')]
final class ExportController extends AbstractController
{
    public function __construct(private readonly Connection $connection)
    {
    }

    #[Route('/transactions/export.csv', name: 'api_transactions_export', methods: ['GET'])]
    public function exportTransactions(): StreamedResponse
    {
        $userId = $this->userId();
        $response = new StreamedResponse(function () use ($userId): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the CSV output stream.');
            }
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['date', 'label', 'type', 'amountMinor', 'currency', 'accountId', 'categoryId', 'paymentMethod', 'description'], ';', '"', '\\');
            foreach ($this->connection->iterateAssociative(
                'SELECT transaction_date, label, type, amount_minor, currency, account_id, category_id, payment_method, description
                 FROM financial_transactions
                 WHERE user_id = :user AND deleted_at IS NULL
                 ORDER BY transaction_date DESC, created_at DESC',
                ['user' => $userId],
            ) as $row) {
                fputcsv($output, array_map($this->safeCsvCell(...), array_values($row)), ';', '"', '\\');
            }
            fclose($output);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="finora-transactions-'.(new \DateTimeImmutable())->format('Y-m-d').'.csv"');

        return $response;
    }

    #[Route('/export/data.json', name: 'api_data_export', methods: ['GET'])]
    public function exportData(): JsonResponse
    {
        $userId = $this->userId();
        $data = [
            'format' => 'finora-backup-v1',
            'exportedAt' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'currency' => 'EUR',
            'accounts' => $this->connection->fetchAllAssociative('SELECT name, type, bank_name, initial_balance_minor, currency, color, created_at FROM accounts WHERE user_id = :user ORDER BY created_at', ['user' => $userId]),
            'categories' => $this->connection->fetchAllAssociative('SELECT name, type, color, icon, is_active FROM categories WHERE user_id = :user ORDER BY name', ['user' => $userId]),
            'themes' => $this->connection->fetchAllAssociative('SELECT name, description, color, icon, start_date, end_date, is_active FROM themes WHERE user_id = :user ORDER BY created_at', ['user' => $userId]),
            'transactions' => $this->connection->fetchAllAssociative('SELECT label, type, amount_minor, currency, transaction_date, payment_method, description, account_id, category_id FROM financial_transactions WHERE user_id = :user AND deleted_at IS NULL ORDER BY transaction_date', ['user' => $userId]),
            'budgets' => $this->connection->fetchAllAssociative('SELECT name, amount_minor, currency, start_date, end_date, account_id, category_id, theme_id FROM budgets WHERE user_id = :user ORDER BY start_date', ['user' => $userId]),
            'savingsGoals' => $this->connection->fetchAllAssociative('SELECT name, description, target_amount_minor, saved_amount_minor, currency, target_date, color, status FROM savings_goals WHERE user_id = :user ORDER BY created_at', ['user' => $userId]),
        ];
        $response = $this->json($data);
        $response->headers->set('Content-Disposition', 'attachment; filename="finora-backup-'.(new \DateTimeImmutable())->format('Y-m-d').'.json"');

        return $response;
    }

    private function safeCsvCell(mixed $value): string
    {
        $cell = (string) ($value ?? '');

        return preg_match('/^[\s]*[=+\-@]/u', $cell) ? "'".$cell : $cell;
    }

    private function userId(): string
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user->getId();
    }
}
