<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\BridgeApiException;
use App\Service\BridgeBankingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/banking', name: 'api_banking_')]
final class BridgeBankingController extends AbstractController
{
    #[Route('/connect', name: 'connect', methods: ['POST'])]
    public function connect(BridgeBankingService $bridge): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentification requise.'], JsonResponse::HTTP_UNAUTHORIZED);
        }

        try {
            return $this->json(['url' => $bridge->createManagementSession($user)]);
        } catch (BridgeApiException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }
    }

    #[Route('/sync', name: 'sync', methods: ['POST'])]
    public function synchronize(BridgeBankingService $bridge): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentification requise.'], JsonResponse::HTTP_UNAUTHORIZED);
        }

        try {
            return $this->json($bridge->synchronize($user));
        } catch (BridgeApiException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }
    }
}
