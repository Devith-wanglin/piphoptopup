<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Whether an admin has confirmed that a product of a supplier really is what a package promises.
 */
enum MappingState: string
{
    // Made from the SKU. Nobody has checked it, so an order must never be routed with it.
    case Unverified = 'unverified';
    case Verified = 'verified';
    case Disabled = 'disabled';
}
