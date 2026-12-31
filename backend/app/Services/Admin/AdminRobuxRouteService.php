<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\RobuxRoute;
use App\Exceptions\GameNotFoundException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Exceptions\SupplierException;
use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Inventory\StockMonitorService;
use App\Services\Inventory\SupplierMappingService;
use App\Services\Inventory\SupplierStockReader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The three routes of Robux in the admin panel: start and stop the sale of one, and set the prices of all of its packages.
 */
class AdminRobuxRouteService
{
    /**
     * For a shop that has no package of Robux yet. Otherwise a new route gets the amounts of Instant Transfer.
     */
    private const array FIRST_AMOUNTS = [100, 200, 400, 800, 1000, 2000, 5000];

    public function __construct(
        private readonly StockMonitorService $monitor,
        private readonly SupplierStockReader $reader,
        private readonly SupplierMappingService $mappings,
        private readonly AdminPackageService $packages,
    ) {}

    /**
     * @return list<array<string, mixed>>
     *
     * @throws GameNotFoundException
     */
    public function list(): array
    {
        $packages = $this->roblox()->packages;

        return array_map(function (array $pool) use ($packages): array {
            $route = RobuxRoute::from($pool['route']);
            $own = $this->ofRoute($packages, $route);

            return [
                ...$pool,
                'min_robux' => $route->minRobux(),
                'packages' => ['total' => $own->count(), 'active' => $own->where('is_active', true)->count()],
            ];
        }, $this->monitor->pools());
    }

    /**
     * The packages stay as they are. But when all of them are off, there would be nothing to sell, so a start then switches all
     * of them on.
     *
     * @return list<array<string, mixed>>
     *
     * @throws GameNotFoundException
     */
    public function pause(RobuxRoute $route, bool $isPaused, int $adminId): array
    {
        if ($route === RobuxRoute::Instant) {
            $this->packages->pauseRobux($isPaused, $adminId);

            return $this->list();
        }

        DB::transaction(function () use ($route, $isPaused, $adminId): void {
            $pool = $this->pool($route);
            $before = $pool->only(['is_paused']);
            $pool->update(['is_paused' => $isPaused]);
            $own = $this->ofRoute($this->roblox()->packages, $route);

            if (! $isPaused && ! $own->contains('is_active', true)) {
                Package::whereKey($own->modelKeys())->update(['is_active' => true]);
            }
            AdminAuditLog::record('robux_route.paused', $pool, $before, $pool->only(['is_paused']), $adminId);
        }, SupplierMappingService::ATTEMPTS);

        return $this->list();
    }

    /**
     * Give every package of a route the price that Limblox asks now plus a markup, rounded up to cents. A route without packages
     * gets them. A package whose price Limblox does not know now keeps its old one.
     *
     * @param  string  $markupPercent  up to two decimals
     * @return array{created: int, updated: int, without_price: list<int>, routes: list<array<string, mixed>>}
     *
     * @throws GameNotFoundException
     * @throws SupplierCheckUnavailableException when Limblox does not answer
     */
    public function setPrices(RobuxRoute $route, string $markupPercent, int $adminId): array
    {
        $roblox = $this->roblox();
        $own = $this->ofRoute($roblox->packages, $route);
        $amounts = $this->amountsOf($own);

        if ($amounts === []) {
            $instant = $this->amountsOf($this->ofRoute($roblox->packages, RobuxRoute::Instant));
            $amounts = array_values(array_filter($instant ?: self::FIRST_AMOUNTS, fn (int $robux): bool => $robux >= $route->minRobux()));
        }

        try {
            // Before the transaction, so that no lock waits for the network.
            $costs = $this->reader->costs($route, $amounts);
        } catch (SupplierException $e) {
            report($e);

            throw new SupplierCheckUnavailableException($e);
        }

        $result = DB::transaction(function () use ($route, $markupPercent, $adminId, $roblox, $costs, $amounts): array {
            $pool = $this->pool($route);
            $counts = ['created' => 0, 'updated' => 0];

            foreach ($costs as $robux => $cents) {
                // In whole cents, because a float would sometimes round a price up by one cent too much.
                $price = intdiv($cents * (10_000 + (int) round((float) $markupPercent * 100)) + 9_999, 10_000);
                $columns = ['cost_price' => $this->dollars($cents), 'sell_price' => $this->dollars($price)];
                $existing = $roblox->packages()->where('primary_sku', $route->skuOf($robux))->lockForUpdate()->get();
                $existing->each->update($columns);
                $counts['updated'] += $existing->count();

                if ($existing->isEmpty()) {
                    $package = $roblox->packages()->create([
                        // The name also stands in the messages of Telegram, where nothing else tells the routes apart.
                        'name' => $route === RobuxRoute::Instant ? "{$robux} Robux" : "{$robux} Robux ({$route->label()})",
                        'primary_sku' => $route->skuOf($robux),
                        'delivery_type' => Package::TOP_UP,
                        'is_active' => true,
                        ...$columns,
                    ]);
                    $this->mappings->syncPackage($package);
                    $this->mappings->verifyRoute($package, $adminId);
                    $counts['created']++;
                }
            }

            $counts['without_price'] = array_values(array_diff($amounts, array_keys($costs)));
            AdminAuditLog::record('robux_route.prices_set', $pool, [], ['markup_percent' => $markupPercent, ...$counts], $adminId);

            return $counts;
        }, SupplierMappingService::ATTEMPTS);

        return [...$result, 'routes' => $this->list()];
    }

    /**
     * @throws GameNotFoundException
     */
    private function roblox(): Game
    {
        return Game::with('packages')->where('slug', Game::ROBLOX)->first() ?? throw new GameNotFoundException;
    }

    private function pool(RobuxRoute $route): SupplierProduct
    {
        return SupplierProduct::where('is_shared_pool', true)->where('product_code', $route)->lockForUpdate()->sole();
    }

    /**
     * @param  Collection<int, Package>  $packages
     * @return Collection<int, Package>
     */
    private function ofRoute(Collection $packages, RobuxRoute $route): Collection
    {
        return $packages->filter(fn (Package $package): bool => RobuxRoute::ofSku($package->primary_sku) === $route);
    }

    /**
     * @param  Collection<int, Package>  $packages
     * @return list<int> from the smallest one
     */
    private function amountsOf(Collection $packages): array
    {
        return $packages->map(fn (Package $package): ?int => RobuxRoute::robuxIn($package->primary_sku))
            ->filter()->unique()->sort()->values()->all();
    }

    private function dollars(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
