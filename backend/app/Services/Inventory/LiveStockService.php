<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\StockStatus;
use App\Models\SupplierProduct;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixService;
use Illuminate\Support\Facades\Cache;

/**
 * The Robux that customers see on the shop page. It reads what StockSyncService has saved and never asks a supplier.
 * Everybody can read the answer, so it must never say who the supplier is.
 */
class LiveStockService
{
    public const string CACHE_KEY = 'live_stock:roblox';

    private const int CACHE_SECONDS = 30;

    /**
     * @return array{available_robux: int, max_order_robux: int|null, status: string, updated_at: string|null, is_live: bool}
     */
    public function robux(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, $this->read(...));
    }

    /**
     * @return array{available_robux: int, max_order_robux: int|null, status: string, updated_at: string|null, is_live: bool}
     */
    private function read(): array
    {
        $pool = SupplierProduct::where('is_shared_pool', true)
            ->whereRelation('supplier', 'code', LimbloxService::SUPPLIER)
            ->first();
        $robux = $pool->quantity ?? 0;

        return [
            'available_robux' => $robux,
            // One order can be smaller than the whole stock, because it comes from one seller.
            'max_order_robux' => $pool?->max_per_order,
            'status' => match (true) {
                $robux === 0 || $pool->stock_status === StockStatus::OutOfStock => 'out_of_stock',
                $robux <= config('inventory.limblox_low_stock') => 'low_stock',
                default => 'in_stock',
            },
            'updated_at' => $pool?->observed_at?->toIso8601ZuluString(),
            'is_live' => $pool !== null && $this->isLive($pool),
        ];
    }

    /**
     * Whether the shop may act on the number. Old or failed checks must never block a sale (decision D2), and the pool of
     * Limblox says nothing about Robux that Topix delivers.
     */
    private function isLive(SupplierProduct $pool): bool
    {
        // An empty ROBLOX_SUPPLIER_DRIVER means the same as SUPPLIER_DRIVER, see SmileOneService::supplierNameFor().
        $deliveredBy = config('services.roblox.supplier_driver') ?: config('services.supplier.driver');

        return $pool->quantity !== null
            && ! in_array($pool->stock_status, [StockStatus::ApiError, StockStatus::Unknown], true)
            && $pool->observed_at?->gte(now()->subMinutes(config('inventory.suppliers.limblox.fresh'))) === true
            && $deliveredBy !== TopixService::SUPPLIER;
    }
}
