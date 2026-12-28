<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class OrderNotRoutableException extends ApiException implements ShouldntReport
{
    public function __construct(string $reason = '')
    {
        parent::__construct(
            'ORDER_NOT_ROUTABLE',
            409,
            $reason === '' ? 'This order cannot be routed manually.' : "This order cannot be routed manually ({$reason}).",
        );
    }
}
