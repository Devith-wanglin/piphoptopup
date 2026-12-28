<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class RoutingOwnerOnlyException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ROUTING_OWNER_ONLY', 403, 'Only the owner can approve supplier routing.');
    }
}
