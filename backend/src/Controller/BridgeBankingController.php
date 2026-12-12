<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\BridgeApiException;
use App\Service\BridgeBankingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/banking', name: 'api_banking_')]
final class BridgeBankingController extends AbstractController
{
    #[Route('/connect', name: 'connect', methods: ['POST'])]
    public function connect(Request $request, BridgeBankingService $bridge): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentification requise.'], JsonResponse::HTTP_UNAUTHORIZED);
        }

        try {
            return $this->json([
                'url' => $bridge->createManagementSession(
                    $user,
                    $request->headers->get('Origin'),
                ),
            ]);
        } catch (BridgeApiException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }
    }

    #[Route('/accounts', name: 'accounts', methods: ['GET'])]
    public function accounts(BridgeBankingService $bridge): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentification requise.'], JsonResponse::HTTP_UNAUTHORIZED);
        }

        try {
            return $this->json($bridge->availableAccounts($user));
        } catch (BridgeApiException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }
    }

    #[Route('/sync', name: 'sync', methods: ['POST'])]
    public function synchronize(Request $request, BridgeBankingService $bridge): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentification requise.'], JsonResponse::HTTP_UNAUTHORIZED);
        }

        try {
            $payload = $request->toArray();
        } catch (\Symfony\Component\HttpFoundation\Exception\JsonException) {
            return $this->json(['error' => 'La sélection du compte est invalide.'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $accountId = $payload['accountId'] ?? null;
        if (!is_string($accountId) || !ctype_digit($accountId) || (int) $accountId < 1) {
            return $this->json(['error' => 'Choisissez un compte Bridge à synchroniser.'], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            return $this->json($bridge->synchronizeAccount($user, $accountId));
        } catch (BridgeApiException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }
    }
}
