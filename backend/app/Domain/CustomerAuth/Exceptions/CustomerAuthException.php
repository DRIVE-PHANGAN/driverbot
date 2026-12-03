<?php

namespace App\Domain\CustomerAuth\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** Never retain provider bodies, codes or tokens in exceptions/logs. */
class CustomerAuthException extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly string $errorCode = 'customer_auth_failed', public readonly int $httpStatus = 422)
    {
        parent::__construct('Customer authentication could not be completed.');
    }
}
