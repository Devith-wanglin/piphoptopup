<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Throwable;

/**
 * Nobody can tell right now whether the supplier can deliver this package. The message never names the supplier.
 */
class SupplierCheckUnavailableException extends ApiException implements ShouldntReport
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('SUPPLIER_CHECK_UNAVAILABLE', 503, 'We cannot verify availability right now. Please try again shortly.', $previous);
    }
}
