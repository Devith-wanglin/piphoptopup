<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Package;

/**
 * Needs the seeded packages.
 */
trait CreatesRobloxOrders
{
    use CreatesOrders;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createRobloxOrder(array $attributes = [], string $sku = 'RBX-PIN-10'): Order
    {
        return $this->createOrder([
            'player_id' => 'Builder_KH',
            'zone_id' => null,
            'player_name' => 'Builder_KH',
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
            'age_verified' => true,
            ...$attributes,
        ], Package::where('primary_sku', $sku)->firstOrFail());
    }
}
