<?php

namespace App\Domain\Pricing\Exceptions;

class PricingCalendarException extends PricingException
{
    public function __construct(string $code, string $message, array $context = [])
    {
        parent::__construct($code, $message, $context, 409);
    }
}
