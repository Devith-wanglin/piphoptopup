<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Whether the API of a supplier answers. A healthy supplier can still be sold out.
 */
enum SupplierHealth: string
{
    case Healthy = 'HEALTHY';
    case Degraded = 'DEGRADED';
    case Unavailable = 'UNAVAILABLE';
    case Unknown = 'UNKNOWN';
}
