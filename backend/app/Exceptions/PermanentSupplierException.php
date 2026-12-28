<?php

declare(strict_types=1);

namespace App\Exceptions;

use Throwable;

/**
 * A supplier failure that trying again cannot fix, such as wrong configuration.
 */
class PermanentSupplierException extends SupplierException
{
    public const string OUT_OF_STOCK = 'out_of_stock';

    /**
     * The stock could not be verified before the order was sent, so it waits for an admin.
     */
    public const string CHECK_UNAVAILABLE = 'supplier_check_unavailable';

    /**
     * @param  string|null  $reason  goes to orders.failure_reason, when it says more than "supplier_failed"
     */
    public function __construct(string $message, public readonly ?string $reason = null, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
