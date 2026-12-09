<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OpenExchangeRatesService
{
    private const API_BASE = 'https://openexchangerates.org/api/';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly string $appId,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function currencies(): array
    {
        return $this->cache->get('open_exchange_rates.currencies.v1', function (ItemInterface $item): array {
            $item->expiresAfter(604800);
            $data = $this->requestJson('currencies.json');
            $currencies = [];

            foreach ($data as $code => $name) {
                if (is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1 && is_string($name) && trim($name) !== '') {
                    $currencies[$code] = $name;
                }
            }

            if ($currencies === []) {
                throw new OpenExchangeRatesException('Open Exchange Rates n’a fourni aucune devise valide.');
            }

            return $currencies;
        });
    }

    /**
     * @return array{base: string, date: string, timestamp: int, rates: array<string, float>}
     */
    public function latestRates(): array
    {
        if ($this->appId === '') {
            throw new OpenExchangeRatesException('Configurez OPEN_EXCHANGE_RATES_APP_ID pour activer les taux de change.');
        }

        $cacheKey = 'open_exchange_rates.latest.v1.'.hash('sha256', $this->appId);

        return $this->cache->get($cacheKey, function (ItemInterface $item): array {
            $item->expiresAfter(3600);
            $data = $this->requestJson('latest.json', ['app_id' => $this->appId]);
            $timestamp = filter_var($data['timestamp'] ?? null, FILTER_VALIDATE_INT);
            $rawRates = $data['rates'] ?? null;

            if (($data['base'] ?? null) !== 'USD' || $timestamp === false || !is_array($rawRates)) {
                throw new OpenExchangeRatesException('Open Exchange Rates a renvoyé des taux incomplets ou invalides.');
            }

            $rates = [];
            foreach ($rawRates as $code => $rate) {
                if (is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1
                    && (is_int($rate) || is_float($rate) || (is_string($rate) && is_numeric($rate)))
                    && is_finite((float) $rate) && (float) $rate > 0) {
                    $rates[$code] = (float) $rate;
                }
            }

            if (($rates['USD'] ?? null) !== 1.0 || !isset($rates['EUR'])) {
                throw new OpenExchangeRatesException('Open Exchange Rates n’a pas fourni les taux USD et EUR requis.');
            }

            return [
                'base' => 'USD',
                'date' => gmdate('Y-m-d', $timestamp),
                'timestamp' => $timestamp,
                'rates' => $rates,
            ];
        });
    }

    /**
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function requestJson(string $path, array $query = []): array
    {
        try {
            $response = $this->httpClient->request('GET', self::API_BASE.$path, [
                'query' => $query,
                'timeout' => 10,
            ]);
            $statusCode = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (TransportExceptionInterface|DecodingExceptionInterface) {
            throw new OpenExchangeRatesException('Open Exchange Rates est momentanément injoignable. Réessayez plus tard.');
        }

        if ($statusCode < 200 || $statusCode >= 300 || !is_array($data)) {
            $message = match ($statusCode) {
                401, 403 => 'La clé Open Exchange Rates est invalide ou son abonnement ne permet pas de récupérer les taux.',
                429 => 'La limite de requêtes Open Exchange Rates a été atteinte. Réessayez plus tard.',
                default => 'Open Exchange Rates n’a pas pu fournir les données demandées.',
            };
            throw new OpenExchangeRatesException($message);
        }

        return $data;
    }
}
