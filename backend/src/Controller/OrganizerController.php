<?php

namespace App\Controller;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1')]
final class OrganizerController extends AbstractController
{
    public function __construct(private readonly Connection $connection)
    {
    }

    #[Route('/categories', name: 'api_categories', methods: ['GET'])]
    public function categories(): JsonResponse
    {
        return $this->json($this->connection->fetchAllAssociative(
            'SELECT id, name, type, color, icon, parent_id AS "parentId", is_system AS "isSystem",
                    bridge_category_id IS NOT NULL AS "isBridge"
             FROM categories WHERE is_active = TRUE AND (user_id = :user OR user_id IS NULL)
             ORDER BY is_system DESC, name',
            ['user' => $this->userId()],
        ));
    }

    #[Route('/categories', name: 'api_categories_create', methods: ['POST'])]
    public function createCategory(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $type = strtoupper((string) ($data['type'] ?? ''));
        $parentId = !empty($data['parentId']) ? (string) $data['parentId'] : null;
        if ($name === '' || !in_array($type, ['INCOME', 'EXPENSE', 'BOTH'], true)
            || ($parentId !== null && !$this->ownsCategory($parentId))) {
            return $this->json(['error' => 'Le nom, le type ou la catégorie parente est invalide.'], 422);
        }

        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('categories', [
            'id' => $id,
            'user_id' => $this->userId(),
            'parent_id' => $parentId,
            'name' => mb_substr($name, 0, 100),
            'type' => $type,
            'color' => $this->color($data['color'] ?? null, '#94A3B8'),
            'icon' => mb_substr(trim((string) ($data['icon'] ?? 'tag')) ?: 'tag', 0, 50),
            'is_system' => false,
            'is_active' => true,
        ], ['is_system' => ParameterType::BOOLEAN, 'is_active' => ParameterType::BOOLEAN]);

        return $this->json(['id' => $id], 201);
    }

