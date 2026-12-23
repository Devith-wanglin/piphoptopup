<?php

declare(strict_types=1);

namespace App\Exceptions;

use Throwable;

/**
 * A supplier failure that trying again cannot fix, such as wrong configuration.
 */
class PermanentSupplierException extends SupplierException
{
    /**
     * @param  string|null  $reason  goes to orders.failure_reason, when it says more than "supplier_failed"
     */
    public function __construct(string $message, public readonly ?string $reason = null, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
