<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class ForbiddenException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('FORBIDDEN', 403, 'You are not allowed to do this');
    }
}
