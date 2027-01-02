<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\MappingState;
use App\Enums\StockStatus;
use App\Exceptions\GameNotFoundException;
use App\Exceptions\MappingNotFoundException;
use App\Exceptions\PackageNotFoundException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Exceptions\SupplierException;
use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Inventory\SupplierMappingService;
use App\Services\Suppliers\GameCoreCatalog;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\TopixService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The products of Nexus on the page of the Roblox packages: load them, link one to a package, set the prices, and start or stop the
 * sale. Nothing of it is sold before its start.
 */
class AdminGameCoreService
{
    public function __construct(
        private readonly GameCoreCatalog $catalog,
        private readonly SupplierMappingService $mappings,
    ) {}

    /**
     * What we can sell now, and everything that is linked. A product that we cannot order has a `problem`.
     *
     * @return array{is_enabled: bool, products: list<array<string, mixed>>}
     */
    public function list(): array
    {
        $packages = Package::whereRelation('game', 'slug', Game::ROBLOX)->orderBy('id')->get();
        $fresh = (int) config('inventory.suppliers.gamecore.fresh');

        return [
            'is_enabled' => GameCoreService::isEnabled(),
            'products' => SupplierProduct::with('mappings')->whereRelation('supplier', 'code', GameCoreService::SUPPLIER)->get()
                ->filter(fn (SupplierProduct $product): bool => $product->mappings->isNotEmpty() || $product->stock_status === StockStatus::InStock)
                ->sortBy(fn (SupplierProduct $product): array => [
                    $product->details['kind'] === null ? 1 : 0, $product->details['kind'], (int) $product->details['amount'], $product->cost_usd,
                ])
                ->map(fn (SupplierProduct $product): array => [
                    'id' => $product->id,
                    'product_id' => $product->product_code,
                    'name' => $product->name,
                    ...array_intersect_key($product->details, array_flip(['kind', 'amount', 'regions', 'problem'])),
                    'cost_usd' => $product->cost_usd,
                    'status' => $product->stock_status->value,
                    'observed_at' => $product->observed_at?->toIso8601ZuluString(),
                    'is_stale' => ! $product->isFresh($fresh),
                    'is_started' => ! $product->is_paused && $product->mappings->contains('state', MappingState::Verified),
                    'packages' => $this->present($packages->whereIn('id', $product->mappings->pluck('package_id'))),
                    // For a top-up without one, there is nothing that it could step in for.
                    'has_package' => $this->ofAmount($packages, $product)->isNotEmpty(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array{is_enabled: bool, products: list<array<string, mixed>>}
     *
     * @throws SupplierCheckUnavailableException
     */
    public function sync(): array
    {
        if (! GameCoreService::isEnabled()) {
            throw new SupplierCheckUnavailableException;
        }

        try {
            $this->catalog->sync();
        } catch (SupplierException $e) {
            report($e);

            throw new SupplierCheckUnavailableException($e);
        }

        return $this->list();
    }

    /**
     * Link a product to the packages with the same amount. They leave their old product of Nexus. A gift card that we do not have gets a
     * package, with the usual markup.
     *
     * @return array{is_enabled: bool, products: list<array<string, mixed>>}
     *
     * @throws MappingNotFoundException when we cannot sell this product
     * @throws PackageNotFoundException when there is no Instant Transfer of this amount
     * @throws GameNotFoundException
     */
    public function link(int $id, int $adminId): array
    {
        DB::transaction(function () use ($id, $adminId): void {
            $product = $this->find($id);

            if ($product->details['kind'] === null) {
                throw new MappingNotFoundException;
            }

            $roblox = Game::with('packages')->where('slug', Game::ROBLOX)->first() ?? throw new GameNotFoundException;
            $packages = $this->ofAmount($roblox->packages, $product);

            if ($packages->isEmpty()) {
                $packages = collect([$product->details['kind'] === GameCoreCatalog::CARD
                    ? $this->createCard($roblox, $product)
                    : throw new PackageNotFoundException]);
            }
            foreach ($packages as $package) {
                $before = $package->only(['backup_sku']);
                $package->update(['backup_sku' => GameCoreCatalog::linkTo($product->product_code)]);
                AdminAuditLog::record('gamecore.linked', $package, $before, $package->only(['backup_sku']), $adminId);
                $this->mappings->syncPackage($package);

                // Customers must not see a new card before its start. Every card in Robux could also come from Topix, and only the next
                // price list tells whether this one does.
                if ($package->wasRecentlyCreated) {
                    SupplierProduct::whereRelation('supplier', 'code', TopixService::SUPPLIER)
                        ->whereRelation('mappings', 'package_id', $package->id)
                        ->whereNull('observed_at')
                        ->update(['stock_status' => StockStatus::OutOfStock, 'stock_reason' => 'not_listed']);
                }
            }
        }, SupplierMappingService::ATTEMPTS);

        return $this->list();
    }

    /**
     * The start says that the admin has compared the product with its packages, so it also verifies the mappings.
     *
     * @return array{is_enabled: bool, products: list<array<string, mixed>>}
     *
     * @throws MappingNotFoundException when no package is linked
     */
    public function pause(int $id, bool $isPaused, int $adminId): array
    {
        DB::transaction(function () use ($id, $isPaused, $adminId): void {
            $product = $this->find($id);
            $before = $product->only(['is_paused']);

            if (! $isPaused) {
                if ($product->mappings()->doesntExist()) {
                    throw new MappingNotFoundException;
                }

                $product->mappings()->update(['state' => MappingState::Verified, 'verified_by' => $adminId, 'verified_at' => now()]);
            }

            $product->update(['is_paused' => $isPaused]);
            AdminAuditLog::record('gamecore.paused', $product, $before, $product->only(['is_paused']), $adminId);
        }, SupplierMappingService::ATTEMPTS);

        return $this->list();
    }

    /**
     * Give the linked packages of one kind the price of Nexus plus a markup, rounded up to cents. Limblox delivers Robux most of the time,
     * so for them this only raises a price that is too low for Nexus.
     *
     * @param  string  $markupPercent  up to two decimals
     * @return array{updated: int, is_enabled: bool, products: list<array<string, mixed>>}
     */
    public function setPrices(string $kind, string $markupPercent, int $adminId): array
    {
        $updated = DB::transaction(function () use ($kind, $markupPercent, $adminId): int {
            $products = SupplierProduct::with('mappings.package')
                ->whereRelation('supplier', 'code', GameCoreService::SUPPLIER)
                ->whereNotNull('cost_usd')
                ->get()
                ->filter(fn (SupplierProduct $product): bool => $product->details['kind'] === $kind);
            $updated = 0;

            foreach ($products as $product) {
                foreach ($product->mappings->pluck('package') as $package) {
                    $prices = $this->prices($product, $markupPercent);
                    $columns = $kind === GameCoreCatalog::CARD ? $prices : [
                        'sell_price' => (float) $package->sell_price < (float) $prices['sell_price'] ? $prices['sell_price'] : $package->sell_price,
                    ];
                    $before = $package->only(array_keys($columns));
                    $package->fill($columns);

                    if ($package->isDirty()) {
                        $package->save();
                        AdminAuditLog::record('gamecore.priced', $package, $before, [...$columns, 'markup_percent' => $markupPercent], $adminId);
                        $updated++;
                    }
                }
            }

            return $updated;
        }, SupplierMappingService::ATTEMPTS);

        return ['updated' => $updated, ...$this->list()];
    }

    private function find(int $id): SupplierProduct
    {
        return SupplierProduct::whereKey($id)->whereRelation('supplier', 'code', GameCoreService::SUPPLIER)->lockForUpdate()->first()
            ?? throw new MappingNotFoundException;
    }

    /**
     * @param  Collection<int, Package>  $packages
     * @return Collection<int, Package>
     */
    private function ofAmount(Collection $packages, SupplierProduct $product): Collection
    {
        return $product->details['kind'] === null ? collect() : $packages->filter(
            fn (Package $package): bool => $package->isGiftCard() === ($product->details['kind'] === GameCoreCatalog::CARD)
                && GameCoreCatalog::amountOf($package) === $product->details['amount'],
        );
    }

    private function createCard(Game $roblox, SupplierProduct $product): Package
    {
        $robux = (int) $product->details['amount'];

        return $roblox->packages()->create([
            // The page translates this name.
            'name' => "{$robux} Robux Gift Card",
            'primary_sku' => "RBX-PIN-{$robux} Robux",
            'delivery_type' => Package::GIFT_CARD,
            'is_active' => true,
            ...$this->prices($product, (string) config('services.supplier.markup_percent')),
        ]);
    }

    /**
     * @return array{cost_price: string, sell_price: string}
     */
    private function prices(SupplierProduct $product, string $markupPercent): array
    {
        // In whole cents, because a float would sometimes round a price up by one cent too much.
        $cost = (int) ceil(round((float) $product->cost_usd * 100, 4));
        $price = intdiv($cost * (10_000 + (int) round((float) $markupPercent * 100)) + 9_999, 10_000);

        return ['cost_price' => number_format($cost / 100, 2, '.', ''), 'sell_price' => number_format($price / 100, 2, '.', '')];
    }

    /**
     * @param  Collection<int, Package>  $packages
     * @return list<array<string, mixed>>
     */
    private function present(Collection $packages): array
    {
        return $packages->map(fn (Package $package): array => [
            ...$package->only(['id', 'name', 'primary_sku', 'is_active']),
            'sell_price_usd' => $package->sell_price,
        ])->values()->all();
    }
}
