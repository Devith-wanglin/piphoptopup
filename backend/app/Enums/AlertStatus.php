<?php

declare(strict_types=1);

namespace App\Enums;

enum AlertStatus: string
{
    case Open = 'OPEN';
    case Acknowledged = 'ACKNOWLEDGED';
    case Resolved = 'RESOLVED';
    // Only under a documented policy. Nothing sets it today.
    case Suppressed = 'SUPPRESSED';

    /**
     * The problem still exists. Only one such alert per open_key may exist.
     */
    public function isActive(): bool
    {
        return $this === self::Open || $this === self::Acknowledged;
    }
}
