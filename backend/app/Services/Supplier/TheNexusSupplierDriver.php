<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Exceptions\DeliveryPendingException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Interfaces\SupplierInterface;
use App\Models\Order;
use App\Models\Package;
use Illuminate\Support\Arr;

/**
 * Mobile Legends top-ups from The Nexus. Written after their public OpenAPI description
 * (https://thenexus.store/api/reseller/v1) and not tried with a real account yet.
 *
 * `primary_sku` of the package is the id of their product, see TheNexusCatalog. The key needs the scopes products.read,
 * batches.read and batches.create. The last one is off in a new key.
 */
class TheNexusSupplierDriver implements SupplierInterface
{
    private const string SUPPLIER = 'nexus';

    private const string STATE_DELIVERED = 'delivered';

    /**
     * Final: the money is back in our account.
     */
    private const array FAILED_STATES = ['failed', 'refunded'];

    private const string ERROR_OUT_OF_STOCK = 'out_of_stock';

    /**
     * "Our team is checking this order", so it can still be delivered.
     */
    private const string ERROR_MANUAL_REVIEW = 'manual_review';

    /**
     * Only these player details go directly into `delivery`. All others go into `delivery.provider_fields`.
     */
    private const array DIRECT_FIELDS = ['game_id', 'server', 'region'];

    public function __construct(
        private readonly SupplierClient $client,
        private readonly TheNexusCatalog $catalog,
    ) {}

    public function assertCanDeliver(Package $package): void
    {
        $this->client->assertConfigured(self::SUPPLIER);
        $product = $this->catalog->product($package->primary_sku);
        // Fails when the product asks for something that we do not know about the player.
        $this->deliveryDetails($product, userId: '', zoneId: '');

        if (! $product['is_available']) {
            throw new PermanentSupplierException(
                "OUT_OF_STOCK: The Nexus has no {$package->primary_sku} left.",
                PermanentSupplierException::OUT_OF_STOCK,
            );
        }
        if ($product['min_quantity'] > 1) {
            throw new PermanentSupplierException("UNKNOWN: The Nexus does not sell {$package->primary_sku} one by one.");
        }
        if ($product['price_usd'] > (float) $package->sell_price) {
            throw new PermanentSupplierException(
                "UNKNOWN: The Nexus asks {$product['price_usd']} USD for {$package->primary_sku}, and we sell it for {$package->sell_price} USD.",
            );
        }
    }

    public function fulfill(Order $order): array
    {
        $batch = $order->fulfillment_ref === null
            ? $this->createBatch($order)
            : $this->client->poll(fn (): array => $this->client->get(
                self::SUPPLIER,
                '/batches/'.rawurlencode($order->fulfillment_ref),
            ));

        // The answer to a repeated order has no items. Then the next call reads them.
        $item = $batch['items'][0] ?? [];
        $state = $item['state'] ?? 'unknown';
        $error = $item['error_code'] ?? null;

        if ($state === self::STATE_DELIVERED) {
            return ['success' => true, 'supplier_ref' => $item['order_code'] ?? $order->fulfillment_ref];
        }
        if (in_array($state, self::FAILED_STATES, true) && $error !== self::ERROR_MANUAL_REVIEW) {
            $reference = $order->fulfillment_ref;
            $order->update(['fulfillment_supplier' => null, 'fulfillment_ref' => null]);

            throw $error === self::ERROR_OUT_OF_STOCK
                ? new PermanentSupplierException("OUT_OF_STOCK: The Nexus has cancelled {$reference}.", PermanentSupplierException::OUT_OF_STOCK)
                : new PermanentSupplierException("UNKNOWN: The Nexus could not deliver {$reference} ({$state}, {$error}).");
        }

        throw new DeliveryPendingException("TIMEOUT: The Nexus has not delivered {$order->fulfillment_ref} yet (state {$state}).");
    }

    /**
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    private function createBatch(Order $order): array
    {
        $product = $this->catalog->product($order->package->primary_sku);

        return $this->client->order(self::SUPPLIER, '/batches', $order, [
            // They refuse the order without taking money when it costs more than this.
            'expected_total_usd' => (float) $order->amount_usd,
            'items' => [[
                'client_ref' => $order->order_number,
                'product_id' => $product['id'],
                'quantity' => 1,
                'delivery' => $this->deliveryDetails($product, $order->player_id, (string) $order->zone_id),
            ]],
        ], fn (array $answer): mixed => $answer['batch_code'] ?? null);
    }

    /**
     * The player details in the form that the product asks for.
     *
     * No documentation says which field takes the zone of a Mobile Legends player. So it goes into the field with "zone"
     * in its key or its label. When there is not exactly one, or when the product needs something else, we order nothing.
     *
     * @param  array<string, mixed>  $product  from TheNexusCatalog
     * @return array<string, string|array<string, string>>
     *
     * @throws PermanentSupplierException
     */
    private function deliveryDetails(array $product, string $userId, string $zoneId): array
    {
        $server = $product['server'] === '' ? [] : ['server' => $product['server']];
        $player = [];
        $zone = [];
        $unknown = [];

        foreach ($product['fields'] as $field) {
            $key = $field['key'];

            if ($key === $product['player_field']) {
                $player[$key] = $userId;
            } elseif (isset($server[$key])) {
                continue;
            } elseif (str_contains(strtolower($key.' '.($field['label'] ?? '')), 'zone')) {
                $zone[$key] = $zoneId;
            } elseif ($field['required'] ?? true) {
                $unknown[] = $key;
            }
        }

        if (count($player) !== 1 || count($zone) !== 1 || $unknown !== []) {
            throw new PermanentSupplierException(sprintf(
                'UNKNOWN: The Nexus product %s needs player details that we cannot fill in (%s).',
                $product['id'],
                implode(', ', array_column($product['fields'], 'key')),
            ));
        }

        $details = [...$server, ...$player, ...$zone];
        $others = Arr::except($details, self::DIRECT_FIELDS);

        return [
            ...Arr::only($details, self::DIRECT_FIELDS),
            ...($others === [] ? [] : ['provider_fields' => $others]),
        ];
    }
}
