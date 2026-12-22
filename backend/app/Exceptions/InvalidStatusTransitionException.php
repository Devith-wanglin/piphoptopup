<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\OrderStatus;
use Illuminate\Contracts\Debug\ShouldntReport;

class InvalidStatusTransitionException extends ApiException implements ShouldntReport
{
    public function __construct(OrderStatus $from, OrderStatus $to)
    {
        parent::__construct(
            'VALIDATION_FAILED',
            422,
            "Cannot change an order from {$from->value} to {$to->value}. Only manual_review can become completed or failed.",
        );
    }
}
