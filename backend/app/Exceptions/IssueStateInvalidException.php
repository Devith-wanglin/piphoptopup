<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The issue is resolved or suppressed, so it cannot be acknowledged or resolved again.
 */
class IssueStateInvalidException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ISSUE_STATE_INVALID', 409, 'This issue is not active any more.');
    }
}
