<?php

declare(strict_types=1);

namespace App\Interfaces;

use App\Exceptions\AccountNotEligibleException;
use App\Exceptions\SupplierException;
use App\Models\Package;

/**
 * For a supplier driver that checks one recipient before the customer pays, such as Limblox, which quotes the numeric
 * Roblox user ID. SupplierInterface::assertCanDeliver() gets no player, so this is a second, optional interface.
 */
interface RecipientCheckInterface
{
    /**
     * Checked before the customer pays, after assertCanDeliver().
     *
     * @throws AccountNotEligibleException when Roblox will not let this account receive the package
     * @throws SupplierException when the check cannot be made, or the package would cost more than we sell it for
     */
    public function assertRecipientEligible(Package $package, string $robloxUserId): void;
}
