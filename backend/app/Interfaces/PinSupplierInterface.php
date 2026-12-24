<?php

declare(strict_types=1);

namespace App\Interfaces;

use App\Exceptions\DeliveryPendingException;
use App\Exceptions\SupplierException;
use App\Models\Order;
use App\Models\Package;

/**
 * A shop where we buy a gift card code for an order when our own stock has none.
 */
interface PinSupplierInterface
{
    /**
     * Checked before every payment, also while our own stock still has codes.
     *
     * @throws SupplierException when a setting such as the key is missing
     */
    public function assertConfigured(): void;

    /**
     * Checked before the customer pays for a code that we still have to buy.
     *
     * @throws SupplierException
     */
    public function assertCanBuy(Package $package): void;

    /**
     * Buy one code. Called again for the same order, this asks about the first purchase and never buys a second code.
     *
     * @return array{code: string, cost_usd: string|null}
     *
     * @throws DeliveryPendingException while the supplier is still working on it
     * @throws SupplierException
     */
    public function buyPin(Order $order): array;

    /**
     * @param  string  $supplierRef  the number that the supplier gave to the purchase
     * @return array{status: string, code: string|null, cost_usd: string|null}
     *
     * @throws SupplierException
     */
    public function getOrderStatus(string $supplierRef): array;

    /**
     * The money in our account at the supplier, in USD.
     *
     * @throws SupplierException
     */
    public function checkBalance(): string;
}
