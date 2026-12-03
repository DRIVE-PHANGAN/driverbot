<?php

namespace App\Domain\Pricing\Exceptions;

use RuntimeException;

class PricingException extends RuntimeException
{
    /** @param array<string, mixed> $context */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message);
    }
}
