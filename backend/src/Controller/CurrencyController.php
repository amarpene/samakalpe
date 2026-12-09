<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\OpenExchangeRatesException;
use App\Service\OpenExchangeRatesService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1')]
final class CurrencyController extends AbstractController
{
    #[Route('/currencies', name: 'api_currencies', methods: ['GET'])]
    public function currencies(OpenExchangeRatesService $exchangeRates): JsonResponse
    {
        if (!$this->getUser() instanceof User) {
            return $this->json(['error' => 'Authentification requise.'], JsonResponse::HTTP_UNAUTHORIZED);
        }

        try {
            return $this->json($exchangeRates->currencies());
        } catch (OpenExchangeRatesException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }
    }

    #[Route('/exchange-rates', name: 'api_exchange_rates', methods: ['GET'])]
    public function latestRates(OpenExchangeRatesService $exchangeRates): JsonResponse
    {
        if (!$this->getUser() instanceof User) {
            return $this->json(['error' => 'Authentification requise.'], JsonResponse::HTTP_UNAUTHORIZED);
        }

        try {
            return $this->json($exchangeRates->latestRates());
        } catch (OpenExchangeRatesException $error) {
            return $this->json(['error' => $error->getMessage()], $error->statusCode);
        }
    }
}
