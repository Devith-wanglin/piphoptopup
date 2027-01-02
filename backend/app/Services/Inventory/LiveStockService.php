<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\RobuxRoute;
use App\Enums\StockStatus;
use App\Models\Game;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Roblox\RobuxFallbackService;
use App\Services\Roblox\RobuxRouteService;
use App\Services\Suppliers\LimbloxService;
use Illuminate\Support\Facades\Cache;

/**
 * The Robux that customers see on the shop page. It reads what StockSyncService has saved and never asks a supplier.
 * Everybody can read the answer, so it must never say who the supplier is.
 */
class LiveStockService
{
    public const string CACHE_KEY = 'live_stock:roblox';

    private const int CACHE_SECONDS = 30;

    public function __construct(private readonly RobuxFallbackService $fallback) {}

    /**
     * The stock of Instant Transfer, as before there were other routes, and the stock of every route in `routes`.
     *
     * @return array<string, mixed>
     */
    public function robux(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, $this->read(...));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        $pools = SupplierProduct::where('is_shared_pool', true)
            ->whereRelation('supplier', 'code', LimbloxService::SUPPLIER)
            ->get()
            ->keyBy('product_code');
        $routes = [];

        foreach (RobuxRoute::cases() as $route) {
            $routes[$route->value] = $this->present($route, $pools->get($route->value));
        }

        // Amounts that customers can order although the pool is too small for them. The page must not call them sold out.
        $instant = $routes[RobuxRoute::Instant->value];
        $amounts = $this->replacedAmounts();
        $routes[RobuxRoute::Instant->value] = [
            ...$instant,
            'status' => $amounts !== [] && $instant['status'] === 'out_of_stock' ? 'low_stock' : $instant['status'],
            'also_available' => $amounts,
        ];

        return [...$routes[RobuxRoute::Instant->value], 'routes' => $routes];
    }

    /**
     * @return list<int>
     */
    private function replacedAmounts(): array
    {
        $packages = Package::where('is_active', true)->whereRelation('game', 'slug', Game::ROBLOX)->get()->keyBy('id');

        return collect($this->fallback->replaced($packages))
            ->map(fn (SupplierProduct $product, int $id): int => (int) RobuxRoute::robuxIn($packages[$id]->primary_sku))
            ->unique()->sort()->values()->all();
    }

    /**
     * @return array{available_robux: int|null, max_order_robux: int|null, status: string, updated_at: string|null, is_live: bool}
     */
    private function present(RobuxRoute $route, ?SupplierProduct $pool): array
    {
        $robux = $pool?->knownQuantity() ?? 0;

        return [
            // Nobody knows the whole stock of gamepasses.
            'available_robux' => $route === RobuxRoute::Gamepass ? null : $robux,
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
        return $pool->knownQuantity() !== null
            && ! in_array($pool->stock_status, [StockStatus::ApiError, StockStatus::Unknown], true)
            && $pool->observed_at?->gte(now()->subMinutes(config('inventory.suppliers.limblox.fresh'))) === true
            && ! RobuxRouteService::isWithTopix();
    }
}
