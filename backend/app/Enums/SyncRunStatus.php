<?php

declare(strict_types=1);

namespace App\Enums;

enum SyncRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    // We did not ask, or nobody knows the answer. It says nothing about the supplier.
    case Skipped = 'skipped';
}
