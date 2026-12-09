<?php

declare(strict_types=1);

namespace App\Service;

final class OpenExchangeRatesException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $statusCode = 503)
    {
        parent::__construct($message);
    }
}
