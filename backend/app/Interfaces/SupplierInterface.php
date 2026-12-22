<?php

declare(strict_types=1);

namespace App\Interfaces;

use App\Models\Order;

interface SupplierInterface
{
    /**
     * Deliver an order. FulfillOrderJob retries after an exception, so a real driver must send
     * order_number as its idempotency key. Otherwise a timeout could deliver the same order twice.
     *
     * @return array{success: bool, supplier_ref: string|null}
     */
    public function fulfill(Order $order): array;
}
