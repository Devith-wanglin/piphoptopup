<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class PinOutOfStockException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('PIN_OUT_OF_STOCK', 422, 'This gift card is out of stock. Please choose another value or try again later.');
    }
}
