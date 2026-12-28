<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class RoutingTwoFactorRequiredException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ROUTING_2FA_REQUIRED', 403, 'The owner must sign in with a verified 2FA code before routing an order.');
    }
}
