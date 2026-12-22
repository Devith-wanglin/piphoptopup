<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class InvalidPlayerException extends ApiException implements ShouldntReport
{
    public function __construct(string $message)
    {
        parent::__construct('INVALID_PLAYER', 422, $message);
    }
}
