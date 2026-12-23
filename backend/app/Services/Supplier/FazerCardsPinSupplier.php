<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Exceptions\PermanentSupplierException;
use App\Interfaces\PinSupplierInterface;

/**
 * Stub. Nothing uses it yet: admins add codes by hand in the admin panel.
 *
 * TODO: Call the FazerCards API when we have a key (FAZERCARDS_API_KEY) and their documentation.
 */
class FazerCardsPinSupplier implements PinSupplierInterface
{
    public function buy(int $valueUsd, string $reference): array
    {
        throw new PermanentSupplierException('The FazerCards supplier is not implemented.');
    }
}
