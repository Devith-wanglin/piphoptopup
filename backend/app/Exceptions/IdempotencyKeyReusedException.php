<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class IdempotencyKeyReusedException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('IDEMPOTENCY_KEY_REUSED', 409, 'This Idempotency-Key was already used for another order.');
    }
}
