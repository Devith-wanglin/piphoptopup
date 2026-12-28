<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Throwable;

/**
 * The supplier confirmed that this package cannot be bought now. The message never names the supplier.
 */
class OutOfStockException extends ApiException implements ShouldntReport
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('OUT_OF_STOCK', 409, 'This package is currently out of stock. Please choose another package.', $previous);
    }
}
