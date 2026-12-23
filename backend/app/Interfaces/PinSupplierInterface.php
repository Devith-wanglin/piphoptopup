<?php

declare(strict_types=1);

namespace App\Interfaces;

use App\Exceptions\SupplierException;

/**
 * A shop where we can buy gift card codes to refill our stock.
 */
interface PinSupplierInterface
{
    /**
     * Buy one code. `$reference` is our own number for this purchase. Send it as the idempotency key, so that a retry
     * after a timeout does not buy twice.
     *
     * @return array{code: string, cost_usd: string, supplier_ref: string}
     *
     * @throws SupplierException
     */
    public function buy(int $valueUsd, string $reference): array;
}
