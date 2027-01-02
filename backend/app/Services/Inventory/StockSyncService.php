<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\RobuxRoute;
use App\Enums\StockStatus;
use App\Enums\SyncRunStatus;
use App\Exceptions\SupplierException;
use App\Exceptions\SupplierNotFoundException;
use App\Exceptions\SyncInProgressException;
use App\Jobs\SyncSupplierStockJob;
use App\Models\StockObservation;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Services\Alerts\InventoryAlertService;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps the stock of the suppliers up to date. A run is one question to one supplier. Its row is also the lock: while it is
 * queued or running, nobody can start a second one for the same question.
 */
class StockSyncService
{
    /**
     * A run that takes longer has lost its worker or its queue. Another one may then take its place.
     */
    private const int ABANDONED_AFTER_MINUTES = 5;

    /**
     * After a rejected key, asking again only helps when somebody has changed it.
     */
    private const int REJECTED_KEY_MINUTES = 60;

    /**
     * The scheduler comes once per minute. Without this, a check that started two seconds late would wait for another one.
     */
    private const int SLACK_SECONDS = 30;

    /**
     * The pool changes all the time. More rows would not make the chart better.
     */
    private const int QUANTITY_SAMPLE_MINUTES = 10;

    /**
     * A price list that suddenly misses more than half of our products, and at least this many, is probably broken.
     */
    private const int SUSPICIOUS_LOSS = 5;

    /**
     * When Topix still sends the same short list after this time, it is true.
     */
    private const int SUSPICIOUS_MINUTES = 20;

    private const int KEEP_RUNS_DAYS = 7;

    private const int KEEP_OBSERVATIONS_DAYS = 90;

    /**
     * A new mapping can add a product at the same time, so a deadlock is possible.
     */
    private const int ATTEMPTS = 3;

    public function __construct(
        private readonly SupplierStockReader $reader,
        private readonly InventoryAlertService $alerts,
    ) {}

    /**
     * For the scheduler. Topix allows only a few questions per minute, so its four lists never come at once.
     */
    public function dispatchDue(): void
    {
        foreach (Supplier::orderBy('id')->get() as $supplier) {
            if (! $this->reader->isConfigured($supplier->code)) {
                continue;
            }

            $due = collect(SupplierStockReader::scopesOf($supplier->code))
                ->mapWithKeys(fn (string $scope): array => [$scope => $this->dueAt($supplier, $scope)])
                ->filter(fn (CarbonImmutable $dueAt): bool => $dueAt->isPast())
                ->sort()
                ->keys();
            $scopes = $supplier->code === TopixService::SUPPLIER ? $due->take(1) : $due;

            if ($scopes->isNotEmpty()) {
                $this->start($supplier, $scopes->all());
            }
        }
    }

    /**
     * For the button in the admin panel.
     *
     * @return list<array<string, mixed>> the runs, which are still waiting
     *
     * @throws SupplierNotFoundException
     * @throws SyncInProgressException
     */
    public function refresh(string $code, int $adminId): array
    {
        $supplier = Supplier::where('code', $code)->first() ?? throw new SupplierNotFoundException;

        return array_map($this->present(...), $this->start($supplier, SupplierStockReader::scopesOf($code), $adminId));
    }

    /**
     * @param  list<int>  $ids  empty for the latest ones
     * @return list<array<string, mixed>>
     *
     * @throws SupplierNotFoundException
     */
    public function runs(string $code, array $ids): array
    {
        $supplier = Supplier::where('code', $code)->first() ?? throw new SupplierNotFoundException;

        return SupplierSyncRun::whereBelongsTo($supplier)
            ->when($ids !== [], fn (Builder $query): Builder => $query->whereKey($ids))
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map($this->present(...))
            ->all();
    }

