<?php

declare(strict_types=1);

namespace App\Enums;

enum AlertSeverity: string
{
    case Critical = 'CRITICAL';
    case High = 'HIGH';
    case Medium = 'MEDIUM';
    case Low = 'LOW';
}
