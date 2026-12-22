<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class InvalidCredentialsException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('UNAUTHENTICATED', 401, 'Invalid credentials');
    }
}
