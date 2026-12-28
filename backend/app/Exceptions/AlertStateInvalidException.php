<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The alert is resolved or suppressed, so it cannot be acknowledged or resolved again.
 */
class AlertStateInvalidException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ALERT_STATE_INVALID', 409, 'This alert is not open any more.');
    }
}
