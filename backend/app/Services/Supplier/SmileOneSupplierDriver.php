<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Exceptions\PermanentSupplierException;
use App\Interfaces\SupplierInterface;
use App\Models\Order;
use App\Models\Package;

/**
 * Mobile Legends top-ups from Smile.one. UNVERIFIED, see SmileOneProtocol.
 *
 * `primary_sku` of the package is the product id of Smile.one for the region in SMILE_ONE_BASE_URL.
 *
 * No idempotency key is known, and no request that reliably tells whether an order exists. So `createorder` is sent only
 * once, and everything but a clear success goes to an admin, who has to look at the orders in the Smile.one account.
 */
class SmileOneSupplierDriver implements SupplierInterface
{
    private const string SUPPLIER = 'smileone';

    public function __construct(
        private readonly SupplierClient $client,
        private readonly SmileOneProtocol $protocol,
    ) {}

    public function assertCanDeliver(Package $package): void
    {
        $this->client->assertConfigured(self::SUPPLIER);

        if (! ctype_digit($package->primary_sku)) {
            throw new PermanentSupplierException("UNKNOWN: the SKU {$package->primary_sku} is not a product id of Smile.one.");
        }
    }

    public function fulfill(Order $order): array
    {
        // With a reference, Smile.one has already delivered this order, and only saving that has failed.
        if ($order->fulfillment_ref === null) {
            $this->assertCanDeliver($order->package);
            $form = $this->protocol->sign([
                'productid' => $order->package->primary_sku,
                'userid' => $order->player_id,
                'zoneid' => (string) $order->zone_id,
            ]);
            $this->client->order(
                self::SUPPLIER,
                '/smilecoin/api/createorder',
                $order,
                $form,
                fn (array $answer): mixed => $this->protocol->isSuccess($answer) ? $answer['order_id'] ?? null : null,
            );
        }

        return ['success' => true, 'supplier_ref' => $order->fulfillment_ref];
    }
}
