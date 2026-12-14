<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\EmailNotificationService;
use App\Service\AnthropicApiException;
use App\Service\AnthropicAssistantService;
use App\Service\OpenExchangeRatesException;
use App\Service\OpenExchangeRatesService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1')]
final class ApiController extends AbstractController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly EmailNotificationService $emailNotifications,
    ) {
    }

    #[Route('/health', name: 'api_health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return $this->json(['status' => 'ok', 'app' => 'Finora API']);
    }

    #[Route('/auth/csrf', name: 'api_csrf', methods: ['GET'])]
    public function csrf(CsrfTokenManagerInterface $csrfTokenManager): JsonResponse
    {
        return $this->json(['token' => $csrfTokenManager->getToken('api')->getValue()]);
    }

    #[Route('/auth/register', name: 'api_register', methods: ['POST'])]
    public function register(Request $request, UserPasswordHasherInterface $passwordHasher): JsonResponse
    {
        $data = $request->toArray();
        $email = filter_var(trim((string) ($data['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $firstName = trim((string) ($data['firstName'] ?? ''));
        $lastName = trim((string) ($data['lastName'] ?? ''));
        $password = (string) ($data['password'] ?? '');

        if (!$email || $firstName === '' || $lastName === '' || mb_strlen($password) < 12) {
            return $this->json([
                'error' => 'Vérifiez les champs. Le mot de passe doit contenir au moins 12 caractères.',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user = new User($email, $firstName, $lastName);
        $user->setPassword($passwordHasher->hashPassword($user, $password));

        $this->connection->beginTransaction();
        try {
            $this->entityManager->persist($user);
            $this->entityManager->flush();
            $this->createStarterCategories($user->getId());
            $this->connection->commit();
        } catch (UniqueConstraintViolationException) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            return $this->json(['error' => 'Cette adresse est déjà associée à un compte. Connectez-vous avec vos identifiants.'], JsonResponse::HTTP_CONFLICT);
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        $this->emailNotifications->notify(
            $user->getId(),
            'account:created:'.$user->getId(),
            'Bienvenue sur samakalpè',
            'Votre compte est créé. Vous pouvez maintenant vous connecter et commencer à suivre vos finances.',
        );

        return $this->json(['message' => 'Votre compte Finora est créé. Vous pouvez vous connecter.'], JsonResponse::HTTP_CREATED);
    }

    #[Route('/auth/login', name: 'api_login', methods: ['POST'])]
    public function login(): JsonResponse
    {
        return $this->json(['error' => 'Connexion invalide.'], JsonResponse::HTTP_UNAUTHORIZED);
    }

    #[Route('/auth/logout', name: 'api_logout', methods: ['POST'])]
    public function logout(Request $request, TokenStorageInterface $tokenStorage): JsonResponse
    {
        $tokenStorage->setToken(null);
        $request->getSession()->invalidate();

        return $this->json(['message' => 'Déconnexion réussie.']);
    }

    #[Route('/auth/me', name: 'api_me', methods: ['GET'])]
    public function me(): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json([
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'currency' => $user->getCurrency(),
            'locale' => $user->getLocale(),
        ]);
    }

    #[Route('/auth/preferences', name: 'api_preferences_update', methods: ['PATCH'])]
    public function updatePreferences(Request $request, OpenExchangeRatesService $exchangeRates): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $data = $request->toArray();
        $currency = strtoupper((string) ($data['currency'] ?? ''));
        $locale = (string) ($data['locale'] ?? '');

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1 || !in_array($locale, ['fr', 'en', 'es'], true)) {
            return $this->json(['error' => 'La devise ou la langue sélectionnée n’est pas prise en charge.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            if (!array_key_exists($currency, $exchangeRates->currencies())) {
                return $this->json(['error' => 'La devise sélectionnée n’est pas prise en charge.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }
        } catch (OpenExchangeRatesException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }

        $this->connection->update('users', ['currency' => $currency, 'locale' => $locale], ['id' => $user->getId()]);
        $user->setCurrency($currency);
        $user->setLocale($locale);

        return $this->json([
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'currency' => $user->getCurrency(),
            'locale' => $user->getLocale(),
        ]);
    }

    #[Route('/auth/me', name: 'api_profile_update', methods: ['PATCH'])]
    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $data = $request->toArray();
        $firstName = trim((string) ($data['firstName'] ?? ''));
        $lastName = trim((string) ($data['lastName'] ?? ''));
        $email = filter_var(trim((string) ($data['email'] ?? '')), FILTER_VALIDATE_EMAIL);

        if ($firstName === '' || mb_strlen($firstName) > 80 || $lastName === '' || mb_strlen($lastName) > 80 || !$email) {
            return $this->json(['error' => 'Vérifiez votre prénom, votre nom et votre adresse e-mail.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->connection->update('users', [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => mb_strtolower($email),
            ], ['id' => $user->getId()]);
        } catch (UniqueConstraintViolationException) {
            return $this->json(['error' => 'Cette adresse e-mail est déjà utilisée par un autre compte.'], JsonResponse::HTTP_CONFLICT);
        }

        $user->setFirstName($firstName);
        $user->setLastName($lastName);
        $user->setEmail($email);

        return $this->json([
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'currency' => $user->getCurrency(),
            'locale' => $user->getLocale(),
        ]);
    }

    #[Route('/accounts', name: 'api_accounts_list', methods: ['GET'])]
    public function accounts(): JsonResponse
    {
        $userId = $this->userId();
        $accounts = $this->connection->fetchAllAssociative(
            'SELECT a.id, a.name, a.type, a.bank_name AS "bankName", a.currency, a.color,
                    a.initial_balance_minor AS "initialBalanceMinor", a.created_at AS "createdAt",
                    EXISTS(SELECT 1 FROM bridge_accounts ba WHERE ba.user_id = a.user_id AND ba.account_id = a.id) AS "isBridge",
                    a.initial_balance_minor + COALESCE(t.balance_change, 0) AS "balanceMinor"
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
             WHERE a.user_id = :user AND a.archived_at IS NULL
             ORDER BY a.created_at',
            ['user' => $userId],
        );

        return $this->json($accounts);
    }

    #[Route('/accounts', name: 'api_accounts_create', methods: ['POST'])]
    public function createAccount(Request $request, OpenExchangeRatesService $exchangeRates): JsonResponse
    {
        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $type = strtoupper((string) ($data['type'] ?? 'CURRENT'));
        $initialBalance = filter_var($data['initialBalanceMinor'] ?? 0, FILTER_VALIDATE_INT);
        $currency = strtoupper((string) ($data['currency'] ?? 'EUR'));
        $allowedTypes = ['CURRENT', 'SAVINGS', 'CASH', 'INVESTMENT'];

        if ($name === '' || !in_array($type, $allowedTypes, true) || $initialBalance === false
            || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return $this->json(['error' => 'Les informations du compte sont invalides.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            if (!array_key_exists($currency, $exchangeRates->currencies())) {
                return $this->json(['error' => 'La devise du compte n’est pas prise en charge.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }
        } catch (OpenExchangeRatesException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }

        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('accounts', [
            'id' => $id,
            'user_id' => $this->userId(),
            'name' => mb_substr($name, 0, 100),
            'type' => $type,
            'bank_name' => trim((string) ($data['bankName'] ?? '')) ?: null,
            'initial_balance_minor' => $initialBalance,
            'currency' => $currency,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($data['color'] ?? '')) ? $data['color'] : '#2479E8',
        ]);

        return $this->json(['id' => $id], JsonResponse::HTTP_CREATED);
    }

    #[Route('/accounts/{id}', name: 'api_accounts_update', methods: ['PATCH'])]
    public function updateAccount(string $id, Request $request): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Compte introuvable.'], 404);
        }

        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $type = strtoupper((string) ($data['type'] ?? ''));
        $initialBalance = filter_var($data['initialBalanceMinor'] ?? 0, FILTER_VALIDATE_INT);
        if ($name === '' || !in_array($type, ['CURRENT', 'SAVINGS', 'CASH', 'INVESTMENT'], true) || $initialBalance === false) {
            return $this->json(['error' => 'Le nom ou le type du compte est invalide.'], 422);
        }

        $isBridgeAccount = (bool) $this->connection->fetchOne(
            'SELECT 1 FROM bridge_accounts WHERE user_id = :user AND account_id = :account',
            ['user' => $this->userId(), 'account' => $id],
        );
        if ($isBridgeAccount && $initialBalance !== 0) {
            return $this->json(['error' => 'Le solde d’un compte Bridge est calculé à partir de ses opérations.'], 422);
        }

        $updated = $this->connection->update('accounts', [
            'name' => mb_substr($name, 0, 100),
            'type' => $type,
            'bank_name' => trim((string) ($data['bankName'] ?? '')) ?: null,
            'initial_balance_minor' => $initialBalance,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($data['color'] ?? '')) ? $data['color'] : '#2479E8',
        ], ['id' => $id, 'user_id' => $this->userId(), 'archived_at' => null]);

        return $updated ? $this->json(['message' => 'Compte mis à jour.']) : $this->json(['error' => 'Compte introuvable.'], 404);
    }

    #[Route('/accounts/{id}', name: 'api_accounts_delete', methods: ['DELETE'])]
    public function deleteAccount(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Compte introuvable.'], 404);
        }

        $userId = $this->userId();
        $this->connection->beginTransaction();
        try {
            if (!$this->connection->fetchOne('SELECT 1 FROM accounts WHERE id = :id AND user_id = :user', ['id' => $id, 'user' => $userId])) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Compte introuvable.'], 404);
            }

            $goals = $this->connection->fetchAllAssociative(
                'SELECT id, saved_amount_minor FROM savings_goals WHERE user_id = :user ORDER BY id FOR UPDATE',
                ['user' => $userId],
            );
            $account = $this->connection->fetchAssociative(
                'SELECT id FROM accounts WHERE id = :id AND user_id = :user FOR UPDATE',
                ['id' => $id, 'user' => $userId],
            );
            if ($account === false) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Compte introuvable.'], 404);
            }

            $savedByGoal = [];
            foreach ($goals as $goal) {
                $savedByGoal[$goal['id']] = (int) $goal['saved_amount_minor'];
            }
            $contributionDeltas = $this->connection->fetchAllAssociative(
                'SELECT c.savings_goal_id AS "goalId", SUM(c.amount_minor) AS "deltaMinor"
                 FROM savings_goal_contributions c
                 INNER JOIN savings_goals g ON g.id = c.savings_goal_id
                 WHERE c.account_id = :account AND g.user_id = :user
                 GROUP BY c.savings_goal_id',
                ['account' => $id, 'user' => $userId],
            );
            $goalBalancesAfterDelete = [];
            foreach ($contributionDeltas as $delta) {
                $goalId = $delta['goalId'];
                $newSavedAmount = ($savedByGoal[$goalId] ?? 0) - (int) $delta['deltaMinor'];
                if ($newSavedAmount < 0) {
                    $this->connection->rollBack();

                    return $this->json([
                        'error' => 'La suppression est bloquée : elle ferait passer un objectif d’épargne sous zéro. Corrigez d’abord ses mouvements.',
                    ], 409);
                }
                $goalBalancesAfterDelete[$goalId] = $newSavedAmount;
            }

            foreach ($goalBalancesAfterDelete as $goalId => $savedAmount) {
                $this->connection->update('savings_goals', ['saved_amount_minor' => $savedAmount], ['id' => $goalId, 'user_id' => $userId]);
            }

            $this->connection->executeStatement(
                'DELETE FROM financial_transactions
                 WHERE user_id = :user AND (account_id = :account OR transfer_account_id = :account)',
                ['user' => $userId, 'account' => $id],
            );
            $this->connection->delete('budgets', ['user_id' => $userId, 'account_id' => $id]);
            $this->connection->executeStatement(
                'DELETE FROM savings_goal_contributions c
                 USING savings_goals g
                 WHERE c.savings_goal_id = g.id AND g.user_id = :user AND c.account_id = :account',
                ['user' => $userId, 'account' => $id],
            );
            $this->connection->delete('accounts', ['id' => $id, 'user_id' => $userId]);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $this->json(['message' => 'Compte et données associées supprimés définitivement.']);
    }

    #[Route('/transactions', name: 'api_transactions_list', methods: ['GET'])]
    public function transactions(Request $request): JsonResponse
    {
        $conditions = ['t.user_id = :user', 't.deleted_at IS NULL'];
        $parameters = ['user' => $this->userId()];
        foreach (['type' => 't.type', 'categoryId' => 't.category_id'] as $key => $column) {
            $value = $request->query->get($key);
            if ($value !== null && $value !== '') {
                $conditions[] = $column.' = :'.$key;
                $parameters[$key] = $value;
            }
        }
        $accountId = (string) $request->query->get('accountId', '');
        if ($accountId !== '') {
            if (!Uuid::isValid($accountId)) {
                return $this->json(['error' => 'Le compte sélectionné est invalide.'], 422);
            }
            $conditions[] = '(t.account_id = :accountId OR t.transfer_account_id = :accountId)';
            $parameters['accountId'] = $accountId;
        }
        $search = trim((string) $request->query->get('search', ''));
        if ($search !== '') {
            $conditions[] = 't.label ILIKE :search';
            $parameters['search'] = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
        }
        foreach (['dateFrom' => '>=', 'dateTo' => '<='] as $key => $operator) {
            $value = (string) $request->query->get($key, '');
            if ($value !== '') {
                if (!$this->isValidDate($value)) {
                    return $this->json(['error' => 'La période demandée est invalide.'], 400);
                }
                $conditions[] = 't.transaction_date '.$operator.' :'.$key;
                $parameters[$key] = $value;
            }
        }
        $limit = max(1, min(1000, $request->query->getInt('limit', 200)));

        $transactions = $this->connection->fetchAllAssociative(
            'SELECT t.id, t.label, t.type, t.amount_minor AS "amountMinor", t.currency,
                    t.transaction_date AS "transactionDate",
                    a.name AS "accountName", transfer_account.name AS "transferAccountName", c.name AS "categoryName",
                    t.account_id AS "accountId", t.transfer_account_id AS "transferAccountId",
                    t.category_id AS "categoryId", t.description, t.payment_method AS "paymentMethod",
                    COALESCE((SELECT json_agg(tt.theme_id::text) FROM transaction_themes tt WHERE tt.transaction_id = t.id), \'[]\'::json)::text AS "themeIds"
             FROM financial_transactions t
             INNER JOIN accounts a ON a.id = t.account_id AND a.user_id = t.user_id
             LEFT JOIN accounts transfer_account ON transfer_account.id = t.transfer_account_id AND transfer_account.user_id = t.user_id
             LEFT JOIN categories c ON c.id = t.category_id
             WHERE '.implode(' AND ', $conditions).'
             ORDER BY t.transaction_date DESC, t.created_at DESC LIMIT '.$limit,
            $parameters,
        );

        foreach ($transactions as &$transaction) {
            $transaction['themeIds'] = json_decode($transaction['themeIds'], true, flags: JSON_THROW_ON_ERROR);
        }
        unset($transaction);

        return $this->json($transactions);
    }

    #[Route('/transactions', name: 'api_transactions_create', methods: ['POST'])]
    #[Route('/transfers', name: 'api_transfers_create', methods: ['POST'])]
    public function createTransaction(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $userId = $this->userId();
        $label = trim((string) ($data['label'] ?? ''));
        $isTransfer = $request->getPathInfo() === '/api/v1/transfers';
        $type = $isTransfer ? 'TRANSFER' : strtoupper((string) ($data['type'] ?? ''));
        $amount = filter_var($data['amountMinor'] ?? null, FILTER_VALIDATE_INT);
        $accountId = (string) ($data['accountId'] ?? '');
        $transferAccountId = (string) ($data['transferAccountId'] ?? '');
        $date = (string) ($data['transactionDate'] ?? '');
        $categoryId = !empty($data['categoryId']) ? (string) $data['categoryId'] : null;
        $themeIds = $data['themeIds'] ?? [];

        if ($label === '' || !in_array($type, ['INCOME', 'EXPENSE', 'TRANSFER'], true) || $amount === false || $amount < 1
            || !Uuid::isValid($accountId) || !$this->isValidDate($date)
            || ($isTransfer && (!Uuid::isValid($transferAccountId) || $transferAccountId === $accountId))
            || !is_array($themeIds) || count($themeIds) > 5 || count(array_unique($themeIds)) !== count($themeIds)) {
            return $this->json(['error' => 'Vérifiez le libellé, le montant, le compte et la date.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$this->connection->fetchOne('SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL', [
            'id' => $accountId,
            'user' => $userId,
        ])) {
            return $this->json(['error' => 'Le compte sélectionné est introuvable.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($isTransfer && !$this->connection->fetchOne('SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL', [
            'id' => $transferAccountId,
            'user' => $userId,
        ])) {
            return $this->json(['error' => 'Le compte destinataire est introuvable.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($categoryId !== null && (!Uuid::isValid($categoryId) || !$this->connection->fetchOne(
            'SELECT 1 FROM categories WHERE id = :id AND is_active = TRUE AND (user_id = :user OR user_id IS NULL) AND type IN (:type, \'BOTH\')',
            ['id' => $categoryId, 'user' => $userId, 'type' => $type],
        ))) {
            return $this->json(['error' => 'La catégorie sélectionnée est invalide.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }
        foreach ($themeIds as $themeId) {
            if (!is_string($themeId) || !Uuid::isValid($themeId) || !$this->connection->fetchOne(
                'SELECT 1 FROM themes WHERE id = :id AND user_id = :user AND is_active = TRUE',
                ['id' => $themeId, 'user' => $userId],
            )) {
                return $this->json(['error' => 'Un thème sélectionné est invalide.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $id = Uuid::v7()->toRfc4122();
        $this->connection->beginTransaction();
        try {
            $this->connection->insert('financial_transactions', [
                'id' => $id,
                'user_id' => $userId,
                'account_id' => $accountId,
                'transfer_account_id' => $isTransfer ? $transferAccountId : null,
                'category_id' => $categoryId,
                'type' => $type,
                'label' => mb_substr($label, 0, 180),
                'amount_minor' => $amount,
                'currency' => 'EUR',
                'transaction_date' => $date,
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'payment_method' => strtoupper((string) ($data['paymentMethod'] ?? 'CARD')),
            ]);
            foreach ($themeIds as $themeId) {
                $this->connection->insert('transaction_themes', ['transaction_id' => $id, 'theme_id' => $themeId]);
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        $this->emailNotifications->notify(
            $userId,
            'transaction:'.$id,
            'Une opération a été enregistrée dans samakalpè',
            'Une nouvelle opération a été ajoutée à votre espace financier.',
        );

        return $this->json(['id' => $id], JsonResponse::HTTP_CREATED);
    }

    #[Route('/transactions/{id}', name: 'api_transactions_update', methods: ['PATCH'])]
    public function updateTransaction(string $id, Request $request): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Opération introuvable.'], 404);
        }

        $data = $request->toArray();
        $userId = $this->userId();
        $label = trim((string) ($data['label'] ?? ''));
        $type = strtoupper((string) ($data['type'] ?? ''));
        $amount = filter_var($data['amountMinor'] ?? null, FILTER_VALIDATE_INT);
        $accountId = (string) ($data['accountId'] ?? '');
        $transferAccountId = (string) ($data['transferAccountId'] ?? '');
        $date = (string) ($data['transactionDate'] ?? '');
        $categoryId = !empty($data['categoryId']) ? (string) $data['categoryId'] : null;
        $themeIds = $data['themeIds'] ?? [];

        if ($label === '' || !in_array($type, ['INCOME', 'EXPENSE', 'TRANSFER'], true) || $amount === false || $amount < 1
            || !Uuid::isValid($accountId) || !$this->isValidDate($date)
            || ($type === 'TRANSFER' && (!Uuid::isValid($transferAccountId) || $transferAccountId === $accountId))
            || !is_array($themeIds) || count($themeIds) > 5 || count(array_unique($themeIds)) !== count($themeIds)) {
            return $this->json(['error' => 'Vérifiez le libellé, le montant, le compte et la date.'], 422);
        }

        foreach (array_filter([$accountId, $type === 'TRANSFER' ? $transferAccountId : null]) as $selectedAccountId) {
            if (!$this->connection->fetchOne(
                'SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL',
                ['id' => $selectedAccountId, 'user' => $userId],
            )) {
                return $this->json(['error' => 'Un compte sélectionné est introuvable.'], 422);
            }
        }
        if ($categoryId !== null && (!Uuid::isValid($categoryId) || !$this->connection->fetchOne(
            'SELECT 1 FROM categories WHERE id = :id AND is_active = TRUE AND (user_id = :user OR user_id IS NULL) AND type IN (:type, \'BOTH\')',
            ['id' => $categoryId, 'user' => $userId, 'type' => $type],
        ))) {
            return $this->json(['error' => 'La catégorie sélectionnée est invalide.'], 422);
        }
        foreach ($themeIds as $themeId) {
            if (!is_string($themeId) || !Uuid::isValid($themeId) || !$this->connection->fetchOne(
                'SELECT 1 FROM themes WHERE id = :id AND user_id = :user AND is_active = TRUE',
                ['id' => $themeId, 'user' => $userId],
            )) {
                return $this->json(['error' => 'Un thème sélectionné est invalide.'], 422);
            }
        }

        $this->connection->beginTransaction();
        try {
            $changes = [
                'account_id' => $accountId,
                'transfer_account_id' => $type === 'TRANSFER' ? $transferAccountId : null,
                'category_id' => $type === 'TRANSFER' ? null : $categoryId,
                'type' => $type,
                'label' => mb_substr($label, 0, 180),
                'amount_minor' => $amount,
                'transaction_date' => $date,
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'payment_method' => strtoupper(mb_substr((string) ($data['paymentMethod'] ?? 'CARD'), 0, 30)),
                'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ];
            $bridgeTransactionId = $this->connection->fetchOne(
                'SELECT bridge_transaction_id FROM financial_transactions
                 WHERE id = :id AND user_id = :user AND deleted_at IS NULL',
                ['id' => $id, 'user' => $userId],
            );
            if ($bridgeTransactionId !== false && $bridgeTransactionId !== null) {
                $changes['category_is_manual'] = true;
            }
            $updated = $this->connection->update('financial_transactions', $changes, ['id' => $id, 'user_id' => $userId, 'deleted_at' => null]);
            if (!$updated) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Opération introuvable.'], 404);
            }

            $this->connection->delete('transaction_themes', ['transaction_id' => $id]);
            foreach ($type === 'TRANSFER' ? [] : $themeIds as $themeId) {
                $this->connection->insert('transaction_themes', ['transaction_id' => $id, 'theme_id' => $themeId]);
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $this->json(['message' => 'Opération mise à jour.']);
    }

    #[Route('/transactions/{id}', name: 'api_transactions_delete', methods: ['DELETE'])]
    public function deleteTransaction(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Opération introuvable.'], 404);
        }
        $affected = $this->connection->update('financial_transactions', [
            'deleted_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => $id, 'user_id' => $this->userId()]);

        return $affected ? $this->json(['message' => 'Opération supprimée.']) : $this->json(['error' => 'Opération introuvable.'], 404);
    }

    #[Route('/analytics/overview', name: 'api_analytics_overview', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $userId = $this->userId();
        $accountId = $request->query->get('accountId');
        if ($accountId === '') {
            $accountId = null;
        }
        if ($accountId !== null && (!is_string($accountId) || !Uuid::isValid($accountId)
            || !$this->connection->fetchOne(
                'SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL',
                ['id' => $accountId, 'user' => $userId],
            ))) {
            return $this->json(['error' => 'Le compte sélectionné est invalide.'], 422);
        }
        $month = $request->query->get('month', (new \DateTimeImmutable())->format('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $this->json(['error' => 'Le mois demandé est invalide.'], 400);
        }
        $start = $month.'-01';
        $end = (new \DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
        $accountCondition = $accountId === null ? '' : ' AND account_id = :accountId';
        $accountParameters = $accountId === null ? [] : ['accountId' => $accountId];
        $totals = $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(CASE WHEN type = \'INCOME\' THEN amount_minor ELSE 0 END), 0) AS income,
                    COALESCE(SUM(CASE WHEN type = \'EXPENSE\' THEN amount_minor ELSE 0 END), 0) AS expenses,
                    COUNT(*) AS transaction_count
             FROM financial_transactions
             WHERE user_id = :user AND deleted_at IS NULL AND type IN (\'INCOME\', \'EXPENSE\')
               AND transaction_date >= :start AND transaction_date < :end'.$accountCondition,
            ['user' => $userId, 'start' => $start, 'end' => $end] + $accountParameters,
        );
        $balance = $this->connection->fetchOne(
            'SELECT COALESCE(SUM(a.initial_balance_minor + COALESCE(t.balance_change, 0)), 0)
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
             WHERE a.user_id = :user AND a.archived_at IS NULL'.($accountId === null ? '' : ' AND a.id = :accountId'),
            ['user' => $userId] + $accountParameters,
        );
        $openingBalance = $this->connection->fetchOne(
            'SELECT COALESCE(SUM(a.initial_balance_minor + COALESCE(t.balance_change, 0)), 0)
             FROM accounts a
             LEFT JOIN (
               SELECT movements.account_id, SUM(movements.balance_change) AS balance_change
               FROM (
                   SELECT account_id, SUM(CASE WHEN type = \'INCOME\' THEN amount_minor WHEN type IN (\'EXPENSE\', \'TRANSFER\') THEN -amount_minor ELSE 0 END) AS balance_change
                   FROM financial_transactions
                   WHERE user_id = :user AND deleted_at IS NULL AND transaction_date < :start
                   GROUP BY account_id
                   UNION ALL
                   SELECT transfer_account_id AS account_id, SUM(amount_minor) AS balance_change
                   FROM financial_transactions
                   WHERE user_id = :user AND type = \'TRANSFER\' AND deleted_at IS NULL AND transaction_date < :start
                   GROUP BY transfer_account_id
                   UNION ALL
                   SELECT c.account_id, -SUM(c.amount_minor) AS balance_change
                   FROM savings_goal_contributions c
                   JOIN savings_goals g ON g.id = c.savings_goal_id
                   WHERE g.user_id = :user AND c.account_id IS NOT NULL AND c.contribution_date < :start
                   GROUP BY c.account_id
               ) movements
               GROUP BY movements.account_id
             ) t ON t.account_id = a.id
             WHERE a.user_id = :user AND a.archived_at IS NULL'.($accountId === null ? '' : ' AND a.id = :accountId'),
            ['user' => $userId, 'start' => $start] + $accountParameters,
        );
        $cashFlow = $this->cashFlow($userId, $month, $accountId);
        $categories = $this->connection->fetchAllAssociative(
            'SELECT COALESCE(c.name, \'Sans catégorie\') AS name, SUM(t.amount_minor) AS amount_minor, COALESCE(c.color, \'#94A3B8\') AS color
             FROM financial_transactions t LEFT JOIN categories c ON c.id = t.category_id
             WHERE t.user_id = :user AND t.type = \'EXPENSE\' AND t.deleted_at IS NULL
               AND t.transaction_date >= :start AND t.transaction_date < :end'.($accountId === null ? '' : ' AND t.account_id = :accountId').'
             GROUP BY c.name, c.color ORDER BY amount_minor DESC LIMIT 6',
            ['user' => $userId, 'start' => $start, 'end' => $end] + $accountParameters,
        );
        $recent = $this->connection->fetchAllAssociative(
            'SELECT t.id, t.label, t.type, t.amount_minor AS "amountMinor", t.currency,
                    t.transaction_date AS "transactionDate", a.name AS "accountName", c.name AS "categoryName"
             FROM financial_transactions t
             JOIN accounts a ON a.id = t.account_id
             LEFT JOIN categories c ON c.id = t.category_id
             WHERE t.user_id = :user AND t.deleted_at IS NULL AND t.type IN (\'INCOME\', \'EXPENSE\')'.($accountId === null ? '' : ' AND t.account_id = :accountId').'
             ORDER BY t.transaction_date DESC, t.created_at DESC LIMIT 5',
            ['user' => $userId] + $accountParameters,
        );

        $income = (int) $totals['income'];
        $expenses = (int) $totals['expenses'];

        return $this->json([
            'month' => $month,
            'currency' => 'EUR',
            'balanceMinor' => (int) $balance,
            'openingBalanceMinor' => (int) $openingBalance,
            'incomeMinor' => $income,
            'expensesMinor' => $expenses,
            'savingsRate' => $income === 0 ? null : round((($income - $expenses) / $income) * 100, 1),
            'transactionCount' => (int) $totals['transaction_count'],
            'cashFlow' => $cashFlow,
            'categories' => $categories,
            'recentTransactions' => $recent,
        ]);
    }

    #[Route('/analytics/intelligence', name: 'api_analytics_intelligence', methods: ['GET'])]
    public function intelligence(Request $request): JsonResponse
    {
        $userId = $this->userId();
        $accountId = $request->query->get('accountId');
        if ($accountId === '') {
            $accountId = null;
        }
        if ($accountId !== null && (!is_string($accountId) || !Uuid::isValid($accountId)
            || !$this->connection->fetchOne(
                'SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL',
                ['id' => $accountId, 'user' => $userId],
            ))) {
            return $this->json(['error' => 'Le compte sélectionné est invalide.'], 422);
        }

        $month = $request->query->get('month', (new \DateTimeImmutable())->format('Y-m'));
        if (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $this->json(['error' => 'Le mois demandé est invalide.'], 400);
        }

        $end = (new \DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m-d');
        $start = (new \DateTimeImmutable($month.'-01'))->modify('-11 months')->format('Y-m-d');
        $accountCondition = $accountId === null ? '' : ' AND account_id = :accountId';
        $parameters = ['user' => $userId, 'start' => $start, 'end' => $end];
        if ($accountId !== null) {
            $parameters['accountId'] = $accountId;
        }

        $transactions = $this->connection->fetchAllAssociative(
            'SELECT t.id, t.label, t.type, t.amount_minor AS "amountMinor", t.transaction_date AS "transactionDate",
                    COALESCE(c.name, \'Sans catégorie\') AS "categoryName"
             FROM financial_transactions t
             LEFT JOIN categories c ON c.id = t.category_id
             WHERE t.user_id = :user AND t.deleted_at IS NULL AND t.type IN (\'INCOME\', \'EXPENSE\')
               AND t.transaction_date >= :start AND t.transaction_date < :end'.$accountCondition.'
             ORDER BY t.transaction_date',
            $parameters,
        );

        $cashFlow = $this->cashFlow($userId, $month, $accountId);
        $currentCashFlow = $cashFlow[count($cashFlow) - 1];
        $income = (int) $currentCashFlow['income'];
        $expenses = (int) $currentCashFlow['expenses'];
        $savingsRate = $income === 0 ? null : round((($income - $expenses) / $income) * 100, 1);
        $expenseRatio = $income === 0 ? null : round(($expenses / $income) * 100, 1);

        $expenseValues = array_map(static fn(array $row): int => (int) $row['expenses'], $cashFlow);
        $expenseAverage = count($expenseValues) > 0 ? array_sum($expenseValues) / count($expenseValues) : 0.0;
        $expenseVariance = 0.0;
        foreach ($expenseValues as $value) {
            $expenseVariance += (($value - $expenseAverage) ** 2);
        }
        $expenseVolatility = $expenseAverage === 0.0
            ? 0.0
            : round((sqrt($expenseVariance / count($expenseValues)) / $expenseAverage) * 100, 1);

        $categoryTotals = [];
        $recurringPatterns = [];
        $currentTransactions = [];
        foreach ($transactions as $transaction) {
            $period = substr((string) $transaction['transactionDate'], 0, 7);
            if ($transaction['type'] !== 'EXPENSE') {
                continue;
            }
            $amount = (int) $transaction['amountMinor'];
            if ($period === $month) {
                $category = (string) $transaction['categoryName'];
                $categoryTotals[$category] = ($categoryTotals[$category] ?? 0) + $amount;
                $currentTransactions[] = $transaction;
            }
            $pattern = mb_strtolower((string) $transaction['label']).'|'.$amount;
            $recurringPatterns[$pattern][$period] = true;
        }

        arsort($categoryTotals);
        $topCategory = array_key_first($categoryTotals);
        $topCategoryAmount = $topCategory === null ? 0 : (int) $categoryTotals[$topCategory];
        $topCategoryShare = $expenses === 0 ? 0.0 : round(($topCategoryAmount / $expenses) * 100, 1);

        $recurringExpenseMinor = 0;
        $recurringExpenseCount = 0;
        foreach ($recurringPatterns as $pattern => $periods) {
            if (count($periods) < 3) {
                continue;
            }
            $recurringExpenseCount++;
            $amount = (int) substr((string) strrchr($pattern, '|'), 1);
            if (isset($periods[$month])) {
                $recurringExpenseMinor += $amount;
            }
        }
        $fixedCostRatio = $expenses === 0 ? 0.0 : round(($recurringExpenseMinor / $expenses) * 100, 1);

        $categorySamples = [];
        foreach ($transactions as $transaction) {
            $period = substr((string) $transaction['transactionDate'], 0, 7);
            if ($transaction['type'] !== 'EXPENSE' || $period >= $month || $period < (new \DateTimeImmutable($month.'-01'))->modify('-6 months')->format('Y-m')) {
                continue;
            }
            $categorySamples[(string) $transaction['categoryName']][] = (int) $transaction['amountMinor'];
        }

        $anomalies = [];
        foreach ($currentTransactions as $transaction) {
            $samples = $categorySamples[(string) $transaction['categoryName']] ?? [];
            if (count($samples) < 3) {
                continue;
            }
            $average = array_sum($samples) / count($samples);
            $variance = 0.0;
            foreach ($samples as $sample) {
                $variance += (($sample - $average) ** 2);
            }
            $standardDeviation = sqrt($variance / count($samples));
            $threshold = max($average * 2, $average + (2 * $standardDeviation));
            $amount = (int) $transaction['amountMinor'];
            if ($amount >= $threshold) {
                $anomalies[] = [
                    'transactionId' => (string) $transaction['id'],
                    'title' => (string) $transaction['label'],
                    'category' => (string) $transaction['categoryName'],
                    'amountMinor' => $amount,
                    'severity' => $amount >= $average * 3 ? 'high' : 'medium',
                    'message' => 'Cette dépense est nettement supérieure à l’habitude de cette catégorie.',
                ];
            }
        }
        usort($anomalies, static fn(array $left, array $right): int => $right['amountMinor'] <=> $left['amountMinor']);

        $fullMonths = array_slice($cashFlow, 0, 5);
        $fullMonthNets = array_map(static fn(array $row): int => (int) $row['income'] - (int) $row['expenses'], $fullMonths);
        $monthlyNetAverage = count($fullMonthNets) > 0 ? (int) round(array_sum($fullMonthNets) / count($fullMonthNets)) : 0;
        $currentBalance = $this->balanceMinor($userId, $accountId);
        $forecast = [];
        for ($index = 1; $index <= 3; $index++) {
            $period = (new \DateTimeImmutable($month.'-01'))->modify("+{$index} months")->format('Y-m');
            $forecast[] = [
                'period' => $period,
                'projectedBalanceMinor' => $currentBalance + ($monthlyNetAverage * $index),
            ];
        }
        $confidence = count($fullMonthNets) >= 4 ? 'high' : (count($fullMonthNets) >= 2 ? 'medium' : 'low');

        $recommendations = [];
        $projectedBalance = $forecast[2]['projectedBalanceMinor'];
        if ($projectedBalance < 0) {
            $recommendations[] = [
                'priority' => 'high',
                'title' => 'Risque de solde négatif',
                'message' => 'Votre trajectoire actuelle pourrait conduire à un solde négatif dans les trois prochains mois.',
            ];
        }
        if ($expenseRatio !== null && $expenseRatio > 90) {
            $recommendations[] = [
                'priority' => 'high',
                'title' => 'Marge disponible très faible',
                'message' => 'Vos dépenses représentent plus de 90 % de vos revenus ce mois-ci.',
            ];
        } elseif ($savingsRate !== null && $savingsRate < 10) {
            $recommendations[] = [
                'priority' => 'medium',
                'title' => 'Renforcer votre épargne',
                'message' => 'Votre taux d’épargne est inférieur à 10 %. Essayez de fixer une cible mensuelle réaliste.',
            ];
        }
        if ($topCategory !== null && $topCategoryShare >= 40) {
            $recommendations[] = [
                'priority' => 'medium',
                'title' => 'Concentration sur '.$topCategory,
                'message' => sprintf('%s représente %.1f %% de vos dépenses ce mois-ci.', $topCategory, $topCategoryShare),
            ];
        }
        if ($expenseVolatility >= 30) {
            $recommendations[] = [
                'priority' => 'medium',
                'title' => 'Dépenses irrégulières',
                'message' => 'Vos dépenses mensuelles varient fortement. Un budget tampon pourrait sécuriser vos mois difficiles.',
            ];
        }
        if ($anomalies !== []) {
            $recommendations[] = [
                'priority' => 'high',
                'title' => 'Vérifier les dépenses inhabituelles',
                'message' => count($anomalies).' dépense(s) dépasse(nt) significativement vos habitudes récentes.',
            ];
        }
        if ($recommendations === []) {
            $recommendations[] = [
                'priority' => 'low',
                'title' => 'Trajectoire stable',
                'message' => 'Vos dépenses restent cohérentes avec vos revenus. Continuez à suivre vos objectifs.',
            ];
        }

        return $this->json([
            'month' => $month,
            'currency' => 'EUR',
            'indicators' => [
                'savingsRate' => $savingsRate,
                'expenseRatio' => $expenseRatio,
                'monthlyNetAverageMinor' => $monthlyNetAverage,
                'expenseVolatility' => $expenseVolatility,
                'fixedCostRatio' => $fixedCostRatio,
            ],
            'habits' => [
                'topCategory' => $topCategory,
                'topCategoryShare' => $topCategoryShare,
                'recurringExpenseCount' => $recurringExpenseCount,
                'recurringExpenseMinor' => $recurringExpenseMinor,
            ],
            'anomalies' => array_slice($anomalies, 0, 5),
            'recommendations' => array_slice($recommendations, 0, 5),
            'forecast' => [
                'currentBalanceMinor' => $currentBalance,
                'monthlyNetAverageMinor' => $monthlyNetAverage,
                'confidence' => $confidence,
                'months' => $forecast,
            ],
        ]);
    }

    #[Route('/analytics/cash-flow', name: 'api_analytics_cash_flow', methods: ['GET'])]
    public function cashFlowEndpoint(Request $request): JsonResponse
    {
        $userId = $this->userId();
        $accountId = $request->query->get('accountId');
        if ($accountId === '') {
            $accountId = null;
        }
        if ($accountId !== null && (!is_string($accountId) || !Uuid::isValid($accountId)
            || !$this->connection->fetchOne(
                'SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL',
                ['id' => $accountId, 'user' => $userId],
            ))) {
            return $this->json(['error' => 'Le compte sélectionné est invalide.'], 422);
        }
        $month = $request->query->get('month', (new \DateTimeImmutable())->format('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $this->json(['error' => 'Le mois demandé est invalide.'], 400);
        }

        return $this->json(['currency' => 'EUR', 'interval' => 'month', 'data' => $this->cashFlow($userId, $month, $accountId)]);
    }

    #[Route('/assistant/chat', name: 'api_assistant_chat', methods: ['POST'])]
    public function assistantChat(Request $request, AnthropicAssistantService $assistant): JsonResponse
    {
        $data = $request->toArray();
        $message = trim((string) ($data['message'] ?? ''));
        if ($message === '' || mb_strlen($message) > 4000) {
            return $this->json(['error' => 'Votre question doit contenir entre 1 et 4000 caractères.'], 422);
        }

        $history = $data['history'] ?? [];
        if (!is_array($history) || count($history) > 12) {
            return $this->json(['error' => 'L’historique de conversation est invalide.'], 422);
        }
        $validatedHistory = [];
        foreach ($history as $item) {
            if (!is_array($item)
                || !in_array($item['role'] ?? null, ['user', 'assistant'], true)
                || !is_string($item['content'] ?? null)
                || trim((string) $item['content']) === ''
                || mb_strlen((string) $item['content']) > 4000) {
                return $this->json(['error' => 'L’historique de conversation est invalide.'], 422);
            }
            $validatedHistory[] = [
                'role' => $item['role'],
                'content' => trim((string) $item['content']),
            ];
        }

        $accountId = $data['accountId'] ?? null;
        if ($accountId === '' || $accountId === null) {
            $accountId = null;
        } elseif (!is_string($accountId) || !Uuid::isValid($accountId)
            || !$this->connection->fetchOne(
                'SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL',
                ['id' => $accountId, 'user' => $this->userId()],
            )) {
            return $this->json(['error' => 'Le compte sélectionné est invalide.'], 422);
        }

        /** @var User $user */
        $user = $this->getUser();
        try {
            $answer = $assistant->chat($user, $message, $validatedHistory, $accountId);
        } catch (AnthropicApiException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }

        return $this->json(['answer' => $answer]);
    }

    #[Route('/budgets', name: 'api_budgets_list', methods: ['GET'])]
    public function budgets(): JsonResponse
    {
        return $this->json($this->connection->fetchAllAssociative(
            'SELECT b.id, b.name, b.amount_minor AS "amountMinor", b.start_date AS "startDate", b.end_date AS "endDate",
                   b.category_id AS "categoryId", b.account_id AS "accountId", a.name AS "accountName",
                   COALESCE(SUM(t.amount_minor), 0) AS "spentMinor", c.name AS "categoryName"
             FROM budgets b
             LEFT JOIN categories c ON c.id = b.category_id
             LEFT JOIN accounts a ON a.id = b.account_id AND a.user_id = b.user_id
             LEFT JOIN financial_transactions t ON t.user_id = b.user_id
                AND (b.account_id IS NULL OR t.account_id = b.account_id)
                AND (b.category_id IS NULL OR t.category_id = b.category_id)
                AND t.type = \'EXPENSE\' AND t.deleted_at IS NULL AND t.transaction_date >= b.start_date AND t.transaction_date <= b.end_date
             WHERE b.user_id = :user AND b.start_date <= CURRENT_DATE AND b.end_date >= CURRENT_DATE
             GROUP BY b.id, c.name, a.name ORDER BY b.created_at DESC',
            ['user' => $this->userId()],
        ));
    }

    #[Route('/budgets', name: 'api_budgets_create', methods: ['POST'])]
    public function createBudget(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $amount = filter_var($data['amountMinor'] ?? null, FILTER_VALIDATE_INT);
        $start = (string) ($data['startDate'] ?? '');
        $end = (string) ($data['endDate'] ?? '');
        $accountId = (string) ($data['accountId'] ?? '');
        $categoryId = !empty($data['categoryId']) ? (string) $data['categoryId'] : null;
        if ($name === '' || $amount === false || $amount < 1
            || !$this->isValidDate($start) || !$this->isValidDate($end) || $end < $start
            || !Uuid::isValid($accountId) || !$this->connection->fetchOne(
                'SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL',
                ['id' => $accountId, 'user' => $this->userId()],
            )
            || ($categoryId !== null && (!Uuid::isValid($categoryId) || !$this->connection->fetchOne(
                'SELECT 1 FROM categories WHERE id = :id AND is_active = TRUE AND type IN (\'EXPENSE\', \'BOTH\') AND (user_id = :user OR user_id IS NULL)',
                ['id' => $categoryId, 'user' => $this->userId()],
            )))) {
            return $this->json(['error' => 'Les informations du budget sont invalides.'], 422);
        }
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('budgets', [
            'id' => $id, 'user_id' => $this->userId(), 'name' => mb_substr($name, 0, 100),
            'amount_minor' => $amount, 'currency' => 'EUR', 'start_date' => $start, 'end_date' => $end,
            'category_id' => $categoryId, 'account_id' => $accountId,
        ]);

        return $this->json(['id' => $id], 201);
    }

    #[Route('/budgets/{id}', name: 'api_budgets_update', methods: ['PATCH'])]
    public function updateBudget(string $id, Request $request): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Budget introuvable.'], 404);
        }
        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $amount = filter_var($data['amountMinor'] ?? null, FILTER_VALIDATE_INT);
        $start = (string) ($data['startDate'] ?? '');
        $end = (string) ($data['endDate'] ?? '');
        $accountId = (string) ($data['accountId'] ?? '');
        $categoryId = !empty($data['categoryId']) ? (string) $data['categoryId'] : null;
        if ($name === '' || $amount === false || $amount < 1 || !$this->isValidDate($start) || !$this->isValidDate($end) || $end < $start
            || !Uuid::isValid($accountId) || !$this->connection->fetchOne(
                'SELECT 1 FROM accounts WHERE id = :id AND user_id = :user AND archived_at IS NULL',
                ['id' => $accountId, 'user' => $this->userId()],
            )
            || ($categoryId !== null && (!Uuid::isValid($categoryId) || !$this->connection->fetchOne(
                'SELECT 1 FROM categories WHERE id = :id AND is_active = TRUE AND type IN (\'EXPENSE\', \'BOTH\') AND (user_id = :user OR user_id IS NULL)',
                ['id' => $categoryId, 'user' => $this->userId()],
            )))) {
            return $this->json(['error' => 'Les informations du budget sont invalides.'], 422);
        }

        $updated = $this->connection->update('budgets', [
            'name' => mb_substr($name, 0, 100), 'amount_minor' => $amount,
            'start_date' => $start, 'end_date' => $end, 'category_id' => $categoryId, 'account_id' => $accountId,
        ], ['id' => $id, 'user_id' => $this->userId()]);

        return $updated ? $this->json(['message' => 'Budget mis à jour.']) : $this->json(['error' => 'Budget introuvable.'], 404);
    }

    #[Route('/budgets/{id}', name: 'api_budgets_delete', methods: ['DELETE'])]
    public function deleteBudget(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Budget introuvable.'], 404);
        }
        $deleted = $this->connection->delete('budgets', ['id' => $id, 'user_id' => $this->userId()]);

        return $deleted ? $this->json(['message' => 'Budget supprimé.']) : $this->json(['error' => 'Budget introuvable.'], 404);
    }

    #[Route('/savings-goals', name: 'api_goals_list', methods: ['GET'])]
    public function savingsGoals(): JsonResponse
    {
        return $this->json($this->connection->fetchAllAssociative(
            'SELECT id, name, description, target_amount_minor AS "targetAmountMinor", saved_amount_minor AS "savedAmountMinor", target_date AS "targetDate", color, status
             FROM savings_goals WHERE user_id = :user ORDER BY created_at DESC',
            ['user' => $this->userId()],
        ));
    }

    #[Route('/savings-goals', name: 'api_goals_create', methods: ['POST'])]
    public function createSavingsGoal(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $target = filter_var($data['targetAmountMinor'] ?? null, FILTER_VALIDATE_INT);
        $targetDate = !empty($data['targetDate']) ? (string) $data['targetDate'] : null;
        if ($name === '' || $target === false || $target < 1 || ($targetDate !== null && !$this->isValidDate($targetDate))) {
            return $this->json(['error' => 'Le nom et le montant cible sont obligatoires.'], 422);
        }
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('savings_goals', [
            'id' => $id, 'user_id' => $this->userId(), 'name' => mb_substr($name, 0, 100),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'target_amount_minor' => $target, 'saved_amount_minor' => 0, 'currency' => 'EUR',
            'target_date' => $targetDate,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($data['color'] ?? '')) ? $data['color'] : '#6B67E8',
            'status' => 'ACTIVE',
        ]);

        return $this->json(['id' => $id], 201);
    }

    #[Route('/savings-goals/{id}', name: 'api_goal_update', methods: ['PATCH'])]
    public function updateSavingsGoal(string $id, Request $request): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Objectif introuvable.'], 404);
        }
        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $target = filter_var($data['targetAmountMinor'] ?? null, FILTER_VALIDATE_INT);
        $targetDate = !empty($data['targetDate']) ? (string) $data['targetDate'] : null;
        if ($name === '' || $target === false || $target < 1 || ($targetDate !== null && !$this->isValidDate($targetDate))) {
            return $this->json(['error' => 'Le nom, le montant cible ou la date de l’objectif est invalide.'], 422);
        }
        $updated = $this->connection->update('savings_goals', [
            'name' => mb_substr($name, 0, 100),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'target_amount_minor' => $target,
            'target_date' => $targetDate,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($data['color'] ?? '')) ? $data['color'] : '#6B67E8',
        ], ['id' => $id, 'user_id' => $this->userId()]);

        return $updated ? $this->json(['message' => 'Objectif mis à jour.']) : $this->json(['error' => 'Objectif introuvable.'], 404);
    }

    #[Route('/savings-goals/{id}', name: 'api_goal_delete', methods: ['DELETE'])]
    public function deleteSavingsGoal(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Objectif introuvable.'], 404);
        }
        $deleted = $this->connection->delete('savings_goals', ['id' => $id, 'user_id' => $this->userId()]);

        return $deleted ? $this->json(['message' => 'Objectif et historique supprimés.']) : $this->json(['error' => 'Objectif introuvable.'], 404);
    }

    #[Route('/savings-goals/{id}/contributions', name: 'api_goal_contribute', methods: ['POST'])]
    public function contributeToGoal(string $id, Request $request): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Objectif introuvable.'], 404);
        }
        $data = $request->toArray();
        $amount = filter_var($data['amountMinor'] ?? null, FILTER_VALIDATE_INT);
        $type = strtoupper((string) ($data['type'] ?? 'CONTRIBUTION'));
        $date = (string) ($data['contributionDate'] ?? (new \DateTimeImmutable())->format('Y-m-d'));
        $accountId = (string) ($data['accountId'] ?? '');
        if ($amount === false || $amount < 1 || !in_array($type, ['CONTRIBUTION', 'WITHDRAWAL'], true)
            || !$this->isValidDate($date) || !Uuid::isValid($accountId)) {
            return $this->json(['error' => 'Vérifiez le montant, le type et la date du versement.'], 422);
        }

        $userId = $this->userId();
        $this->connection->beginTransaction();
        try {
            $delta = $type === 'WITHDRAWAL' ? -$amount : $amount;
            $goal = $this->connection->fetchAssociative(
                'SELECT id
                 FROM savings_goals WHERE id = :id AND user_id = :user FOR UPDATE',
                ['id' => $id, 'user' => $userId],
            );
            if (!$goal) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Objectif introuvable.'], 404);
            }
            $account = $this->connection->fetchAssociative(
                'SELECT id FROM accounts
                 WHERE id = :account AND user_id = :user AND archived_at IS NULL
                 FOR UPDATE',
                ['account' => $accountId, 'user' => $userId],
            );
            if (!$account) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Le compte choisi est introuvable ou archivé.'], 422);
            }
            if ($type === 'CONTRIBUTION' && $this->accountBalance($accountId, $userId) < $amount) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Le solde disponible de ce compte est insuffisant pour ce versement.'], 422);
            }
            $updated = $this->connection->fetchAssociative(
                'UPDATE savings_goals SET saved_amount_minor = saved_amount_minor + :delta
                 WHERE id = :id AND user_id = :user AND saved_amount_minor + :delta >= 0
                 RETURNING saved_amount_minor',
                ['delta' => $delta, 'id' => $id, 'user' => $userId],
            );
            if (!$updated) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Le retrait dépasse le montant déjà épargné sur cet objectif.'], 422);
            }
            $contributionId = Uuid::v7()->toRfc4122();
            $this->connection->insert('savings_goal_contributions', [
                'id' => $contributionId, 'savings_goal_id' => $id, 'amount_minor' => $delta,
                'account_id' => $accountId,
                'contribution_date' => $date,
                'note' => mb_substr(trim((string) ($data['note'] ?? '')), 0, 180) ?: null,
            ]);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $this->json(['id' => $contributionId], 201);
    }

    #[Route('/savings-goals/{id}/history', name: 'api_goal_history', methods: ['GET'])]
    public function savingsGoalHistory(string $id): JsonResponse
    {
        if (!Uuid::isValid($id) || !$this->connection->fetchOne(
            'SELECT 1 FROM savings_goals WHERE id = :id AND user_id = :user',
            ['id' => $id, 'user' => $this->userId()],
        )) {
            return $this->json(['error' => 'Objectif introuvable.'], 404);
        }

        return $this->json($this->connection->fetchAllAssociative(
            'SELECT c.id, c.amount_minor AS "amountMinor", c.contribution_date AS "contributionDate",
                    c.note, c.account_id AS "accountId", a.name AS "accountName"
             FROM savings_goal_contributions c
             LEFT JOIN accounts a ON a.id = c.account_id
             WHERE c.savings_goal_id = :id ORDER BY c.contribution_date DESC',
            ['id' => $id],
        ));
    }

    #[Route('/savings-goals/{id}/contributions/{contributionId}', name: 'api_goal_contribution_update', methods: ['PATCH'])]
    public function updateSavingsGoalContribution(string $id, string $contributionId, Request $request): JsonResponse
    {
        if (!Uuid::isValid($id) || !Uuid::isValid($contributionId)) {
            return $this->json(['error' => 'Mouvement introuvable.'], 404);
        }

        $data = $request->toArray();
        $amount = filter_var($data['amountMinor'] ?? null, FILTER_VALIDATE_INT);
        $type = strtoupper((string) ($data['type'] ?? ''));
        $date = (string) ($data['contributionDate'] ?? '');
        $accountId = (string) ($data['accountId'] ?? '');
        if ($amount === false || $amount < 1 || !in_array($type, ['CONTRIBUTION', 'WITHDRAWAL'], true)
            || !$this->isValidDate($date) || !Uuid::isValid($accountId)) {
            return $this->json(['error' => 'Vérifiez le montant, le type, le compte et la date du mouvement.'], 422);
        }

        $userId = $this->userId();
        $this->connection->beginTransaction();
        try {
            $goal = $this->connection->fetchAssociative(
                'SELECT id, saved_amount_minor
                 FROM savings_goals WHERE id = :id AND user_id = :user FOR UPDATE',
                ['id' => $id, 'user' => $userId],
            );
            $current = $this->connection->fetchAssociative(
                'SELECT id, amount_minor, account_id FROM savings_goal_contributions
                 WHERE id = :contribution AND savings_goal_id = :goal FOR UPDATE',
                ['contribution' => $contributionId, 'goal' => $id],
            );
            if (!$goal || !$current) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Mouvement introuvable.'], 404);
            }

            if (!$this->connection->fetchOne(
                'SELECT id FROM accounts WHERE id = :account AND user_id = :user AND archived_at IS NULL FOR UPDATE',
                ['account' => $accountId, 'user' => $userId],
            )) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Le compte choisi est introuvable ou archivé.'], 422);
            }

            $oldDelta = (int) $current['amount_minor'];
            $newDelta = $type === 'WITHDRAWAL' ? -$amount : $amount;
            $savedAmount = (int) $goal['saved_amount_minor'] - $oldDelta + $newDelta;
            if ($savedAmount < 0) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Le retrait dépasse le montant déjà épargné sur cet objectif.'], 422);
            }

            if ($newDelta > 0) {
                $availableBalance = $this->accountBalance($accountId, $userId);
                if ((string) ($current['account_id'] ?? '') === $accountId) {
                    $availableBalance += $oldDelta;
                }
                if ($availableBalance < $amount) {
                    $this->connection->rollBack();

                    return $this->json(['error' => 'Le solde disponible de ce compte est insuffisant pour ce versement.'], 422);
                }
            }

            $this->connection->update('savings_goals', ['saved_amount_minor' => $savedAmount], ['id' => $id, 'user_id' => $userId]);
            $this->connection->update('savings_goal_contributions', [
                'amount_minor' => $newDelta,
                'account_id' => $accountId,
                'contribution_date' => $date,
                'note' => mb_substr(trim((string) ($data['note'] ?? '')), 0, 180) ?: null,
            ], ['id' => $contributionId, 'savings_goal_id' => $id]);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $this->json(['message' => 'Mouvement mis à jour.']);
    }

    #[Route('/savings-goals/{id}/contributions/{contributionId}', name: 'api_goal_contribution_delete', methods: ['DELETE'])]
    public function deleteSavingsGoalContribution(string $id, string $contributionId): JsonResponse
    {
        if (!Uuid::isValid($id) || !Uuid::isValid($contributionId)) {
            return $this->json(['error' => 'Mouvement introuvable.'], 404);
        }

        $userId = $this->userId();
        $this->connection->beginTransaction();
        try {
            $goal = $this->connection->fetchAssociative(
                'SELECT id, saved_amount_minor FROM savings_goals WHERE id = :id AND user_id = :user FOR UPDATE',
                ['id' => $id, 'user' => $userId],
            );
            $contribution = $this->connection->fetchAssociative(
                'SELECT id, amount_minor FROM savings_goal_contributions
                 WHERE id = :contribution AND savings_goal_id = :goal FOR UPDATE',
                ['contribution' => $contributionId, 'goal' => $id],
            );
            if (!$goal || !$contribution) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Mouvement introuvable.'], 404);
            }

            $savedAmount = (int) $goal['saved_amount_minor'] - (int) $contribution['amount_minor'];
            if ($savedAmount < 0) {
                $this->connection->rollBack();

                return $this->json(['error' => 'Le mouvement ne peut pas être supprimé car le solde de l’objectif serait négatif.'], 409);
            }
            $this->connection->update('savings_goals', ['saved_amount_minor' => $savedAmount], ['id' => $id, 'user_id' => $userId]);
            $this->connection->delete('savings_goal_contributions', ['id' => $contributionId, 'savings_goal_id' => $id]);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return $this->json(['message' => 'Mouvement supprimé.']);
    }

    private function accountBalance(string $accountId, string $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT a.initial_balance_minor
                    + COALESCE((
                        SELECT SUM(CASE
                            WHEN t.account_id = a.id AND t.type = \'INCOME\' THEN t.amount_minor
                            WHEN t.account_id = a.id THEN -t.amount_minor
                            ELSE t.amount_minor
                        END)
                        FROM financial_transactions t
                        WHERE t.user_id = a.user_id AND t.deleted_at IS NULL
                          AND (t.account_id = a.id OR (t.type = \'TRANSFER\' AND t.transfer_account_id = a.id))
                    ), 0)
                    - COALESCE((
                        SELECT SUM(c.amount_minor)
                        FROM savings_goal_contributions c
                        JOIN savings_goals g ON g.id = c.savings_goal_id
                        WHERE g.user_id = a.user_id AND c.account_id = a.id
                    ), 0)
             FROM accounts a
             WHERE a.id = :account AND a.user_id = :user AND a.archived_at IS NULL',
            ['account' => $accountId, 'user' => $userId],
        );
    }

    private function cashFlow(string $userId, string $month, ?string $accountId = null): array
    {
        $end = (new \DateTimeImmutable($month.'-01'))->modify('+1 month');
        $start = $end->modify('-6 months')->format('Y-m-d');
        $accountCondition = $accountId === null ? '' : ' AND account_id = :accountId';
        $parameters = ['user' => $userId, 'start' => $start, 'end' => $end->format('Y-m-d')];
        if ($accountId !== null) {
            $parameters['accountId'] = $accountId;
        }
        $data = $this->connection->fetchAllAssociative(
            'SELECT TO_CHAR(DATE_TRUNC(\'month\', transaction_date), \'YYYY-MM\') AS period,
                    COALESCE(SUM(CASE WHEN type = \'INCOME\' THEN amount_minor ELSE 0 END), 0) AS income,
                    COALESCE(SUM(CASE WHEN type = \'EXPENSE\' THEN amount_minor ELSE 0 END), 0) AS expenses
             FROM financial_transactions
             WHERE user_id = :user AND deleted_at IS NULL AND type IN (\'INCOME\', \'EXPENSE\')
               AND transaction_date >= :start AND transaction_date < :end'.$accountCondition.'
             GROUP BY DATE_TRUNC(\'month\', transaction_date) ORDER BY DATE_TRUNC(\'month\', transaction_date)',
            $parameters,
        );
        $byPeriod = [];
        foreach ($data as $row) {
            $byPeriod[$row['period']] = $row;
        }
        $result = [];
        $cursor = new \DateTimeImmutable($start);
        for ($index = 0; $index < 6; $index++) {
            $period = $cursor->format('Y-m');
            $row = $byPeriod[$period] ?? ['income' => 0, 'expenses' => 0];
            $income = (int) $row['income'];
            $expenses = (int) $row['expenses'];
            $result[] = ['period' => $period, 'income' => $income, 'expenses' => $expenses];
            $cursor = $cursor->modify('+1 month');
        }

        return $result;
    }

    private function balanceMinor(string $userId, ?string $accountId = null): int
    {
        $accountCondition = $accountId === null ? '' : ' AND a.id = :accountId';
        $parameters = ['user' => $userId];
        if ($accountId !== null) {
            $parameters['accountId'] = $accountId;
        }

        return (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(a.initial_balance_minor + COALESCE(t.balance_change, 0)), 0)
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
             WHERE a.user_id = :user AND a.archived_at IS NULL'.$accountCondition,
            $parameters,
        );
    }

    private function userId(): string
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user->getId();
    }

    private function isValidDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function createStarterCategories(string $userId): void
    {
        $categories = [
            ['Logement', 'EXPENSE', '#F3A452', 'house'],
            ['Alimentation', 'EXPENSE', '#57B894', 'shopping-basket'],
            ['Transport', 'EXPENSE', '#628CE8', 'car-front'],
            ['Loisirs', 'EXPENSE', '#A076D2', 'sparkles'],
            ['Santé', 'EXPENSE', '#E17C8A', 'heart-pulse'],
            ['Salaire', 'INCOME', '#49A88D', 'briefcase-business'],
            ['Autres revenus', 'INCOME', '#66A3D2', 'circle-dollar-sign'],
        ];
        foreach ($categories as [$name, $type, $color, $icon]) {
            $this->connection->insert('categories', [
                'id' => Uuid::v7()->toRfc4122(), 'user_id' => $userId, 'name' => $name, 'type' => $type,
                'color' => $color, 'icon' => $icon, 'is_system' => false, 'is_active' => true,
            ], ['is_system' => ParameterType::BOOLEAN, 'is_active' => ParameterType::BOOLEAN]);
        }
    }
}
