<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Throwable;

/**
 * Not reported itself: the service reports the original cause before throwing this.
 */
class DeliveryUnavailableException extends ApiException implements ShouldntReport
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            'DELIVERY_UNAVAILABLE',
            503,
            'Unable to deliver this package right now. Please try again later.',
            $previous,
        );
    }
}
