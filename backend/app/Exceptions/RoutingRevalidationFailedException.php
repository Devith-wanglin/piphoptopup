<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Throwable;

/**
 * The chosen supplier could not be verified right before submission. Never includes a supplier key or raw answer.
 */
class RoutingRevalidationFailedException extends ApiException implements ShouldntReport
{
    public function __construct(string $reason = '', ?Throwable $previous = null)
    {
        parent::__construct(
            'ROUTING_REVALIDATION_FAILED',
            409,
            $reason === '' ? 'The chosen supplier could not be revalidated. No supplier order was sent.' : "The chosen supplier could not be revalidated ({$reason}). No supplier order was sent.",
            $previous,
        );
    }
}
