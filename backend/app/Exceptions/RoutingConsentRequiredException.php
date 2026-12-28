<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class RoutingConsentRequiredException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ROUTING_CONSENT_REQUIRED', 422, 'A customer consent note is required to route Robux to Topix.');
    }
}