    /**
     * The job. No transaction is open while the supplier is asked.
     */
    public function run(int $runId): void
    {
        $isMine = SupplierSyncRun::whereKey($runId)->where('status', SyncRunStatus::Queued)
            ->update(['status' => SyncRunStatus::Running, 'started_at' => now()]) === 1;

        // Another worker has it, or it waited so long that it was given up.
        if (! $isMine) {
            return;
        }

        $run = SupplierSyncRun::with('supplier')->findOrFail($runId);
        $obstacle = $this->reader->obstacle($run->supplier->code);

        if ($obstacle !== null) {
            $this->finish($run, SyncRunStatus::Skipped, ['error_category' => $obstacle]);

            return;
        }

        $startedAt = hrtime(true);
        $latency = fn (): int => intdiv(hrtime(true) - $startedAt, 1_000_000);

        try {
            if ($run->supplier->code === LimbloxService::SUPPLIER) {
                $pool = $this->reader->pool(RobuxRoute::from($run->scope));
                $this->save($run, $latency(), 1, fn (): array => $this->poolState($pool), $this->timeOf($pool['as_of']));
            } else {
                $isGameCore = $run->supplier->code === GameCoreService::SUPPLIER;
                $prices = $isGameCore ? $this->reader->gameCorePrices($run->scope) : $this->reader->prices($run->scope);
                // Nexus only lists what can be ordered now.
                $listed = $isGameCore ? StockStatus::InStock : StockStatus::Unknown;
                $this->save($run, $latency(), count($prices), fn (SupplierProduct $product): array => $this->listState($product, $prices, $listed), now()->toImmutable());
            }
            if ($run->supplier->code !== TopixService::SUPPLIER) {
                // Customers see the new number at once, and not when the old answer has expired.
                rescue(fn (): bool => Cache::forget(LiveStockService::CACHE_KEY));
            }
        } catch (SupplierException $e) {
            $this->saveFailure($run, $latency(), $this->categoryOf($e), $e->getMessage());
        }
    }

    /**
     * The job has crashed or was stopped, so nobody knows what the supplier has answered.
     */
    public function abandon(int $runId): void
    {
        SupplierSyncRun::whereKey($runId)->whereNotNull('active_key')->update($this->abandoned());
    }

    public function prune(): void
    {
        SupplierSyncRun::where('created_at', '<', now()->subDays(self::KEEP_RUNS_DAYS))->whereNull('active_key')->delete();
        StockObservation::where('observed_at', '<', now()->subDays(self::KEEP_OBSERVATIONS_DAYS))->delete();
    }

    /**
     * The next time to ask. A skipped run does not count, so it is repeated after a minute.
     */
    private function dueAt(Supplier $supplier, string $scope): CarbonImmutable
    {
        $rules = config("inventory.suppliers.{$supplier->code}");
        $runs = fn (): Builder => SupplierSyncRun::whereBelongsTo($supplier)->where('scope', $scope);
        $last = $runs()->whereIn('status', [SyncRunStatus::Succeeded, SyncRunStatus::Failed])->latest('id')->first();

        if ($last === null) {
            return CarbonImmutable::createFromTimestamp(0);
        }

        $failures = $last->status === SyncRunStatus::Succeeded ? 0 : $runs()
            ->where('status', SyncRunStatus::Failed)
            ->where('id', '>', $runs()->where('status', SyncRunStatus::Succeeded)->max('id') ?? 0)
            ->count();
        // There is only one scheduler, so the usual random part of the wait is not needed.
        $minutes = match (true) {
            $failures === 0 => $rules['every'],
            $last->error_category === 'rejected_key' => self::REJECTED_KEY_MINUTES,
            default => min($rules['max_retry'], $rules['retry'] * 2 ** min($failures - 1, 10)),
        };

        return $last->started_at->toImmutable()->addMinutes($minutes)->subSeconds(self::SLACK_SECONDS);
    }

