<?php

declare(strict_types=1);

namespace App\Service;

final class AnthropicApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $statusCode = 502)
    {
        parent::__construct($message);
    }
}
