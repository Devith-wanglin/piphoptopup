<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\StockStatus;
use App\Enums\SupplierHealth;
use App\Enums\SyncRunStatus;
use App\Models\PackageSupplierMapping;
use App\Models\StockObservation;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Support\BusinessDay;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Reads what StockSyncService has saved, for the admin panel. It never asks a supplier.
 */
class StockMonitorService
{
    private const int DEFAULT_PER_PAGE = 20;

    /**
     * So many failed checks in a row mean that the API is down, and not only slow for a moment.
     */
    private const int FAILURES_UNTIL_UNAVAILABLE = 3;

    /**
     * How many hours one bar of the chart has.
     */
    private const array RANGES = ['24h' => ['hours' => 24, 'bucket' => 1], '7d' => ['hours' => 168, 'bucket' => 6]];

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'is_automatic' => config('inventory.sync_enabled'),
            'suppliers' => Supplier::orderBy('id')->get()->map($this->supplier(...))->all(),
        ];
    }

    /**
     * One row for every package and supplier. Problems come first.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function items(array $filters): array
    {
        $order = array_map(fn (StockStatus $status): string => $status->value, [
            StockStatus::OutOfStock, StockStatus::LowStock, StockStatus::ApiError, StockStatus::Unknown, StockStatus::InStock,
        ]);
        $page = PackageSupplierMapping::with(['package.game', 'supplier', 'product'])
            ->select('package_supplier_mappings.*')
            ->join('supplier_products', 'supplier_products.id', '=', 'package_supplier_mappings.supplier_product_id')
            ->when($filters['supplier'] ?? null, fn (Builder $query, string $code): Builder => $query->whereRelation('supplier', 'code', $code))
            ->when($filters['game'] ?? null, fn (Builder $query, string $slug): Builder => $query->whereRelation('package.game', 'slug', $slug))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('supplier_products.stock_status', $status))
            ->when($filters['freshness'] ?? null, fn (Builder $query, string $freshness): Builder => $query
                ->whereHas('product', fn (Builder $product): Builder => $this->whereStale($product, $freshness === 'stale')))
            ->when($filters['q'] ?? null, fn (Builder $query, string $text): Builder => $query->where(fn (Builder $any): Builder => $any
                ->where('supplier_products.product_code', 'like', "%{$text}%")
                ->orWhereHas('package', fn (Builder $package): Builder => $this->wherePackage($package, $text))))
            ->orderByRaw('case supplier_products.stock_status when ? then 0 when ? then 1 when ? then 2 when ? then 3 else 4 end', array_slice($order, 0, 4))
            ->orderBy('package_id')
            ->orderBy('package_supplier_mappings.supplier_id')
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), page: (int) ($filters['page'] ?? 1));

        return $this->page($page, $this->item(...));
    }

    /**
     * What has changed, newest first. The samples of the quantity are only for the chart.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function history(array $filters): array
    {
        $page = StockObservation::with(['product.supplier', 'product.mappings.package:id,name'])
            ->where('kind', '!=', StockObservation::QUANTITY)
            ->when($filters['supplier'] ?? null, fn (Builder $query, string $code): Builder => $query->whereRelation('product.supplier', 'code', $code))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('stock_status', $status))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('observed_at', '>=', BusinessDay::range($date)[0]))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date): Builder => $query->where('observed_at', '<=', BusinessDay::range($date)[1]))
            ->when($filters['q'] ?? null, fn (Builder $query, string $text): Builder => $query->whereHas('product', fn (Builder $product): Builder => $product
                ->where('product_code', 'like', "%{$text}%")
                ->orWhereHas('mappings.package', fn (Builder $package): Builder => $this->wherePackage($package, $text))))
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), page: (int) ($filters['page'] ?? 1));

        return $this->page($page, fn (StockObservation $change): array => [
            'id' => $change->id,
            'supplier' => $change->product->supplier->code,
            'product_code' => $change->product->product_code,
            'is_shared_pool' => $change->product->is_shared_pool,
            'packages' => $change->product->mappings->pluck('package.name')->values()->all(),
            'kind' => $change->kind,
            'previous_status' => $change->previous_status->value,
            'status' => $change->stock_status->value,
            'reason' => $change->stock_reason,
            'quantity' => $change->quantity,
            'cost_usd' => $change->cost_usd,
            'observed_at' => $change->observed_at->toIso8601ZuluString(),
        ]);
    }

    /**
     * For the charts.
     *
     * @return array{pool: list<array{at: string, quantity: int|null}>, low_stock: int, checks: list<array<string, mixed>>}
     */
    public function trends(string $range): array
    {
        ['hours' => $hours, 'bucket' => $bucket] = self::RANGES[$range];
        $from = now()->toImmutable()->subHours($hours);

        return [
            'pool' => $this->poolTrend($from),
            'low_stock' => config('inventory.limblox_low_stock'),
            'checks' => $this->checkTrend($from, $bucket * 3600),
        ];
    }

    /**
     * Every point is valid until the next one. A failed check has no quantity, which leaves a gap.
     *
     * @return list<array{at: string, quantity: int|null}>
     */
    private function poolTrend(CarbonImmutable $from): array
    {
        $pool = SupplierProduct::where('is_shared_pool', true)->whereHas('mappings')->first();

        if ($pool === null) {
            return [];
        }

        $changes = fn (): Builder => StockObservation::where('supplier_product_id', $pool->id);
        $points = $changes()->where('observed_at', '>=', $from)->orderBy('observed_at')->orderBy('id')->get(['observed_at', 'quantity'])
            ->map(fn (StockObservation $change): array => ['at' => $change->observed_at, 'quantity' => $change->quantity]);
        $before = $changes()->where('observed_at', '<', $from)->orderByDesc('observed_at')->orderByDesc('id')->first(['quantity']);

        if ($before !== null) {
            $points->prepend(['at' => $from, 'quantity' => $before->quantity]);
        }
        if ($points->isNotEmpty() && $pool->observed_at !== null && $pool->stock_status !== StockStatus::ApiError) {
            $points->push(['at' => $pool->observed_at, 'quantity' => $pool->quantity]);
        }

        return $points->map(fn (array $point): array => [...$point, 'at' => $point['at']->toIso8601ZuluString()])->values()->all();
    }

    /**
     * @return list<array<string, mixed>> by time. `latency_ms` is the average of the good answers, and null without one
     */
    private function checkTrend(CarbonImmutable $from, int $seconds): array
    {
        $codes = Supplier::orderBy('id')->pluck('code', 'id');
        $bucketOf = fn (int $timestamp): int => intdiv($timestamp, $seconds) * $seconds;
        $buckets = [];

        for ($at = $bucketOf($from->timestamp); $at <= now()->timestamp; $at += $seconds) {
            $buckets[$at] = $codes->mapWithKeys(fn (string $code): array => [$code => ['checks' => 0, 'failed' => 0, 'milliseconds' => 0]])->all();
        }

        SupplierSyncRun::toBase()
            ->where('created_at', '>=', CarbonImmutable::createFromTimestamp(array_key_first($buckets)))
            ->whereIn('status', [SyncRunStatus::Succeeded, SyncRunStatus::Failed])
            ->select(['id', 'supplier_id', 'status', 'latency_ms', 'created_at'])
            ->orderBy('id')
            ->each(function (object $run) use (&$buckets, $bucketOf, $codes): void {
                $at = $bucketOf(CarbonImmutable::parse($run->created_at, 'UTC')->timestamp);
                $isGood = $run->status === SyncRunStatus::Succeeded->value;
                $bucket = &$buckets[$at][$codes[$run->supplier_id]];
                $bucket['checks']++;
                $bucket['failed'] += $isGood ? 0 : 1;
                $bucket['milliseconds'] += $isGood ? (int) $run->latency_ms : 0;
            });

        return collect($buckets)->map(fn (array $suppliers, int $at): array => [
            'at' => CarbonImmutable::createFromTimestamp($at)->toIso8601ZuluString(),
            ...array_map(function (array $sum): array {
                $good = $sum['checks'] - $sum['failed'];

                return ['checks' => $sum['checks'], 'failed' => $sum['failed'], 'latency_ms' => $good === 0 ? null : intdiv($sum['milliseconds'], $good)];
            }, $suppliers),
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function supplier(Supplier $supplier): array
    {
        $products = SupplierProduct::whereBelongsTo($supplier)->whereHas('mappings')->get();
        $checks = SupplierSyncRun::whereBelongsTo($supplier)
            ->whereIn('status', [SyncRunStatus::Succeeded, SyncRunStatus::Failed])
            ->latest('id')
            ->limit(20)
            ->get();
        $last = $checks->first();
        $lastSuccess = SupplierSyncRun::whereBelongsTo($supplier)->where('status', SyncRunStatus::Succeeded)->latest('id')->first();
        $pool = $products->firstWhere('is_shared_pool', true);

        return [
            'code' => $supplier->code,
            'name' => $supplier->name,
            'health' => $this->healthOf($supplier->code, $checks)->value,
            'last_error' => $last?->status === SyncRunStatus::Failed ? $last->error_category : null,
            'last_attempt_at' => $last?->finished_at->toIso8601ZuluString(),
            'last_success_at' => $lastSuccess?->finished_at->toIso8601ZuluString(),
            'latency_ms' => $lastSuccess?->latency_ms,
            'is_syncing' => SupplierSyncRun::whereBelongsTo($supplier)->whereNotNull('active_key')->exists(),
            'fresh_minutes' => $this->freshMinutes($supplier->code),
            'counts' => array_map(fn (StockStatus $status): array => [
                'status' => $status->value,
                'total' => $products->where('stock_status', $status)->count(),
            ], StockStatus::cases()),
            'stale' => $products->filter(fn (SupplierProduct $product): bool => $this->isStale($supplier->code, $product->observed_at))->count(),
            'pool' => $pool === null ? null : [
                ...$this->stock($pool, $supplier->code),
                'low_stock' => config('inventory.limblox_low_stock'),
                'group_payout_robux' => $this->groupStock(),
            ],
        ];
    }

    /**
     * @return int|null null when it is not known. Redis gives a number back as a text
     */
    private function groupStock(): ?int
    {
        $robux = Cache::get(StockSyncService::GROUP_STOCK_KEY);

        return $robux === null ? null : (int) $robux;
    }

    /**
     * @param  Collection<int, SupplierSyncRun>  $checks  newest first
     */
    private function healthOf(string $code, Collection $checks): SupplierHealth
    {
        $last = $checks->first();

        // Nobody has asked for a long time, so an old answer proves nothing. After a failure, up to an hour can pass until
        // the next question, and the supplier must not look better in the meantime.
        $minutes = $this->freshMinutes($code) + ($last?->status === SyncRunStatus::Failed ? 60 : 0);

        if ($last === null || $last->finished_at < now()->subMinutes($minutes)) {
            return SupplierHealth::Unknown;
        }

        $failures = $checks->takeUntil(fn (SupplierSyncRun $run): bool => $run->status === SyncRunStatus::Succeeded)->count();

        if ($failures >= self::FAILURES_UNTIL_UNAVAILABLE || $last->error_category === 'rejected_key') {
            return SupplierHealth::Unavailable;
        }

        // One of the price lists can fail while the others work.
        return $checks->unique('scope')->contains('status', SyncRunStatus::Failed) ? SupplierHealth::Degraded : SupplierHealth::Healthy;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(PackageSupplierMapping $mapping): array
    {
        $package = $mapping->package;
        $product = $mapping->product;

        return [
            'id' => $mapping->id,
            'supplier' => $mapping->supplier->code,
            'package' => [
                'id' => $package->id,
                'name' => $package->name,
                'game' => $package->game->slug,
                'primary_sku' => $package->primary_sku,
                'is_active' => $package->is_active,
            ],
            'product_code' => $product->product_code,
            'is_shared_pool' => $product->is_shared_pool,
            'pool_units' => $mapping->pool_units,
            // The largest order that the pool can fill now may be smaller than this package.
            'exceeds_pool' => $product->max_per_order !== null && $mapping->pool_units > $product->max_per_order,
            'mapping_state' => $mapping->state->value,
            ...$this->stock($product, $mapping->supplier->code),
        ];
    }

    /**
     * `cost_usd` of a pool is the price of 1,000 Robux.
     *
     * @return array<string, mixed>
     */
    private function stock(SupplierProduct $product, string $supplier): array
    {
        return [
            'status' => $product->stock_status->value,
            'reason' => $product->stock_reason,
            'quantity' => $product->quantity,
            'max_per_order' => $product->max_per_order,
            'cost_usd' => $product->cost_usd,
            'observed_at' => $product->observed_at?->toIso8601ZuluString(),
            'attempted_at' => $product->attempted_at?->toIso8601ZuluString(),
            'is_stale' => $this->isStale($supplier, $product->observed_at),
        ];
    }

    private function freshMinutes(string $supplier): int
    {
        return config("inventory.suppliers.{$supplier}.fresh");
    }

    /**
     * Data that was never read is old too.
     */
    private function isStale(string $supplier, ?CarbonInterface $time): bool
    {
        return $time === null || $time < now()->subMinutes($this->freshMinutes($supplier));
    }

    /**
     * The same rule as isStale(), for the database.
     *
     * @param  Builder<SupplierProduct>  $products
     * @return Builder<SupplierProduct>
     */
    private function whereStale(Builder $products, bool $isStale): Builder
    {
        return $products->where(function (Builder $any) use ($isStale): void {
            foreach (Supplier::pluck('code', 'id') as $id => $code) {
                $limit = now()->subMinutes($this->freshMinutes($code));
                $any->orWhere(fn (Builder $query): Builder => $query->where('supplier_id', $id)->where(fn (Builder $time): Builder => $isStale
                    ? $time->whereNull('observed_at')->orWhere('observed_at', '<', $limit)
                    : $time->where('observed_at', '>=', $limit)));
            }
        });
    }

    private function wherePackage(Builder $packages, string $text): Builder
    {
        return $packages->where(fn (Builder $any): Builder => $any
            ->where('name', 'like', "%{$text}%")
            ->orWhere('primary_sku', 'like', "%{$text}%"));
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    private function page(LengthAwarePaginator $page, callable $present): array
    {
        return [
            'data' => array_map($present, $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }
}