    /**
     * @param  list<string>  $scopes
     * @param  int|null  $adminId  null for the scheduler
     * @return list<SupplierSyncRun>
     *
     * @throws SyncInProgressException when an admin asks while a run is open
     */
    private function start(Supplier $supplier, array $scopes, ?int $adminId = null): array
    {
        $runs = DB::transaction(function () use ($supplier, $scopes, $adminId): array {
            // So that two requests see the runs of each other.
            Supplier::whereKey($supplier->id)->lockForUpdate()->first();
            SupplierSyncRun::whereBelongsTo($supplier)
                ->whereNotNull('active_key')
                ->where('created_at', '<', now()->subMinutes(self::ABANDONED_AFTER_MINUTES))
                ->update($this->abandoned());
            $open = SupplierSyncRun::whereBelongsTo($supplier)->whereNotNull('active_key')->whereIn('scope', $scopes)->pluck('scope')->all();

            if ($open !== [] && $adminId !== null) {
                throw new SyncInProgressException;
            }

            return array_map(fn (string $scope): SupplierSyncRun => SupplierSyncRun::create([
                'supplier_id' => $supplier->id,
                'scope' => $scope,
                'active_key' => "{$supplier->code}:{$scope}",
                'requested_by' => $adminId,
                'status' => SyncRunStatus::Queued,
            ]), array_values(array_diff($scopes, $open)));
        }, self::ATTEMPTS);

        try {
            // After the transaction, because the worker would not find the run before.
            foreach ($runs as $run) {
                SyncSupplierStockJob::dispatch($run->id);
            }
        } catch (Throwable $e) {
            // The queue is down. The button must work again as soon as it is back.
            SupplierSyncRun::whereKey(array_column($runs, 'id'))->where('status', SyncRunStatus::Queued)
                ->update([...$this->abandoned(), 'error_category' => 'queue_unavailable']);

            throw $e;
        }

        return $runs;
    }

    /**
     * @param  Closure(SupplierProduct): array{0: StockStatus, 1: string, 2: array<string, mixed>}  $stateOf  the status, the
     *                                                                                                        reason and the numbers
     */
    private function save(SupplierSyncRun $run, int $latency, int $seen, Closure $stateOf, CarbonImmutable $observedAt): void
    {
        $transitions = [];
        $isSuspicious = DB::transaction(function () use ($run, $latency, $seen, $stateOf, $observedAt, &$transitions): ?bool {
            // It took so long that another run may have newer data.
            if (! $this->isStillMine($run)) {
                return null;
            }

            $products = $this->productsOf($run);
            $states = $products->mapWithKeys(fn (SupplierProduct $product): array => [$product->id => $stateOf($product)]);

            if ($this->isSuspicious($run, $products, $states->all(), $seen)) {
                return true;
            }

            $changed = 0;
            $unchanged = [];

            foreach ($products as $product) {
                [$status, $reason, $numbers] = $states[$product->id];
                $previous = $product->stock_status;
                $previousReason = $product->stock_reason;
                $product->fill(['stock_status' => $status, 'stock_reason' => $reason, ...$numbers]);
                $kind = $this->kindOfChange($product, $observedAt);

                if ($kind !== null) {
                    $changed++;
                    $this->observe($product, $run, $kind, $previous, $observedAt);
                }
                if ($product->isDirty()) {
                    $product->fill(['observed_at' => $observedAt, 'attempted_at' => now()])->save();
                } else {
                    $unchanged[] = $product->id;
                }

                $transitions[] = [
                    'product' => $product, 'previous' => $previous, 'previous_reason' => $previousReason, 'status' => $status, 'reason' => $reason,
                ];
            }

            SupplierProduct::whereKey($unchanged)->update(['observed_at' => $observedAt, 'attempted_at' => now()]);
            $this->finish($run, SyncRunStatus::Succeeded, [
                'latency_ms' => $latency, 'products_seen' => $seen, 'products_changed' => $changed,
            ]);

            return false;
        }, self::ATTEMPTS);

        if ($isSuspicious === null) {
            return;
        }
        if ($isSuspicious) {
            Log::warning('inventory.suspicious_list', ['supplier' => $run->supplier->code, 'scope' => $run->scope, 'products' => $seen]);
            $this->saveFailure($run, $latency, 'suspicious_list', "The list has only {$seen} products, and most of ours are missing.", $seen);

            return;
        }

        $this->alerts->recordStockTransitions($transitions);
        $this->alerts->recordRunSucceeded($run->supplier, $run->scope);
    }

