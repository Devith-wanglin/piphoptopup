<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class IssueNotFoundException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('ISSUE_NOT_FOUND', 404, 'Issue not found');
    }
}
