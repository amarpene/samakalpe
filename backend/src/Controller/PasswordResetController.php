<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\EmailDeliveryException;
use App\Service\SmtpEmailService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1/auth')]
final class PasswordResetController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly SmtpEmailService $emailSender,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(APP_FRONTEND_URL)%')]
        private readonly string $frontendUrl,
    ) {
    }

    #[Route('/forgot-password', name: 'api_forgot_password', methods: ['POST'])]
    public function requestReset(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $email = filter_var(trim((string) ($data['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $response = ['message' => 'Si cette adresse possède un compte, un lien de réinitialisation va lui être envoyé.'];
        if (!$email) {
            return new JsonResponse($response);
        }

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => mb_strtolower($email)]);
        if (!$user instanceof User) {
            return new JsonResponse($response);
        }

        $recentRequest = $this->connection->fetchOne(
            'SELECT 1 FROM password_reset_tokens WHERE user_id = :user AND created_at > NOW() - INTERVAL \'1 minute\'',
            ['user' => $user->getId()],
        );
        if ($recentRequest) {
            return new JsonResponse($response);
        }

        $this->connection->delete('password_reset_tokens', ['user_id' => $user->getId()]);
        $token = bin2hex(random_bytes(32));
        $resetId = Uuid::v7()->toRfc4122();
        $this->connection->insert('password_reset_tokens', [
            'id' => $resetId,
            'user_id' => $user->getId(),
            'token_hash' => hash('sha256', $token),
            'expires_at' => (new \DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s'),
        ]);
        $resetUrl = rtrim($this->frontendUrl, '/').'/?resetToken='.rawurlencode($token);

        try {
            $this->emailSender->send(
                $user->getEmail(),
                'Réinitialisation de votre mot de passe samakalpè',
                "Bonjour {$user->getFirstName()},\n\nPour choisir un nouveau mot de passe, ouvrez ce lien (valable une heure) :\n{$resetUrl}\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez cet e-mail.",
            );
        } catch (EmailDeliveryException $exception) {
            $this->logger->error('Password reset email could not be sent.', ['exception' => $exception]);
            $this->connection->delete('password_reset_tokens', ['user_id' => $user->getId()]);

            return new JsonResponse(['error' => 'Le service d’envoi d’e-mails est indisponible. Réessayez plus tard.'], 503);
        }

        return new JsonResponse($response);
    }

    #[Route('/reset-password', name: 'api_reset_password', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $token = (string) ($data['token'] ?? '');
        $password = (string) ($data['password'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || mb_strlen($password) < 12 || mb_strlen($password) > 4096) {
            return new JsonResponse(['error' => 'Le lien ou le mot de passe est invalide. Le nouveau mot de passe doit contenir au moins 12 caractères.'], 422);
        }

        $this->connection->beginTransaction();
        try {
            $reset = $this->connection->fetchAssociative(
                'SELECT id, user_id FROM password_reset_tokens
                 WHERE token_hash = :hash AND consumed_at IS NULL AND expires_at > NOW()
                 FOR UPDATE',
                ['hash' => hash('sha256', $token)],
            );
            if (!$reset) {
                $this->connection->rollBack();

                return new JsonResponse(['error' => 'Ce lien de réinitialisation est invalide ou expiré.'], 422);
            }

            $user = $this->entityManager->find(User::class, $reset['user_id']);
            if (!$user instanceof User) {
                $this->connection->rollBack();

                return new JsonResponse(['error' => 'Ce lien de réinitialisation est invalide ou expiré.'], 422);
            }

            $this->connection->update('users', [
                'password' => $this->passwordHasher->hashPassword($user, $password),
            ], ['id' => $user->getId()]);
            $this->connection->update('password_reset_tokens', ['consumed_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')], ['id' => $reset['id']]);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        try {
            $this->emailSender->send(
                $user->getEmail(),
                'Votre mot de passe samakalpè a été modifié',
                "Bonjour {$user->getFirstName()},\n\nLe mot de passe de votre compte vient d’être modifié. Si vous n’êtes pas à l’origine de ce changement, contactez immédiatement le support.",
            );
        } catch (EmailDeliveryException $exception) {
            $this->logger->error('Password change confirmation email could not be sent.', ['exception' => $exception]);

            return new JsonResponse([
                'message' => 'Votre mot de passe a été modifié.',
                'warning' => 'La confirmation par e-mail n’a pas pu être envoyée.',
            ]);
        }

        return new JsonResponse(['message' => 'Votre mot de passe a été modifié. Vous pouvez vous connecter.']);
    }
}
