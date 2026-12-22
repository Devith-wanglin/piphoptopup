<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class OrderNotFoundException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ORDER_NOT_FOUND', 404, 'Order not found');
    }
}
