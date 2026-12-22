<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Throwable;

/**
 * Not reported itself: the service reports the original cause before throwing this.
 */
class PaymentUnavailableException extends ApiException implements ShouldntReport
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            'PAYMENT_UNAVAILABLE',
            503,
            'Unable to generate a payment QR right now. Please try again.',
            $previous,
        );
    }
}
