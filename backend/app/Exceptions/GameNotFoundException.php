<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class GameNotFoundException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('GAME_NOT_FOUND', 404, 'Game not found or inactive');
    }
}
