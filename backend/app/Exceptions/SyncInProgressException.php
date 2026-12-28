<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class SyncInProgressException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('SYNC_IN_PROGRESS', 409, 'The stock of this supplier is being checked already.');
    }
}
