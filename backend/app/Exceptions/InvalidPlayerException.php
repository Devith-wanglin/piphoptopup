<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class InvalidPlayerException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('INVALID_PLAYER', 422, 'Player ID or Zone ID not found');
    }
}
