<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\MappingState;
use App\Enums\RobuxRoute;
use App\Exceptions\MappingNotFoundException;
use App\Exceptions\MappingOutdatedException;
use App\Exceptions\PermanentSupplierException;
use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Suppliers\GameCoreCatalog;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Links packages to the products of the suppliers. The SKU of the package names the product, never its display name. For GameCore it
 * is the backup SKU, see GameCoreCatalog.
 *
 * It only describes. Who delivers an order still depends on the settings, see SmileOneService::supplierNameFor().
 */
class SupplierMappingService
{
    private const int DEFAULT_PER_PAGE = 20;

    /**
     * A deadlock is possible, because packages share the pool of LimbLox.
     */
    public const int ATTEMPTS = 3;

    public function __construct(
        private readonly TopixCatalog $topix,
        private readonly SupplierBalanceService $balances,
    ) {}

    /**
     * Give a package the mappings that its SKU names. A new mapping is unverified, and so is one whose product has changed:
     * the admin has checked another product. A mapping that still fits stays as it is.
     */
    public function syncPackage(Package $package): void
    {
        DB::transaction(function () use ($package): void {
            // Every change of a mapping locks the package first, so nobody verifies a mapping while its SKU changes.
            $package = Package::with('game')->whereKey($package->id)->lockForUpdate()->firstOrFail();
            $products = $this->productsOf($package);
            $mappings = $this->mappings()->where('package_id', $package->id)->get()->keyBy('supplier.code');

            foreach ($mappings->diffKeys($products) as $mapping) {
                AdminAuditLog::record('mapping.removed', $mapping, $this->facts($mapping), []);
                $mapping->delete();
            }
            foreach ($products as $supplier => $product) {
                $this->map($package, $supplier, $product, $mappings->get($supplier));
            }
        }, self::ATTEMPTS);
    }

