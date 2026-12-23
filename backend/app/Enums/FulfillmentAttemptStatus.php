<?php

declare(strict_types=1);

namespace App\Enums;

enum FulfillmentAttemptStatus: string
{
    case Success = 'success';
    case Failed = 'failed';
}
