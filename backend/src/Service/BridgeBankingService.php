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

    public function createManagementSession(User $user, ?string $frontendOrigin): string
    {
        $bridgeUserUuid = $this->getOrCreateBridgeUser($user);
        $accessToken = $this->createAccessToken($bridgeUserUuid);
        $callbackUrl = $this->callbackUrl($frontendOrigin);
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

    private function callbackUrl(?string $frontendOrigin): string
    {
        $frontendUrl = $frontendOrigin ?? $this->frontendUrl;
        $parts = parse_url($frontendUrl);

        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array($parts['scheme'], ['http', 'https'], true)
            || isset($parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '/' && $parts['path'] !== '')) {
            throw new BridgeApiException('La configuration de l’URL du frontend est invalide.', 500);
        }

        return rtrim($frontendUrl, '/').'/?bridge=connected';
    }

    /**
     * @return list<array{accountId: string, name: string, type: string, currency: string, bridgeBalanceMinor: int, identifier: ?string}>
     */
    public function availableAccounts(User $user): array
    {
        $accounts = $this->getEnabledAccounts($this->accessTokenFor($user));

        return array_map(function (array $account): array {
            $name = trim((string) ($account['name'] ?? ''));

            return [
                'accountId' => $account['id'],
                'name' => $name !== '' ? $name : 'Compte bancaire',
                'type' => $this->accountType((string) ($account['type'] ?? '')),
                'currency' => $this->currencyCode($account['currency_code'] ?? null),
                'bridgeBalanceMinor' => $this->toMinor($account['balance'] ?? null),
                'identifier' => $this->maskIdentifier($account['iban'] ?? null),
            ];
        }, $accounts);
    }

    /**
     * @return array{accountCount: int, transactionCount: int, manualTransactionCount: int, categoryWarning: ?string}
     */
    public function synchronizeAccount(User $user, string $selectedAccountId): array
    {
        $selectedAccountId = $this->remoteId($selectedAccountId, 'compte');
        $accessToken = $this->accessTokenFor($user);
        $accounts = $this->getEnabledAccounts($accessToken);
        $selectedAccount = null;
        foreach ($accounts as $account) {
            if ($account['id'] === $selectedAccountId) {
                $selectedAccount = $account;
                break;
            }
        }
        if ($selectedAccount === null) {
            throw new BridgeApiException('Le compte choisi n’est pas accessible dans Bridge.', 422);
        }

        $categoryLanguage = str_starts_with($user->getLocale(), 'fr') ? 'fr' : 'en';
        $categoryWarning = null;
        try {
            $bridgeCategories = $this->flattenBridgeCategories(
                $this->getResources('/v3/aggregation/categories', null, '/v3/aggregation/categories', $categoryLanguage),
            );
        } catch (BridgeApiException $error) {
            if ($error->statusCode !== 501) {
                throw $error;
            }
            $bridgeCategories = [];
            $categoryWarning = 'Bridge n’a pas activé la récupération des catégories pour cette intégration. Les opérations ont été importées sans catégorie Bridge ; vous pouvez les classer manuellement.';
        }
        $transactions = $this->getResources('/v3/aggregation/transactions?limit=500', $accessToken, '/v3/aggregation/transactions');

        return $this->connection->transactional(function () use ($user, $selectedAccount, $selectedAccountId, $bridgeCategories, $categoryWarning, $transactions): array {
            $userId = $user->getId();
            $bridgeCategoryMap = $this->syncBridgeCategories($userId, $bridgeCategories);
            $currency = $this->currencyCode($selectedAccount['currency_code'] ?? null);
            $localAccountId = $this->connection->fetchOne(
                'SELECT account_id FROM bridge_accounts WHERE user_id = :user AND bridge_account_id = :remote',
                ['user' => $userId, 'remote' => $selectedAccountId],
            );

            if (!is_string($localAccountId)) {
                $localAccountId = Uuid::v7()->toRfc4122();
                $name = trim((string) ($selectedAccount['name'] ?? ''));
                $this->connection->insert('accounts', [
                    'id' => $localAccountId,
                    'user_id' => $userId,
                    'name' => mb_substr($name !== '' ? $name : 'Compte bancaire', 0, 100),
                    'type' => $this->accountType((string) ($selectedAccount['type'] ?? '')),
                    'bank_name' => 'Compte connecté',
                    'initial_balance_minor' => 0,
                    'currency' => $currency,
                    'color' => '#292B65',
                ]);
                $this->connection->insert('bridge_accounts', [
                    'user_id' => $userId,
                    'bridge_account_id' => $selectedAccountId,
                    'bridge_item_id' => $this->remoteId($selectedAccount['item_id'] ?? null, 'connexion'),
                    'account_id' => $localAccountId,
                ]);
            }

            $importedTransactions = 0;
            foreach ($transactions as $transaction) {
                if (!is_array($transaction)) {
                    throw new BridgeApiException('Bridge a renvoyé une opération bancaire invalide.');
                }

                $remoteAccountId = $this->remoteId($transaction['account_id'] ?? null, 'compte');
                if ($remoteAccountId !== $selectedAccountId) {
                    continue;
                }
                $transactionId = $this->remoteId($transaction['id'] ?? null, 'opération');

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
                $bridgeCategoryId = null;
                $categoryId = null;
                if (isset($transaction['category_id'])) {
                    $bridgeCategoryId = $this->remoteId($transaction['category_id'], 'catégorie');
                    $categoryId = $bridgeCategoryMap[$bridgeCategoryId] ?? null;
                }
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
                        (id, user_id, account_id, category_id, bridge_category_id, category_is_manual,
                         type, label, amount_minor, currency, transaction_date, description, payment_method,
                         bridge_transaction_id, deleted_at)
                     VALUES
                        (:id, :user, :account, :category, :bridgeCategory, FALSE, :type, :label, :amount,
                         :currency, :date, :description, :paymentMethod, :bridgeId, :deletedAt)
                     ON CONFLICT (user_id, bridge_transaction_id) DO UPDATE SET
                        account_id = EXCLUDED.account_id,
                        category_id = CASE WHEN financial_transactions.category_is_manual
                            THEN financial_transactions.category_id ELSE EXCLUDED.category_id END,
                        bridge_category_id = EXCLUDED.bridge_category_id,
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
                        'category' => $categoryId,
                        'bridgeCategory' => $bridgeCategoryId,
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

            $this->connection->update('accounts', [
                'initial_balance_minor' => 0,
            ], ['id' => $localAccountId, 'user_id' => $userId]);

            $manualTransactionCount = (int) $this->connection->fetchOne(
                'SELECT COUNT(*)
                 FROM financial_transactions
                 WHERE user_id = :user AND deleted_at IS NULL AND bridge_transaction_id IS NULL
                   AND (account_id = :account OR transfer_account_id = :account)',
                ['user' => $userId, 'account' => $localAccountId],
            );

            return [
                'accountCount' => 1,
                'transactionCount' => $importedTransactions,
                'manualTransactionCount' => $manualTransactionCount,
                'categoryWarning' => $categoryWarning,
            ];
        });
    }

    private function accessTokenFor(User $user): string
    {
        $bridgeUserUuid = $this->connection->fetchOne(
            'SELECT bridge_user_uuid FROM bridge_users WHERE user_id = :user',
            ['user' => $user->getId()],
        );
        if (!is_string($bridgeUserUuid) || $bridgeUserUuid === '') {
            throw new BridgeApiException('Connectez d’abord une banque avec Bridge.', 409);
        }

        return $this->createAccessToken($bridgeUserUuid);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getEnabledAccounts(string $accessToken): array
    {
        $accounts = $this->getResources('/v3/aggregation/accounts?limit=500', $accessToken, '/v3/aggregation/accounts');
        $enabledAccounts = [];

        foreach ($accounts as $account) {
            if (!is_array($account)) {
                throw new BridgeApiException('Bridge a renvoyé un compte bancaire invalide.');
            }
            $account['id'] = $this->remoteId($account['id'] ?? null, 'compte');
            $dataAccess = $account['data_access'] ?? null;
            if (!is_string($dataAccess)) {
                throw new BridgeApiException('Bridge n’a pas précisé l’autorisation d’accès à un compte.');
            }
            $dataAccess = strtolower($dataAccess);
            if ($dataAccess === 'disabled') {
                continue;
            }
            if ($dataAccess !== 'enabled') {
                throw new BridgeApiException('Bridge a renvoyé un statut d’accès à un compte invalide.');
            }
            $enabledAccounts[] = $account;
        }

        return $enabledAccounts;
    }

    /**
     * @param list<array<string, mixed>> $resources
     * @return list<array{id: string, name: string, parentId: ?string}>
     */
    private function flattenBridgeCategories(array $resources): array
    {
        $categories = [];
        $seen = [];

        foreach ($resources as $parent) {
            if (!is_array($parent)) {
                throw new BridgeApiException('Bridge a renvoyé une catégorie invalide.');
            }
            $parentId = $this->remoteId($parent['id'] ?? null, 'catégorie');
            $parentName = trim((string) ($parent['name'] ?? ''));
            if ($parentName === '' || !is_array($parent['categories'] ?? [])) {
                throw new BridgeApiException('Bridge a renvoyé une catégorie invalide.');
            }
            $this->appendBridgeCategory($categories, $seen, $parentId, $parentName, null);

            foreach ($parent['categories'] ?? [] as $child) {
                if (!is_array($child)) {
                    throw new BridgeApiException('Bridge a renvoyé une sous-catégorie invalide.');
                }
                $childId = $this->remoteId($child['id'] ?? null, 'catégorie');
                $childName = trim((string) ($child['name'] ?? ''));
                if ($childName === '') {
                    throw new BridgeApiException('Bridge a renvoyé une sous-catégorie invalide.');
                }
                $this->appendBridgeCategory($categories, $seen, $childId, $childName, $parentId);
            }
        }

        return $categories;
    }

    /**
     * @param list<array{id: string, name: string, parentId: ?string}> $categories
     * @param array<string, true> $seen
     */
    private function appendBridgeCategory(array &$categories, array &$seen, string $id, string $name, ?string $parentId): void
    {
        if (isset($seen[$id])) {
            throw new BridgeApiException('Bridge a renvoyé des identifiants de catégories en double.');
        }
        $seen[$id] = true;
        $categories[] = ['id' => $id, 'name' => mb_substr($name, 0, 100), 'parentId' => $parentId];
    }

    /**
     * @param list<array{id: string, name: string, parentId: ?string}> $bridgeCategories
     * @return array<string, string>
     */
    private function syncBridgeCategories(string $userId, array $bridgeCategories): array
    {
        $localIds = [];
        foreach ($bridgeCategories as $category) {
            $parentId = $category['parentId'] === null ? null : ($localIds[$category['parentId']] ?? null);
            if ($category['parentId'] !== null && $parentId === null) {
                throw new BridgeApiException('Bridge a renvoyé une hiérarchie de catégories invalide.');
            }
            $localCategory = $this->connection->fetchAssociative(
                'SELECT id, color FROM categories WHERE user_id = :user AND bridge_category_id = :bridgeCategory',
                ['user' => $userId, 'bridgeCategory' => $category['id']],
            );
            $values = [
                'parent_id' => $parentId,
                'name' => $category['name'],
                'type' => 'BOTH',
                'icon' => 'tag',
                'is_system' => true,
                'is_active' => true,
            ];
            if (is_array($localCategory) && is_string($localCategory['id'])) {
                $localId = $localCategory['id'];
                $this->connection->update('categories', $values, ['id' => $localId, 'user_id' => $userId]);
            } else {
                $localId = Uuid::v7()->toRfc4122();
                $this->connection->insert('categories', [
                    'id' => $localId,
                    'user_id' => $userId,
                    'bridge_category_id' => $category['id'],
                    'color' => $this->uniqueCategoryColor($userId, $category['id']),
                    ...$values,
                ]);
            }
            $localIds[$category['id']] = $localId;
        }

        return $localIds;
    }

    private function uniqueCategoryColor(string $userId, string $categoryId): string
    {
        $usedColors = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT color FROM categories WHERE user_id = :user AND is_active = TRUE',
            ['user' => $userId],
        ) as $color) {
            $usedColors[strtoupper((string) $color)] = true;
        }

        $startHue = hexdec(substr(hash('sha256', $categoryId), 0, 8)) % 360;
        for ($offset = 0; $offset < 360; ++$offset) {
            $candidate = $this->hslToHex(($startHue + $offset) % 360, 68, 46);
            if (!isset($usedColors[$candidate])) {
                return $candidate;
            }
        }

        return $this->hslToHex($startHue, 72, 54);
    }

    private function hslToHex(int $hue, int $saturation, int $lightness): string
    {
        $h = $hue / 360;
        $s = $saturation / 100;
        $l = $lightness / 100;
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - ($l * $s);
        $p = 2 * $l - $q;
        $channel = static function (float $value) use ($p, $q): int {
            if ($value < 0) {
                $value += 1;
            } elseif ($value > 1) {
                $value -= 1;
            }
            if ($value < 1 / 6) {
                return (int) round(($p + (($q - $p) * 6 * $value)) * 255);
            }
            if ($value < 1 / 2) {
                return (int) round($q * 255);
            }
            if ($value < 2 / 3) {
                return (int) round(($p + (($q - $p) * (2 / 3 - $value) * 6)) * 255);
            }

            return (int) round($p * 255);
        };

        return sprintf('#%02X%02X%02X',
            $channel($h + 1 / 3),
            $channel($h),
            $channel($h - 1 / 3),
        );
    }

    private function maskIdentifier(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $identifier = preg_replace('/\s+/', '', $value);
        if (!is_string($identifier)) {
            return null;
        }

        return strlen($identifier) > 7
            ? substr($identifier, 0, 4).' •••• '.substr($identifier, -3)
            : '•••• '.substr($identifier, -3);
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
    private function getResources(string $firstPath, ?string $accessToken, string $expectedPath, ?string $acceptLanguage = null): array
    {
        $resources = [];
        $path = $firstPath;
        $pages = 0;
        do {
            if (++$pages > 100) {
                throw new BridgeApiException('La synchronisation Bridge contient trop de pages.');
            }
            $response = $this->request('GET', $path, null, $accessToken, $acceptLanguage);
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
    private function request(string $method, string $path, ?array $body = null, ?string $accessToken = null, ?string $acceptLanguage = null): array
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
        if ($acceptLanguage !== null) {
            $headers['Accept-Language'] = $acceptLanguage;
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
            if (str_starts_with($path, '/v3/aggregation/categories') && in_array($statusCode, [403, 404], true)) {
                throw new BridgeApiException('La récupération des catégories Bridge est refusée. Demandez à Bridge d’activer cette fonctionnalité pour votre intégration.', 501);
            }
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