    /**
     * A failed check says nothing about the stock. So the products keep their last good numbers and the time of them.
     */
    private function saveFailure(SupplierSyncRun $run, int $latency, string $category, string $message, ?int $seen = null): void
    {
        $isRecorded = DB::transaction(function () use ($run, $latency, $category, $message, $seen): bool {
            if (! $this->isStillMine($run)) {
                return false;
            }

            $changed = 0;

            foreach ($this->productsOf($run) as $product) {
                $previous = $product->stock_status;
                $product->fill(['stock_status' => StockStatus::ApiError, 'stock_reason' => $category, 'attempted_at' => now()])->save();

                if ($previous !== StockStatus::ApiError) {
                    $changed++;
                    $this->observe($product, $run, StockObservation::STATUS, $previous, now()->toImmutable(), hasNumbers: false);
                }
            }

            $this->finish($run, SyncRunStatus::Failed, [
                'error_category' => $category,
                'error_message' => Str::limit($message, 497),
                'latency_ms' => $latency,
                'products_seen' => $seen,
                'products_changed' => $changed,
            ]);

            return true;
        }, self::ATTEMPTS);

        if ($isRecorded) {
            $this->alerts->recordRunFailed($run->supplier, $run->scope, $category);
        }
    }

    private function isStillMine(SupplierSyncRun $run): bool
    {
        return SupplierSyncRun::whereKey($run->id)->where('status', SyncRunStatus::Running)->lockForUpdate()->exists();
    }

