<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How well we know that a supplier can do something, as in Docs/SMART_INVENTORY_SYSTEM_SPEC.md, Section 4.3.
 */
enum CapabilityStatus: string
{
    // The current documentation says so, or a real answer has shown it.
    case Verified = 'verified';
    case NotSupported = 'not_supported';
    case Unknown = 'unknown';
    case NotTested = 'not_tested';
}
