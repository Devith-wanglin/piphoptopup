<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Exceptions\SupplierException;
use App\Interfaces\SupplierInterface;
use App\Models\Order;
use App\Models\Package;

/**
 * Deterministic stand-in until supplier credentials exist. It delivers nothing.
 */
class MockSmileOneDriver implements SupplierInterface
{
    /**
     * It accepts every package, also one with FAIL in its SKU, so that a failed delivery can be tried out.
     */
    public function assertCanDeliver(Package $package): void {}

    public function fulfill(Order $order): array
    {
        if (str_contains($order->package->primary_sku, 'FAIL')) {
            throw new SupplierException('The mock supplier rejects SKUs that contain FAIL.');
        }

        return [
            'success' => true,
            'supplier_ref' => "MOCK-SMLE-{$order->order_number}",
        ];
    }
}
