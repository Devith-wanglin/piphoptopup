<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class AlertNotFoundException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ALERT_NOT_FOUND', 404, 'Alert not found');
    }
}
