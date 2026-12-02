<?php

namespace App\Controller;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1/notifications', name: 'api_notifications_')]
final class NotificationController extends AbstractController
{
    public function __construct(private readonly Connection $connection)
    {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $userId = $this->userId();
        $items = $this->connection->fetchAllAssociative(
            'SELECT id, title, message, created_at, read_at
             FROM user_notifications
             WHERE user_id = :user
             ORDER BY created_at DESC
             LIMIT 25',
            ['user' => $userId],
        );

        return $this->json([
            'items' => array_map(static function (array $item): array {
                $createdAt = new \DateTimeImmutable($item['created_at']);
                $readAt = $item['read_at'] === null ? null : new \DateTimeImmutable($item['read_at']);

                return [
                    'id' => $item['id'],
                    'title' => $item['title'],
                    'message' => $item['message'],
                    'createdAt' => $createdAt->format(\DateTimeInterface::ATOM),
                    'readAt' => $readAt?->format(\DateTimeInterface::ATOM),
                ];
            }, $items),
            'unreadCount' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM user_notifications WHERE user_id = :user AND read_at IS NULL',
                ['user' => $userId],
            ),
        ]);
    }

    #[Route('/{id}/read', name: 'read', methods: ['POST'])]
    public function markAsRead(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Notification introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $updated = $this->connection->executeStatement(
            'UPDATE user_notifications
             SET read_at = COALESCE(read_at, CURRENT_TIMESTAMP)
             WHERE id = :id AND user_id = :user',
            ['id' => $id, 'user' => $this->userId()],
        );
        if ($updated === 0) {
            return $this->json(['error' => 'Notification introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['message' => 'Notification marquée comme lue.']);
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
