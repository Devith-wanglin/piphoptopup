<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Exceptions\SupplierException;
use App\Interfaces\SupplierInterface;
use App\Models\Order;

/**
 * Deterministic stand-in until Smile.one credentials exist. It delivers nothing.
 */
class MockSmileOneDriver implements SupplierInterface
{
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
