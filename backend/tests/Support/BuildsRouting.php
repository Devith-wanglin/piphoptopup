<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\MappingState;
use App\Enums\OrderStatus;
use App\Enums\StockStatus;
use App\Enums\SyncRunStatus;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Verified mappings, fresh stock and healthy supplier runs for routing tests. No request leaves the test.
 */
trait BuildsRouting
{
    /**
     * @param  array<string, mixed>  $product
     */
    private function verifySupplier(Package $package, string $code, array $product = [], ?int $poolUnits = null): PackageSupplierMapping
    {
        $supplier = Supplier::where('code', $code)->firstOrFail();
        $sku = $code === 'limblox' ? 'instant_transfer' : $package->primary_sku;

        $defaults = $code === 'limblox'
            ? [
                'product_code' => $sku,
                'is_shared_pool' => true,
                'stock_status' => StockStatus::InStock,
                'stock_reason' => null,
                'quantity' => 10_000,
                'max_per_order' => 5_000,
                'cost_usd' => '5.8000',
                'observed_at' => now(),
                'attempted_at' => now(),
            ]
            : [
                'product_code' => $sku,
                'is_shared_pool' => false,
                'stock_status' => StockStatus::Unknown,
                'stock_reason' => 'listed',
                'quantity' => null,
                'max_per_order' => null,
                'cost_usd' => '0.80',
                'observed_at' => now(),
                'attempted_at' => now(),
            ];

        $supplierProduct = SupplierProduct::updateOrCreate(
            ['supplier_id' => $supplier->id, 'product_code' => $defaults['product_code']],
            [...$defaults, ...$product, 'supplier_id' => $supplier->id],
        );

        SupplierSyncRun::create([
            'supplier_id' => $supplier->id,
            'scope' => 'test-'.Str::lower(Str::random(6)),
            'status' => SyncRunStatus::Succeeded,
            'started_at' => now()->subSeconds(2),
            'finished_at' => now(),
            'products_seen' => 1,
        ]);

        $mapping = PackageSupplierMapping::updateOrCreate(
            ['package_id' => $package->id, 'supplier_id' => $supplier->id],
            [
                'supplier_product_id' => $supplierProduct->id,
                'pool_units' => $code === 'limblox' ? ($poolUnits ?? 100) : null,
                'state' => MappingState::Verified,
                'verified_at' => now(),
            ],
        );

        return $mapping->fresh(['supplier', 'product']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function routableOrder(Package $package, array $attributes = []): Order
    {
        return $this->createOrder([
            'status' => OrderStatus::ManualReview,
            'failure_reason' => 'out_of_stock',
            'paid_at' => now(),
            'roblox_user_id' => 156,
            'player_id' => '156',
            'zone_id' => null,
            'amount_usd' => '1.20',
            ...$attributes,
        ], $package);
    }

    private function routingOwner(): User
    {
        $owner = User::where('email', 'admin@topupkh.com')->where('role', 'admin')->firstOrFail();
        $owner->forceFill([
            'is_owner' => true,
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $owner->fresh();
    }

    /**
     * @param  list<string>  $abilities
     */
    private function tokenFor(User $user, array $abilities = ['admin', 'owner:2fa']): string
    {
        return $user->createToken('test', $abilities)->plainTextToken;
    }
}
