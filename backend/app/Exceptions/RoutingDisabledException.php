<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class RoutingDisabledException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ROUTING_DISABLED', 403, 'Manual supplier routing is disabled.');
    }
}
