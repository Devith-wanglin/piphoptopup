<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class NoPaymentMismatchException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('VALIDATION_FAILED', 422, 'This order has no open payment problem');
    }
}
