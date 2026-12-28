<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class RoutingDecisionExistsException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ROUTING_DECISION_EXISTS', 409, 'Another routing decision already exists for this order.');
    }
}
