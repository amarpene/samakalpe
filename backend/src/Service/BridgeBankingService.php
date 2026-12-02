<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class BridgeBankingService
{
    private const API_BASE = 'https://api.bridgeapi.io';
    private const API_VERSION = '2025-01-15';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly Connection $connection,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $frontendUrl,
    ) {
    }

    public function createManagementSession(User $user): string
    {
        $bridgeUserUuid = $this->getOrCreateBridgeUser($user);
        $accessToken = $this->createAccessToken($bridgeUserUuid);
        $callbackUrl = rtrim($this->frontendUrl, '/').'/accounts?bridge=connected';
        $session = $this->request('POST', '/v3/aggregation/user-management-sessions', [
            'user_email' => $user->getEmail(),
            'country_code' => 'FR',
            'account_types' => 'payment',
            'capabilities' => ['aggregation'],
            'allow_account_selection' => true,
            'show_add_item_button' => true,
            'callback_url' => $callbackUrl,
        ], $accessToken);

        $url = $session['url'] ?? null;
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== 'connect.bridgeapi.io') {
            throw new BridgeApiException('Bridge n’a pas fourni de lien de connexion valide.');
        }

        return $url;
    }

    /**
     * @return array{accountCount: int, transactionCount: int}
     */
    public function synchronize(User $user): array
    {
        $bridgeUserUuid = $this->connection->fetchOne(
            'SELECT bridge_user_uuid FROM bridge_users WHERE user_id = :user',
            ['user' => $user->getId()],
        );
        if (!is_string($bridgeUserUuid) || $bridgeUserUuid === '') {
            throw new BridgeApiException('Connectez d’abord une banque avec Bridge.', 409);
        }

        $accessToken = $this->createAccessToken($bridgeUserUuid);
        $accounts = $this->getResources('/v3/aggregation/accounts?limit=500', $accessToken, '/v3/aggregation/accounts');
        $transactions = $this->getResources('/v3/aggregation/transactions?limit=500', $accessToken, '/v3/aggregation/transactions');

        return $this->connection->transactional(function () use ($user, $accounts, $transactions): array {
            $userId = $user->getId();
            $accountMap = [];
            $syncableAccounts = [];

            foreach ($accounts as $account) {
                if (!is_array($account)) {
                    throw new BridgeApiException('Bridge a renvoyé un compte bancaire invalide.');
                }

                $remoteId = $this->remoteId($account['id'] ?? null, 'compte');
                if (($account['data_access'] ?? 'enabled') === 'disabled') {
                    continue;
                }
                $currency = $this->currencyCode($account['currency_code'] ?? null);
                $localAccountId = $this->connection->fetchOne(
                    'SELECT account_id FROM bridge_accounts WHERE user_id = :user AND bridge_account_id = :remote',
                    ['user' => $userId, 'remote' => $remoteId],
                );

                if (!is_string($localAccountId)) {
                    $localAccountId = Uuid::v7()->toRfc4122();
                    $name = trim((string) ($account['name'] ?? ''));
                    $this->connection->insert('accounts', [
                        'id' => $localAccountId,
                        'user_id' => $userId,
                        'name' => mb_substr($name !== '' ? $name : 'Compte bancaire', 0, 100),
                        'type' => $this->accountType((string) ($account['type'] ?? '')),
                        'bank_name' => 'Compte connecté',
                        'initial_balance_minor' => 0,
                        'currency' => $currency,
                        'color' => '#292B65',
                    ]);
                    $this->connection->insert('bridge_accounts', [
                        'user_id' => $userId,
                        'bridge_account_id' => $remoteId,
                        'bridge_item_id' => $this->remoteId($account['item_id'] ?? null, 'connexion'),
                        'account_id' => $localAccountId,
                    ]);
                }

                $accountMap[$remoteId] = $localAccountId;
                $syncableAccounts[$remoteId] = [
                    'account' => $localAccountId,
                    'balanceMinor' => $this->toMinor($account['balance'] ?? null),
                ];
            }

            $importedTransactions = 0;
            foreach ($transactions as $transaction) {
                if (!is_array($transaction)) {
                    throw new BridgeApiException('Bridge a renvoyé une opération bancaire invalide.');
                }

                $transactionId = $this->remoteId($transaction['id'] ?? null, 'opération');
                $remoteAccountId = $this->remoteId($transaction['account_id'] ?? null, 'compte');
                $localAccountId = $accountMap[$remoteAccountId] ?? null;
                if ($localAccountId === null) {
                    continue;
                }

                $amount = $transaction['amount'] ?? null;
                if (!is_numeric($amount)) {
                    throw new BridgeApiException('Bridge a renvoyé un montant d’opération invalide.');
                }
                $amountMinor = $this->toMinor(abs((float) $amount));
                if ($amountMinor === 0) {
                    continue;
                }

                $date = $transaction['date'] ?? null;
                if (!is_string($date) || !$this->isValidDate($date)) {
                    throw new BridgeApiException('Bridge a renvoyé une date d’opération invalide.');
                }
                $currency = $this->currencyCode($transaction['currency_code'] ?? null);
                $type = (float) $amount < 0 ? 'EXPENSE' : 'INCOME';
                $label = trim((string) ($transaction['clean_description'] ?? ''));
                if ($label === '') {
                    $label = trim((string) ($transaction['provider_description'] ?? ''));
                }
                if ($label === '') {
                    $label = 'Opération bancaire';
                }
                $deleted = ($transaction['deleted'] ?? false) === true;

                $this->connection->executeStatement(
                    'INSERT INTO financial_transactions
                        (id, user_id, account_id, type, label, amount_minor, currency, transaction_date,
                         description, payment_method, bridge_transaction_id, deleted_at)
                     VALUES
                        (:id, :user, :account, :type, :label, :amount, :currency, :date,
                         :description, :paymentMethod, :bridgeId, :deletedAt)
                     ON CONFLICT (user_id, bridge_transaction_id) DO UPDATE SET
                        account_id = EXCLUDED.account_id,
                        type = EXCLUDED.type,
                        label = EXCLUDED.label,
                        amount_minor = EXCLUDED.amount_minor,
                        currency = EXCLUDED.currency,
                        transaction_date = EXCLUDED.transaction_date,
                        description = EXCLUDED.description,
                        payment_method = EXCLUDED.payment_method,
                        deleted_at = EXCLUDED.deleted_at,
                        updated_at = CURRENT_TIMESTAMP
                     WHERE financial_transactions.bridge_transaction_id IS NOT NULL',
                    [
                        'id' => Uuid::v7()->toRfc4122(),
                        'user' => $userId,
                        'account' => $localAccountId,
                        'type' => $type,
                        'label' => mb_substr($label, 0, 180),
                        'amount' => $amountMinor,
                        'currency' => $currency,
                        'date' => $date,
                        'description' => trim((string) ($transaction['provider_description'] ?? '')) ?: null,
                        'paymentMethod' => 'BANK',
                        'bridgeId' => $transactionId,
                        'deletedAt' => $deleted ? (new \DateTimeImmutable())->format('Y-m-d H:i:s') : null,
                    ],
                );
                ++$importedTransactions;
            }

            foreach ($syncableAccounts as $account) {
                $importedNet = (int) $this->connection->fetchOne(
                    'SELECT COALESCE(SUM(CASE WHEN type = \'INCOME\' THEN amount_minor ELSE -amount_minor END), 0)
                     FROM financial_transactions
                     WHERE user_id = :user AND account_id = :account
                       AND bridge_transaction_id IS NOT NULL AND deleted_at IS NULL',
                    ['user' => $userId, 'account' => $account['account']],
                );
                $this->connection->update('accounts', [
                    'initial_balance_minor' => $account['balanceMinor'] - $importedNet,
                ], ['id' => $account['account'], 'user_id' => $userId]);
            }

            return ['accountCount' => count($syncableAccounts), 'transactionCount' => $importedTransactions];
        });
    }

    private function getOrCreateBridgeUser(User $user): string
    {
        $existing = $this->connection->fetchOne(
            'SELECT bridge_user_uuid FROM bridge_users WHERE user_id = :user',
            ['user' => $user->getId()],
        );
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $bridgeUser = $this->request('POST', '/v3/aggregation/users', [
            'external_user_id' => $user->getId(),
        ]);
        $bridgeUserUuid = $bridgeUser['uuid'] ?? null;
        if (!is_string($bridgeUserUuid) || !Uuid::isValid($bridgeUserUuid)) {
            throw new BridgeApiException('Bridge n’a pas renvoyé un identifiant utilisateur valide.');
        }

        $this->connection->insert('bridge_users', [
            'user_id' => $user->getId(),
            'bridge_user_uuid' => $bridgeUserUuid,
        ]);

        return $bridgeUserUuid;
    }

    private function createAccessToken(string $bridgeUserUuid): string
    {
        $response = $this->request('POST', '/v3/aggregation/authorization/token', [
            'user_uuid' => $bridgeUserUuid,
        ]);
        $token = $response['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new BridgeApiException('Bridge n’a pas fourni de jeton d’accès valide.');
        }

        return $token;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getResources(string $firstPath, string $accessToken, string $expectedPath): array
    {
        $resources = [];
        $path = $firstPath;
        $pages = 0;
        do {
            if (++$pages > 100) {
                throw new BridgeApiException('La synchronisation Bridge contient trop de pages.');
            }
            $response = $this->request('GET', $path, null, $accessToken);
            $pageResources = $response['resources'] ?? null;
            if (!is_array($pageResources)) {
                throw new BridgeApiException('Bridge a renvoyé une liste bancaire invalide.');
            }
            array_push($resources, ...$pageResources);

            $nextPath = $response['pagination']['next_uri'] ?? null;
            if ($nextPath === null || $nextPath === 'null' || $nextPath === '') {
                $path = '';
            } elseif (!is_string($nextPath) || !str_starts_with($nextPath, $expectedPath.'?')) {
                throw new BridgeApiException('Bridge a renvoyé un lien de pagination invalide.');
            } else {
                $path = $nextPath;
            }
        } while ($path !== '');

        return $resources;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null, ?string $accessToken = null): array
    {
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new BridgeApiException('La connexion bancaire Bridge n’est pas configurée. Renseignez BRIDGE_CLIENT_ID et BRIDGE_CLIENT_SECRET.', 503);
        }

        $headers = [
            'Accept' => 'application/json',
            'Bridge-Version' => self::API_VERSION,
            'Client-Id' => $this->clientId,
            'Client-Secret' => $this->clientSecret,
        ];
        if ($accessToken !== null) {
            $headers['Authorization'] = 'Bearer '.$accessToken;
        }

        $options = [
            'headers' => $headers,
            'max_redirects' => 0,
            'timeout' => 20,
        ];
        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->httpClient->request($method, self::API_BASE.$path, $options);
            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface) {
            throw new BridgeApiException('Le service Bridge est momentanément injoignable. Réessayez plus tard.', 502);
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new BridgeApiException(
                'Bridge a refusé la demande (HTTP '.$statusCode.'). Vérifiez les identifiants de l’intégration ou réessayez plus tard.',
                $statusCode === 429 ? 429 : 502,
            );
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BridgeApiException('Bridge a renvoyé une réponse illisible.');
        }
        if (!is_array($data)) {
            throw new BridgeApiException('Bridge a renvoyé une réponse invalide.');
        }

        return $data;
    }

    private function remoteId(mixed $value, string $resource): string
    {
        if (!is_int($value) && !is_string($value) || !ctype_digit((string) $value) || (int) $value < 1) {
            throw new BridgeApiException('Bridge a renvoyé un identifiant de '.$resource.' invalide.');
        }

        return (string) $value;
    }

    private function currencyCode(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Z]{3}$/', $value)) {
            throw new BridgeApiException('Bridge a renvoyé un code devise invalide.');
        }

        return $value;
    }

    private function toMinor(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new BridgeApiException('Bridge a renvoyé un montant bancaire invalide.');
        }
        $minor = round((float) $value * 100, 0, PHP_ROUND_HALF_UP);
        if (!is_finite($minor) || abs($minor) > PHP_INT_MAX) {
            throw new BridgeApiException('Bridge a renvoyé un montant bancaire trop élevé.');
        }

        return (int) $minor;
    }

    private function accountType(string $type): string
    {
        return match (strtolower($type)) {
            'savings', 'deposit' => 'SAVINGS',
            'cash' => 'CASH',
            'investment', 'securities' => 'INVESTMENT',
            default => 'CURRENT',
        };
    }

    private function isValidDate(string $date): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches)) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }
}