    #[Route('/categories/{id}', name: 'api_categories_update', methods: ['PATCH'])]
    public function updateCategory(string $id, Request $request): JsonResponse
    {
        if (!Uuid::isValid($id) || !$this->ownsCategory($id, false)) {
            return $this->json(['error' => 'Catégorie introuvable.'], 404);
        }

        $data = $request->toArray();
        $changes = [];
        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                return $this->json(['error' => 'Le nom de la catégorie est obligatoire.'], 422);
            }
            $changes['name'] = mb_substr($name, 0, 100);
        }
        if (array_key_exists('type', $data)) {
            $type = strtoupper((string) $data['type']);
            if (!in_array($type, ['INCOME', 'EXPENSE', 'BOTH'], true)) {
                return $this->json(['error' => 'Type de catégorie invalide.'], 422);
            }
            $changes['type'] = $type;
        }
        if (array_key_exists('color', $data)) {
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string) $data['color'])) {
                return $this->json(['error' => 'Couleur invalide.'], 422);
            }
            $changes['color'] = $data['color'];
        }
        if (array_key_exists('icon', $data)) {
            $changes['icon'] = mb_substr(trim((string) $data['icon']) ?: 'tag', 0, 50);
        }
        if (array_key_exists('parentId', $data)) {
            $parentId = $data['parentId'] ? (string) $data['parentId'] : null;
            if ($parentId === $id || ($parentId !== null && !$this->ownsCategory($parentId))) {
                return $this->json(['error' => 'Catégorie parente invalide.'], 422);
            }
            $changes['parent_id'] = $parentId;
        }
        if ($changes !== []) {
            $this->connection->update('categories', $changes, ['id' => $id, 'user_id' => $this->userId()]);
        }

        return $this->json(['message' => 'Catégorie mise à jour.']);
    }

    #[Route('/categories/{id}', name: 'api_categories_archive', methods: ['DELETE'])]
    public function archiveCategory(string $id): JsonResponse
    {
        if (!Uuid::isValid($id) || !$this->ownsCategory($id, false)) {
            return $this->json(['error' => 'Catégorie introuvable.'], 404);
        }
        $this->connection->update('categories', ['is_active' => false], ['id' => $id, 'user_id' => $this->userId()], ['is_active' => ParameterType::BOOLEAN]);

        return $this->json(['message' => 'Catégorie archivée.']);
    }

    #[Route('/themes', name: 'api_themes_list', methods: ['GET'])]
    public function themes(): JsonResponse
    {
        return $this->json($this->connection->fetchAllAssociative(
            'SELECT th.id, th.name, th.description, th.color, th.icon, th.start_date AS "startDate", th.end_date AS "endDate",
                    COALESCE(SUM(CASE WHEN t.type = \'EXPENSE\' THEN t.amount_minor ELSE 0 END), 0) AS "expensesMinor",
                    COALESCE(SUM(CASE WHEN t.type = \'INCOME\' THEN t.amount_minor ELSE 0 END), 0) AS "incomeMinor"
             FROM themes th
             LEFT JOIN transaction_themes tt ON tt.theme_id = th.id
             LEFT JOIN financial_transactions t ON t.id = tt.transaction_id AND t.user_id = th.user_id AND t.deleted_at IS NULL
             WHERE th.user_id = :user AND th.is_active = TRUE
             GROUP BY th.id ORDER BY th.created_at DESC',
            ['user' => $this->userId()],
        ));
    }

    #[Route('/themes', name: 'api_themes_create', methods: ['POST'])]
    public function createTheme(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $name = trim((string) ($data['name'] ?? ''));
        $start = !empty($data['startDate']) ? (string) $data['startDate'] : null;
        $end = !empty($data['endDate']) ? (string) $data['endDate'] : null;
        if ($name === '' || ($start !== null && !$this->validDate($start))
            || ($end !== null && !$this->validDate($end)) || ($start !== null && $end !== null && $end < $start)) {
            return $this->json(['error' => 'Vérifiez le nom et les dates du thème.'], 422);
        }

        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('themes', [
            'id' => $id, 'user_id' => $this->userId(), 'name' => mb_substr($name, 0, 100),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'color' => $this->color($data['color'] ?? null, '#6B67E8'),
            'icon' => mb_substr(trim((string) ($data['icon'] ?? 'sparkles')) ?: 'sparkles', 0, 50),
            'start_date' => $start, 'end_date' => $end, 'is_active' => true,
        ], ['is_active' => ParameterType::BOOLEAN]);

        return $this->json(['id' => $id], 201);
    }

    #[Route('/themes/{id}', name: 'api_themes_update', methods: ['PATCH'])]
    public function updateTheme(string $id, Request $request): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Thème introuvable.'], 404);
        }
        $data = $request->toArray();
        $changes = [];
        foreach (['name' => 'name', 'description' => 'description', 'icon' => 'icon'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $value = trim((string) $data[$key]);
                if ($key === 'name' && $value === '') {
                    return $this->json(['error' => 'Le nom du thème est obligatoire.'], 422);
                }
                $changes[$column] = $key === 'description' && $value === '' ? null : mb_substr($value, 0, $key === 'description' ? 2000 : 100);
            }
        }
        if (array_key_exists('color', $data)) {
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string) $data['color'])) {
                return $this->json(['error' => 'Couleur invalide.'], 422);
            }
            $changes['color'] = $data['color'];
        }
        foreach (['startDate' => 'start_date', 'endDate' => 'end_date'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key] ? (string) $data[$key] : null;
                if ($value !== null && !$this->validDate($value)) {
                    return $this->json(['error' => 'Date de thème invalide.'], 422);
                }
                $changes[$column] = $value;
            }
        }
        if (array_key_exists('start_date', $changes) || array_key_exists('end_date', $changes)) {
            $currentDates = $this->connection->fetchAssociative(
                'SELECT start_date, end_date FROM themes WHERE id = :id AND user_id = :user',
                ['id' => $id, 'user' => $this->userId()],
            );
            $start = $changes['start_date'] ?? $currentDates['start_date'] ?? null;
            $end = $changes['end_date'] ?? $currentDates['end_date'] ?? null;
            if ($start !== null && $end !== null && $end < $start) {
                return $this->json(['error' => 'La date de fin doit être postérieure à la date de début.'], 422);
            }
        }
        if ($changes !== []) {
            $updated = $this->connection->update('themes', $changes, ['id' => $id, 'user_id' => $this->userId()]);
            if (!$updated) {
                return $this->json(['error' => 'Thème introuvable.'], 404);
            }
        }

        return $this->json(['message' => 'Thème mis à jour.']);
    }

    #[Route('/themes/{id}', name: 'api_themes_archive', methods: ['DELETE'])]
    public function archiveTheme(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Thème introuvable.'], 404);
        }
        $affected = $this->connection->update('themes', ['is_active' => false], ['id' => $id, 'user_id' => $this->userId()], ['is_active' => ParameterType::BOOLEAN]);

        return $affected ? $this->json(['message' => 'Thème archivé.']) : $this->json(['error' => 'Thème introuvable.'], 404);
    }

    #[Route('/themes/{id}/analytics', name: 'api_themes_analytics', methods: ['GET'])]
    public function themeAnalytics(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Thème introuvable.'], 404);
        }
        $analytics = $this->connection->fetchAssociative(
            'SELECT th.id, th.name,
                    COALESCE(SUM(CASE WHEN t.type = \'EXPENSE\' THEN t.amount_minor ELSE 0 END), 0) AS "expensesMinor",
                    COALESCE(SUM(CASE WHEN t.type = \'INCOME\' THEN t.amount_minor ELSE 0 END), 0) AS "incomeMinor",
                    COUNT(t.id) AS "transactionCount"
             FROM themes th
             LEFT JOIN transaction_themes tt ON tt.theme_id = th.id
             LEFT JOIN financial_transactions t ON t.id = tt.transaction_id AND t.user_id = th.user_id AND t.deleted_at IS NULL
             WHERE th.id = :id AND th.user_id = :user GROUP BY th.id',
            ['id' => $id, 'user' => $this->userId()],
        );

        return $analytics ? $this->json($analytics) : $this->json(['error' => 'Thème introuvable.'], 404);
    }

    private function ownsCategory(string $id, bool $includeSystem = true): bool
    {
        if (!Uuid::isValid($id)) {
            return false;
        }
        $ownerCondition = $includeSystem
            ? '(user_id = :user OR user_id IS NULL)'
            : 'user_id = :user AND is_system = FALSE';

        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM categories WHERE id = :id AND is_active = TRUE AND '.$ownerCondition,
            ['id' => $id, 'user' => $this->userId()],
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

    private function color(mixed $value, string $fallback): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? $value : $fallback;
    }

    private function validDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