    /**
     * @return array<string, int> how many mappings each supplier has now
     */
    public function syncAll(): array
    {
        Package::query()->select('id')->lazyById()->each($this->syncPackage(...));

        return Supplier::withCount('mappings')->orderBy('id')->pluck('mappings_count', 'code')->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function suppliers(): array
    {
        $counts = PackageSupplierMapping::toBase()->selectRaw('supplier_id, state, count(*) as total')->groupBy('supplier_id', 'state')->get();

        return Supplier::orderBy('id')->get()->map(fn (Supplier $supplier): array => [
            'code' => $supplier->code,
            'name' => $supplier->name,
            'balance' => $this->balances->present($supplier),
            'capabilities' => SupplierCapabilities::of($supplier->code),
            'mappings' => array_map(
                fn (MappingState $state): array => [
                    'state' => $state->value,
                    'total' => (int) ($counts->where('supplier_id', $supplier->id)->firstWhere('state', $state->value)->total ?? 0),
                ],
                MappingState::cases(),
            ),
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function list(array $filters): array
    {
        $page = $this->mappings()
            ->when($filters['supplier'] ?? null, fn (Builder $query, string $code): Builder => $query->whereRelation('supplier', 'code', $code))
            ->when($filters['state'] ?? null, fn (Builder $query, string $state): Builder => $query->where('state', $state))
            ->when($filters['game'] ?? null, fn (Builder $query, string $slug): Builder => $query->whereRelation('package.game', 'slug', $slug))
            ->orderBy('package_id')
            ->orderBy('supplier_id')
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), page: (int) ($filters['page'] ?? 1));

        return [
            'data' => array_map($this->present(...), $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    /**
     * @param  string  $checkedSku  the SKU that the admin has seen. When the package has another one by now, the admin has
     *                              checked another product
     * @return array<string, mixed>
     *
     * @throws MappingNotFoundException
     * @throws MappingOutdatedException
     */
    public function update(int $id, int $adminId, MappingState $state, string $checkedSku, ?string $region, ?string $note): array
    {
        return DB::transaction(function () use ($id, $adminId, $state, $checkedSku, $region, $note): array {
            $packageId = PackageSupplierMapping::whereKey($id)->value('package_id') ?? throw new MappingNotFoundException;
            $package = Package::with('game')->whereKey($packageId)->lockForUpdate()->first() ?? throw new MappingNotFoundException;
            // A locking read, because the first read may be older than the lock.
            $mapping = $this->mappings()->whereKey($id)->lockForUpdate()->first() ?? throw new MappingNotFoundException;
            $product = $this->productsOf($package)[$mapping->supplier->code] ?? null;

            // The second part finds a SKU that somebody has changed in the database without syncPackage().
            if ($package->primary_sku !== $checkedSku
                || $product === null
                || $product['product_code'] !== $mapping->product->product_code
                || $product['pool_units'] !== $mapping->pool_units) {
                throw new MappingOutdatedException;
            }

            $before = $this->facts($mapping);
            $isVerified = $state === MappingState::Verified;
            $mapping->fill([
                'state' => $state,
                'region' => $region,
                'note' => $note,
                'verified_by' => $isVerified ? $adminId : null,
                'verified_at' => $isVerified ? now() : null,
            ])->save();
            AdminAuditLog::record('mapping.updated', $mapping, $before, $this->facts($mapping));

            return $this->present($this->mappings()->findOrFail($id));
        }, self::ATTEMPTS);
    }

    /**
     * For a package that we have made for a route of LimbLox. Its SKU comes from the route itself, so there is nothing that an
     * admin could compare.
     */
    public function verifyRoute(Package $package, int $adminId): void
    {
        $mapping = $this->mappings()->where('package_id', $package->id)->whereRelation('product', 'is_shared_pool', true)->sole();
        $before = $this->facts($mapping);
        $mapping->update(['state' => MappingState::Verified, 'verified_by' => $adminId, 'verified_at' => now()]);
        AdminAuditLog::record('mapping.updated', $mapping, $before, $this->facts($mapping), $adminId);
    }

    /**
     * @return array<string, array{product_code: string, is_shared_pool: bool, pool_units: int|null}> by supplier
     */
    private function productsOf(Package $package): array
    {
        if (! isset(TopixCatalog::GAMES[$package->game->slug])) {
            return [];
        }

        $route = $package->isGiftCard() ? null : RobuxRoute::ofSku($package->primary_sku);
        $robux = RobuxRoute::robuxIn($package->primary_sku);
        $pool = $route === null || $robux === null ? [] : [
            LimbloxService::SUPPLIER => ['product_code' => $route->value, 'is_shared_pool' => true, 'pool_units' => $robux],
        ];
        $linked = $package->game->slug === Game::ROBLOX ? GameCoreCatalog::linkedProduct($package) : null;

        if ($linked !== null) {
            $pool[GameCoreService::SUPPLIER] = ['product_code' => $linked->product_code, 'is_shared_pool' => false, 'pool_units' => null];
        }

        // Topix only has the Robux that we sell as Instant Transfer.
        if (in_array($route, [RobuxRoute::Group, RobuxRoute::Gamepass], true)) {
            return $pool;
        }

        try {
            ['game' => $game, 'denom' => $denom] = $this->topix->productOf($package);
        } catch (PermanentSupplierException) {
            // A gift card from our own stock or from GameCore, or a placeholder.
            return array_intersect_key($pool, [GameCoreService::SUPPLIER => true]);
        }

        return [
            TopixService::SUPPLIER => ['product_code' => "{$game}:{$denom}", 'is_shared_pool' => false, 'pool_units' => null],
            ...$pool,
        ];
    }

    /**
     * @param  array{product_code: string, is_shared_pool: bool, pool_units: int|null}  $product
     */
    private function map(Package $package, string $supplier, array $product, ?PackageSupplierMapping $mapping): void
    {
        $supplierId = Supplier::where('code', $supplier)->valueOrFail('id');
        $key = ['supplier_id' => $supplierId, 'product_code' => $product['product_code']];
        SupplierProduct::insertOrIgnore([
            ...$key, 'is_shared_pool' => $product['is_shared_pool'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        // A locking read also sees a row that another transaction has just added.
        $link = [
            'supplier_product_id' => SupplierProduct::where($key)->sharedLock()->valueOrFail('id'),
            'pool_units' => $product['pool_units'],
        ];

        if ($mapping === null) {
            PackageSupplierMapping::create([
                'package_id' => $package->id, 'supplier_id' => $supplierId, 'state' => MappingState::Unverified, ...$link,
            ]);

            return;
        }
        if ($mapping->only(array_keys($link)) === $link) {
            return;
        }

        $before = $this->facts($mapping);
        $mapping->update([
            ...$link, 'state' => MappingState::Unverified, 'region' => null, 'note' => null, 'verified_by' => null, 'verified_at' => null,
        ]);
        AdminAuditLog::record('mapping.product_changed', $mapping, $before, $this->facts($mapping->load('product')));
    }

    /**
     * With the number of other packages on sale that are the same product in the same amount.
     *
     * @return Builder<PackageSupplierMapping>
     */
    private function mappings(): Builder
    {
        return PackageSupplierMapping::with(['package.game', 'supplier', 'product', 'verifier'])
            ->select('package_supplier_mappings.*')
            ->selectSub(fn (QueryBuilder $query): QueryBuilder => $query->from('package_supplier_mappings as other')
                ->join('packages', 'packages.id', '=', 'other.package_id')
                ->selectRaw('count(*)')
                ->where('packages.is_active', true)
                ->whereColumn('other.id', '!=', 'package_supplier_mappings.id')
                ->whereColumn('other.supplier_product_id', 'package_supplier_mappings.supplier_product_id')
                ->whereRaw('coalesce(other.pool_units, 0) = coalesce(package_supplier_mappings.pool_units, 0)'), 'duplicates');
    }

    /**
     * What the audit log keeps.
     *
     * @return array<string, mixed>
     */
    private function facts(PackageSupplierMapping $mapping): array
    {
        return [
            'package_id' => $mapping->package_id,
            'supplier' => $mapping->supplier->code,
            'product_code' => $mapping->product->product_code,
            'pool_units' => $mapping->pool_units,
            'state' => $mapping->state->value,
            'region' => $mapping->region,
            'note' => $mapping->note,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PackageSupplierMapping $mapping): array
    {
        return [
            'id' => $mapping->id,
            'supplier' => $mapping->supplier->code,
            'package' => [
                'id' => $mapping->package->id,
                'name' => $mapping->package->name,
                'game' => $mapping->package->game->slug,
                'primary_sku' => $mapping->package->primary_sku,
                'delivery_type' => $mapping->package->delivery_type,
                'is_active' => $mapping->package->is_active,
            ],
            'product_code' => $mapping->product->product_code,
            'is_shared_pool' => $mapping->product->is_shared_pool,
            'pool_units' => $mapping->pool_units,
            'state' => $mapping->state->value,
            'has_duplicate' => $mapping->duplicates > 0,
            'region' => $mapping->region,
            'note' => $mapping->note,
            'verified_by' => $mapping->verifier?->name,
            'verified_at' => $mapping->verified_at?->toIso8601ZuluString(),
        ];
    }
}