    /**
     * Only products that a package uses, and every route of LimbLox: the owner reads its price before there is a package.
     *
     * @return Collection<int, SupplierProduct>
     */
    private function productsOf(SupplierSyncRun $run): Collection
    {
        return SupplierProduct::where('supplier_id', $run->supplier_id)
            ->where(fn (Builder $query): Builder => $query
                ->where('product_code', $run->scope)
                ->orWhere('product_code', 'like', "{$run->scope}:%"))
            ->where(fn (Builder $query): Builder => $query->where('is_shared_pool', true)->orWhereHas('mappings'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  array{total_robux: int|null, max_order_robux: int, rate_usd_per_1k: string|null}  $pool
     * @return array{0: StockStatus, 1: string, 2: array<string, mixed>}
     */
    private function poolState(array $pool): array
    {
        $robux = $pool['total_robux'] ?? $pool['max_order_robux'];
        $status = match (true) {
            $robux === 0 || $pool['max_order_robux'] === 0 => StockStatus::OutOfStock,
            $robux <= config('inventory.limblox_low_stock') => StockStatus::LowStock,
            default => StockStatus::InStock,
        };

        return [$status, 'shared_pool', [
            'quantity' => $pool['total_robux'],
            'max_per_order' => $pool['max_order_robux'],
            'cost_usd' => $this->toCost($pool['rate_usd_per_1k']),
        ]];
    }

    /**
     * Topix never says that a product is in stock. Only a product that is missing from a good list is not for sale.
     *
     * @param  array<string, float>  $prices
     * @param  StockStatus  $listed  what it means that the supplier lists a product
     * @return array{0: StockStatus, 1: string, 2: array<string, mixed>}
     */
    private function listState(SupplierProduct $product, array $prices, StockStatus $listed): array
    {
        $price = $prices[$product->product_code] ?? null;

        return $price === null
            ? [StockStatus::OutOfStock, 'not_listed', ['cost_usd' => null]]
            : [$listed, 'listed', ['cost_usd' => $this->toCost($price)]];
    }

    /**
     * Half a price list must not take half of the shop off sale.
     *
     * @param  Collection<int, SupplierProduct>  $products
     * @param  array<int, array{0: StockStatus, 1: string, 2: array<string, mixed>}>  $states
     */
    private function isSuspicious(SupplierSyncRun $run, Collection $products, array $states, int $seen): bool
    {
        // Only a product from a good list has a price.
        $listed = $products->whereNotNull('cost_usd')->where('is_shared_pool', false);
        $lost = $listed->filter(fn (SupplierProduct $product): bool => $states[$product->id][1] === 'not_listed')->count();

        if ($lost < self::SUSPICIOUS_LOSS || $lost * 2 <= $listed->count()) {
            return false;
        }

        $runs = fn (): Builder => SupplierSyncRun::where('supplier_id', $run->supplier_id)->where('scope', $run->scope);

        return $runs()->where('error_category', 'suspicious_list')
            ->where('products_seen', $seen)
            ->where('finished_at', '<=', now()->subMinutes(self::SUSPICIOUS_MINUTES))
            ->where('id', '>', $runs()->where('status', SyncRunStatus::Succeeded)->max('id') ?? 0)
            ->doesntExist();
    }

    /**
     * @return string|null null when the history does not need a row
     */
    private function kindOfChange(SupplierProduct $product, CarbonImmutable $observedAt): ?string
    {
        if ($product->isDirty('stock_status') || $product->observed_at === null) {
            return StockObservation::STATUS;
        }
        // The rate of the pool changes with its quantity.
        if ($product->isDirty('cost_usd') && ! $product->is_shared_pool) {
            return StockObservation::COST;
        }
        if (! $product->isDirty('quantity')) {
            return null;
        }

        $last = StockObservation::where('supplier_product_id', $product->id)->max('observed_at');

        return $last === null || CarbonImmutable::parse($last)->addMinutes(self::QUANTITY_SAMPLE_MINUTES) <= $observedAt
            ? StockObservation::QUANTITY
            : null;
    }

    private function observe(
        SupplierProduct $product,
        SupplierSyncRun $run,
        string $kind,
        StockStatus $previous,
        CarbonImmutable $observedAt,
        bool $hasNumbers = true,
    ): void {
        StockObservation::insert([
            'supplier_product_id' => $product->id,
            'supplier_sync_run_id' => $run->id,
            'kind' => $kind,
            'previous_status' => $previous->value,
            'stock_status' => $product->stock_status->value,
            'stock_reason' => $product->stock_reason,
            'quantity' => $hasNumbers ? $product->quantity : null,
            'cost_usd' => $hasNumbers ? $product->cost_usd : null,
            'observed_at' => $observedAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function finish(SupplierSyncRun $run, SyncRunStatus $status, array $result): void
    {
        SupplierSyncRun::whereKey($run->id)->where('status', SyncRunStatus::Running)
            ->update([...$result, 'status' => $status, 'active_key' => null, 'finished_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function abandoned(): array
    {
        return ['status' => SyncRunStatus::Skipped, 'error_category' => 'interrupted', 'active_key' => null, 'finished_at' => now()];
    }

    /**
     * SupplierClient starts every text with a code, and names the status of the answer.
     */
    private function categoryOf(SupplierException $e): string
    {
        $status = preg_match('/answered with status (\d{3})/', $e->getMessage(), $match) === 1 ? (int) $match[1] : 0;

        return match (true) {
            str_starts_with($e->getMessage(), 'INVALID_KEY') => 'rejected_key',
            str_starts_with($e->getMessage(), 'TIMEOUT') => 'timeout',
            $status === 429 => 'rate_limited',
            $status >= 500 => 'server_error',
            $status >= 400 => 'refused',
            default => 'unusable_answer',
        };
    }

    /**
     * When the supplier has counted. A clock that is ahead must not make old data look fresh.
     */
    private function timeOf(string $asOf): CarbonImmutable
    {
        return CarbonImmutable::parse($asOf)->utc()->min(now());
    }

    private function toCost(string|float|null $price): ?string
    {
        return $price === null ? null : number_format((float) $price, 4, '.', '');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SupplierSyncRun $run): array
    {
        return [
            'id' => $run->id,
            'scope' => $run->scope,
            'is_manual' => $run->requested_by !== null,
            'status' => $run->status->value,
            'error_category' => $run->error_category,
            'error_message' => $run->error_message,
            'products_seen' => $run->products_seen,
            'products_changed' => $run->products_changed,
            'latency_ms' => $run->latency_ms,
            'created_at' => $run->created_at->toIso8601ZuluString(),
            'finished_at' => $run->finished_at?->toIso8601ZuluString(),
        ];
    }
}
