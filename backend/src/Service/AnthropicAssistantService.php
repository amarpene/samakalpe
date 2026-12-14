<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AnthropicAssistantService
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';
    private const API_VERSION = '2023-06-01';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly Connection $connection,
        private readonly string $apiKey,
        private readonly string $model,
    ) {
    }

    /**
     * @param list<array{role: 'user'|'assistant', content: string}> $history
     */
    public function chat(User $user, string $message, array $history, ?string $accountId): string
    {
        if (trim($this->apiKey) === '') {
            throw new AnthropicApiException('L’assistant Anthropic n’est pas configuré. Renseignez ANTHROPIC_API_KEY.', 503);
        }

        $context = $this->financialContext($user, $accountId);
        $systemPrompt = <<<'PROMPT'
Tu es l’assistant financier personnel de Samakalpè. Réponds en français, de manière concise, claire et personnalisée.
Utilise uniquement les données financières fournies dans le contexte. Ne fabrique jamais une donnée absente.
Distingue les faits calculés, les estimations et les conseils. Ne présente pas un conseil comme une garantie.
Les montants du contexte sont exprimés en centimes d’euro. Convertis-les mentalement en euros dans ta réponse.
N’affiche jamais de clé, de secret, de requête SQL ou d’information technique.
Si les données sont insuffisantes, explique précisément ce qui manque. Ne fais pas de recommandations d’investissement précis.
Réponds uniquement avec un objet JSON valide contenant une clé "answer" avec ta réponse.
PROMPT;
        $messages = [
            ...$history,
            ['role' => 'user', 'content' => $message],
        ];

        try {
            $response = $this->httpClient->request('POST', self::API_URL, [
                'headers' => [
                    'x-api-key' => trim($this->apiKey),
                    'anthropic-version' => self::API_VERSION,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => trim($this->model) !== '' ? trim($this->model) : 'claude-haiku-5-5',
                    'messages' => $messages,
                    'system' => $systemPrompt."\n\nCONTEXTE FINANCIER ACTUEL:\n".$context,
                    'temperature' => 0.2,
                    'max_tokens' => 800,
                ],
                'timeout' => 30,
            ]);
            $statusCode = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (TransportExceptionInterface|DecodingExceptionInterface) {
            throw new AnthropicApiException('Anthropic est momentanément indisponible. Réessayez plus tard.');
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $apiError = $data['error']['message'] ?? null;
            if ($statusCode === 400 && is_string($apiError)
                && str_contains(mb_strtolower($apiError), 'credit balance')) {
                throw new AnthropicApiException(
                    'Le crédit Anthropic est insuffisant. Ajoutez des crédits ou augmentez le plafond de votre compte Anthropic.',
                    402,
                );
            }
            $message = match ($statusCode) {
                401, 403 => 'La clé Anthropic est invalide.',
                429 => 'La limite de requêtes Anthropic a été atteinte. Réessayez plus tard.',
                400 => 'Anthropic n’a pas accepté la demande d’assistant.',
                404 => 'Le modèle Anthropic configuré est introuvable.',
                default => 'Anthropic n’a pas pu répondre pour le moment.',
            };
            throw new AnthropicApiException($message, in_array($statusCode, [401, 403], true) ? 503 : 502);
        }

        $content = null;
        foreach ($data['content'] ?? [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $content = $block['text'];
                break;
            }
        }
        if (!is_string($content) || trim($content) === '') {
            throw new AnthropicApiException('Anthropic a renvoyé une réponse vide.');
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new AnthropicApiException('Anthropic a renvoyé une réponse invalide.');
        }

        $answer = $decoded['answer'] ?? null;
        if (!is_string($answer) || trim($answer) === '') {
            throw new AnthropicApiException('Anthropic a renvoyé une réponse invalide.');
        }

        return trim($answer);
    }

    private function financialContext(User $user, ?string $accountId): string
    {
        $userId = $user->getId();
        $parameters = ['user' => $userId];
        $accountCondition = '';
        if ($accountId !== null) {
            $accountCondition = ' AND id = :accountId';
            $parameters['accountId'] = $accountId;
        }
        $accounts = $this->connection->fetchAllAssociative(
            'SELECT id, name, type, currency, initial_balance_minor AS "initialBalanceMinor"
             FROM accounts
             WHERE user_id = :user AND archived_at IS NULL'.$accountCondition.'
             ORDER BY created_at',
            $parameters,
        );
        $accountBalances = [];
        foreach ($accounts as $account) {
            $accountBalances[] = [
                'id' => $account['id'],
                'name' => $account['name'],
                'type' => $account['type'],
                'currency' => $account['currency'],
                'balanceMinor' => $this->accountBalanceMinor($userId, (string) $account['id']),
            ];
        }

        $month = (new \DateTimeImmutable())->format('Y-m');
        $monthStart = $month.'-01';
        $monthEnd = (new \DateTimeImmutable($monthStart))->modify('+1 month')->format('Y-m-d');
        $transactionCondition = $accountId === null ? '' : ' AND account_id = :accountId';
        $transactionParameters = ['user' => $userId, 'start' => $monthStart, 'end' => $monthEnd];
        if ($accountId !== null) {
            $transactionParameters['accountId'] = $accountId;
        }
        $summary = $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(CASE WHEN type = \'INCOME\' THEN amount_minor ELSE 0 END), 0) AS income_minor,
                    COALESCE(SUM(CASE WHEN type = \'EXPENSE\' THEN amount_minor ELSE 0 END), 0) AS expense_minor,
                    COUNT(*) AS transaction_count
             FROM financial_transactions
             WHERE user_id = :user AND deleted_at IS NULL AND type IN (\'INCOME\', \'EXPENSE\')
               AND transaction_date >= :start AND transaction_date < :end'.$transactionCondition,
            $transactionParameters,
        ) ?: [];

        $cashFlow = $this->cashFlowContext($userId, $accountId);
        $categories = $this->connection->fetchAllAssociative(
            'SELECT COALESCE(c.name, \'Sans catégorie\') AS name, SUM(t.amount_minor) AS amount_minor
             FROM financial_transactions t LEFT JOIN categories c ON c.id = t.category_id
             WHERE t.user_id = :user AND t.type = \'EXPENSE\' AND t.deleted_at IS NULL
               AND t.transaction_date >= :start AND t.transaction_date < :end'.$transactionCondition.'
             GROUP BY c.name ORDER BY amount_minor DESC LIMIT 10',
            $transactionParameters,
        );
        $recent = $this->connection->fetchAllAssociative(
            'SELECT t.label, t.type, t.amount_minor AS "amountMinor", t.transaction_date AS "transactionDate",
                    COALESCE(c.name, \'Sans catégorie\') AS "categoryName", a.name AS "accountName"
             FROM financial_transactions t
             JOIN accounts a ON a.id = t.account_id
             LEFT JOIN categories c ON c.id = t.category_id
             WHERE t.user_id = :user AND t.deleted_at IS NULL AND t.type IN (\'INCOME\', \'EXPENSE\')'.
                ($accountId === null ? '' : ' AND t.account_id = :accountId').'
             ORDER BY t.transaction_date DESC, t.created_at DESC LIMIT 30',
            $accountId === null ? ['user' => $userId] : ['user' => $userId, 'accountId' => $accountId],
        );

        $budgetParameters = ['user' => $userId];
        $budgetCondition = '';
        if ($accountId !== null) {
            $budgetParameters['accountId'] = $accountId;
            $budgetCondition = ' AND b.account_id = :accountId';
        }
        $budgets = $this->connection->fetchAllAssociative(
            'SELECT b.name, b.amount_minor AS "amountMinor", b.start_date AS "startDate", b.end_date AS "endDate",
                    COALESCE(SUM(t.amount_minor), 0) AS "spentMinor"
             FROM budgets b
             LEFT JOIN financial_transactions t ON t.user_id = b.user_id
                AND (b.account_id IS NULL OR t.account_id = b.account_id)
                AND (b.category_id IS NULL OR t.category_id = b.category_id)
                AND t.type = \'EXPENSE\' AND t.deleted_at IS NULL
                AND t.transaction_date >= b.start_date AND t.transaction_date <= b.end_date
             WHERE b.user_id = :user AND b.start_date <= CURRENT_DATE AND b.end_date >= CURRENT_DATE'.
                $budgetCondition.'
             GROUP BY b.id ORDER BY b.created_at DESC',
            $budgetParameters,
        );
        $goals = $this->connection->fetchAllAssociative(
            'SELECT name, target_amount_minor AS "targetAmountMinor", saved_amount_minor AS "savedAmountMinor",
                    target_date AS "targetDate", status
             FROM savings_goals WHERE user_id = :user ORDER BY created_at DESC',
            ['user' => $userId],
        );

        $context = [
            'profile' => [
                'firstName' => $user->getFirstName(),
                'currency' => $user->getCurrency(),
                'locale' => $user->getLocale(),
            ],
            'scope' => $accountId === null ? 'all_accounts' : 'single_account',
            'month' => $month,
            'accounts' => $accountBalances,
            'currentMonth' => [
                'incomeMinor' => (int) ($summary['income_minor'] ?? 0),
                'expenseMinor' => (int) ($summary['expense_minor'] ?? 0),
                'transactionCount' => (int) ($summary['transaction_count'] ?? 0),
            ],
            'cashFlowSixMonths' => $cashFlow,
            'expenseCategories' => $categories,
            'recentTransactions' => $recent,
            'activeBudgets' => $budgets,
            'savingsGoals' => $goals,
        ];

        return json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function accountBalanceMinor(string $userId, string $accountId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT a.initial_balance_minor + COALESCE(t.balance_change, 0)
             FROM accounts a
             LEFT JOIN (
               SELECT movements.account_id, SUM(movements.balance_change) AS balance_change
               FROM (
                   SELECT account_id, SUM(CASE WHEN type = \'INCOME\' THEN amount_minor WHEN type IN (\'EXPENSE\', \'TRANSFER\') THEN -amount_minor ELSE 0 END) AS balance_change
                   FROM financial_transactions WHERE user_id = :user AND deleted_at IS NULL GROUP BY account_id
                   UNION ALL
                   SELECT transfer_account_id AS account_id, SUM(amount_minor) AS balance_change
                   FROM financial_transactions WHERE user_id = :user AND type = \'TRANSFER\' AND deleted_at IS NULL GROUP BY transfer_account_id
                   UNION ALL
                   SELECT c.account_id, -SUM(c.amount_minor) AS balance_change
                   FROM savings_goal_contributions c
                   JOIN savings_goals g ON g.id = c.savings_goal_id
                   WHERE g.user_id = :user AND c.account_id IS NOT NULL
                   GROUP BY c.account_id
               ) movements
               GROUP BY movements.account_id
             ) t ON t.account_id = a.id
             WHERE a.id = :account AND a.user_id = :user AND a.archived_at IS NULL',
            ['user' => $userId, 'account' => $accountId],
        );
    }

    /**
     * @return list<array{period: string, incomeMinor: int, expenseMinor: int}>
     */
    private function cashFlowContext(string $userId, ?string $accountId): array
    {
        $monthStart = (new \DateTimeImmutable())->format('Y-m-01');
        $end = (new \DateTimeImmutable($monthStart))->modify('+1 month');
        $start = $end->modify('-6 months')->format('Y-m-d');
        $parameters = ['user' => $userId, 'start' => $start, 'end' => $end->format('Y-m-d')];
        $accountCondition = '';
        if ($accountId !== null) {
            $parameters['accountId'] = $accountId;
            $accountCondition = ' AND account_id = :accountId';
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT TO_CHAR(DATE_TRUNC(\'month\', transaction_date), \'YYYY-MM\') AS period,
                    COALESCE(SUM(CASE WHEN type = \'INCOME\' THEN amount_minor ELSE 0 END), 0) AS income_minor,
                    COALESCE(SUM(CASE WHEN type = \'EXPENSE\' THEN amount_minor ELSE 0 END), 0) AS expense_minor
             FROM financial_transactions
             WHERE user_id = :user AND deleted_at IS NULL AND type IN (\'INCOME\', \'EXPENSE\')
               AND transaction_date >= :start AND transaction_date < :end'.$accountCondition.'
             GROUP BY DATE_TRUNC(\'month\', transaction_date)',
            $parameters,
        );
        $byPeriod = [];
        foreach ($rows as $row) {
            $byPeriod[(string) $row['period']] = $row;
        }

        $result = [];
        $cursor = new \DateTimeImmutable($start);
        for ($index = 0; $index < 6; ++$index) {
            $period = $cursor->format('Y-m');
            $row = $byPeriod[$period] ?? [];
            $result[] = [
                'period' => $period,
                'incomeMinor' => (int) ($row['income_minor'] ?? 0),
                'expenseMinor' => (int) ($row['expense_minor'] ?? 0),
            ];
            $cursor = $cursor->modify('+1 month');
        }

        return $result;
    }
}
