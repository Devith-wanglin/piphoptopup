<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Package;

/**
 * Needs the seeded packages.
 */
trait CreatesOrders
{
    private int $createdOrders = 0;

    /**
     * @param  array<string, mixed>  $attributes  may contain created_at
     */
    private function createOrder(array $attributes = [], ?Package $package = null): Order
    {
        $package ??= Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail();

        return Order::forceCreate([
            'order_number' => sprintf('TKH-20250101-%04d', ++$this->createdOrders),
            'game_id' => $package->game_id,
            'package_id' => $package->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            'player_name' => 'ProGamerKH',
            'amount_usd' => $package->sell_price,
            'amount_khr' => 4000,
            'cost_price_snapshot' => $package->cost_price,
            'payment_method' => 'bakong',
            'status' => OrderStatus::PendingPayment,
            ...$attributes,
        ]);
    }
}
