<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Enums\AlertStatus;
use App\Enums\AlertType;
use App\Enums\OrderStatus;
use App\Enums\StockStatus;
use App\Enums\SupplierHealth;
use App\Enums\SyncRunStatus;
use App\Jobs\DeliverAlertNotificationJob;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Opens, updates, reminds about and resolves the alerts of the inventory. Every alert is saved together with a PENDING
 * delivery in one transaction, and the Telegram job is dispatched only after that transaction.
 */
class InventoryAlertService
{
    /**
     * A low balance is repeated after this time, or at once when it has lost this much more or falls below the last dollar.
     */
    private const int BALANCE_REMINDER_HOURS = 6;

    private const float BALANCE_DROP_USD = 1.0;

    private const float BALANCE_CRITICAL_USD = 1.0;

    public function __construct(
        private readonly AlertOutbox $outbox,
        private readonly SupplierHealthEvaluator $health,
    ) {}

    /**
     * After a successful stock check. Every product of the check is in the list, also the ones that did not change.
     *
     * @param  list<array{product: SupplierProduct, previous: StockStatus, previous_reason: string|null, status: StockStatus, reason: string}>  $transitions
     */
    public function recordStockTransitions(array $transitions): void
    {
        foreach ($transitions as $transition) {
            $product = $transition['product'];
            $product->loadMissing('supplier');
            $previous = $transition['previous'];
            $status = $transition['status'];
            $reason = $transition['reason'];

            if ($status === StockStatus::ApiError) {
                continue;
            }
            if ($product->is_paused) {
                // Nobody buys by this route, so its stock is no problem.
                $this->resolveByOpenKey("stock:{$product->id}", 'The sale of this route is stopped.');

                continue;
            }

            $package = $product->is_shared_pool
                ? null
                : $product->mappings()->with('package')->orderBy('package_id')->first()?->package;
            $refs = [
                'supplier_id' => $product->supplier_id,
                'supplier_product_id' => $product->id,
                'package_id' => $package?->id,
            ];
            $common = [
                'supplier' => $product->supplier?->code,
                'product_code' => $product->product_code,
                'package' => $package?->name,
                'status' => $status->value,
                'reason' => $reason,
                'quantity' => $product->quantity,
                'is_shared_pool' => $product->is_shared_pool,
            ];
            $key = "stock:{$product->id}";
            $open = InventoryAlert::where('open_key', $key)->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])->first();

            if ($previous === $status) {
                if ($open !== null) {
                    $this->dispatch($this->touchOpen($open, $common));
                }

                continue;
            }

            $type = match (true) {
                $status === StockStatus::OutOfStock => AlertType::OutOfStock,
                $status === StockStatus::LowStock => AlertType::LowStock,
                $open !== null || in_array($previous, [StockStatus::OutOfStock, StockStatus::LowStock], true) => AlertType::StockRestored,
                default => null,
            };

            // Another process has already opened the alert for this state. Its transition is the same as ours, only
            // older, so the open alert is touched and not resolved and opened again.
            if ($open !== null && $open->type === $type) {
                $this->dispatch($this->touchOpen($open, $common));

                continue;
            }

            if ($open !== null) {
                $this->resolveOpenAlert($open, "The stock status changed to {$status->value}.");
            }

            if ($type !== null) {
                $this->dispatch($this->upsertOpen($key, $type, $refs, [...$common, 'previous_status' => $previous->value]));
            }
        }
    }

    /**
     * After a check that worked. A failure of the same price list is over, and the health of the supplier may be better.
     */
    public function recordRunSucceeded(Supplier $supplier, string $scope): void
    {
        $this->resolveByOpenKey("sync_failure:{$supplier->id}:{$scope}", 'The stock check works again.');
        $this->updateHealth($supplier);
    }

    /**
     * After a check that failed. A failed check says nothing about the stock, so no stock alert changes here.
     */
    public function recordRunFailed(Supplier $supplier, string $scope, string $category): void
    {
        $consecutive = SupplierSyncRun::whereBelongsTo($supplier)
            ->where('scope', $scope)
            ->whereIn('status', [SyncRunStatus::Succeeded, SyncRunStatus::Failed])
            ->latest('id')
            ->limit(20)
            ->get(['status'])
            ->takeUntil(fn (SupplierSyncRun $run): bool => $run->status === SyncRunStatus::Succeeded)
            ->count();

        $this->dispatch($this->upsertOpen(
            "sync_failure:{$supplier->id}:{$scope}",
            AlertType::SyncFailure,
            ['supplier_id' => $supplier->id],
            ['supplier' => $supplier->code, 'scope' => $scope, 'error_category' => $category, 'consecutive_failures' => $consecutive],
        ));
        $this->updateHealth($supplier);
    }

    /**
     * Paid orders that wait too long for the supplier. An order that has left `paid` and `processing` resolves its alert.
     *
     * @return int how many orders are stuck
     */
    public function checkStuckOrders(): int
    {
        $minutes = (int) config('inventory.alerts.stuck_order_minutes', 25);
        $cutoff = now()->subMinutes($minutes);
        $count = 0;

        Order::query()
            ->whereIn('status', [OrderStatus::Paid, OrderStatus::Processing])
            ->whereNotNull('paid_at')
            ->where('paid_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($orders) use (&$count): void {
                foreach ($orders as $order) {
                    $code = $order->boundSupplier();
                    $supplierId = $code === null ? null : Supplier::where('code', $code)->value('id');
                    $context = [
                        'supplier' => $code,
                        'order_number' => $order->order_number,
                        'order_status' => $order->status->value,
                        'paid_at' => $order->paid_at->toIso8601ZuluString(),
                        'age_minutes' => (int) $order->paid_at->diffInMinutes(now()),
                    ];
                    $this->dispatch($this->upsertOpen(
                        "order_stuck:{$order->id}",
                        AlertType::OrderStuck,
                        ['supplier_id' => $supplierId, 'package_id' => $order->package_id, 'order_id' => $order->id],
                        $context,
                    ));
                    $count++;
                }
            });

        InventoryAlert::where('type', AlertType::OrderStuck->value)
            ->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])
            ->orderBy('id')
            ->chunkById(100, function ($alerts): void {
                foreach ($alerts as $alert) {
                    $order = $alert->order_id === null ? null : Order::find($alert->order_id);

                    if ($order === null || ! in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true)) {
                        $this->resolveOpenAlert($alert, 'The order is no longer waiting for delivery.');
                    }
                }
            });

        return $count;
    }

    /**
     * After the balance of a supplier was read.
     *
     * @param  float  $limit  in USD. Below it, the balance is low
     * @param  bool  $hasNewLimit  an admin has changed the limit, so nobody has added money
     */
    public function recordBalance(Supplier $supplier, float $limit, bool $hasNewLimit = false): void
    {
        $key = "low_balance:{$supplier->id}";
        $open = InventoryAlert::where('open_key', $key)->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])->first();
        $balance = number_format((float) $supplier->balance_usd, 2, '.', '');
        $refs = ['supplier_id' => $supplier->id];
        $context = ['supplier' => $supplier->code, 'balance_usd' => $balance, 'limit_usd' => number_format($limit, 2, '.', '')];

        if ((float) $supplier->balance_usd < $limit) {
            if ($open?->type === AlertType::LowBalance) {
                $this->dispatch($this->touchOpen($open, $context));

                return;
            }
            if ($open !== null) {
                $this->resolveOpenAlert($open, 'The balance is low again.');
            }

            $this->dispatch($this->upsertOpen($key, AlertType::LowBalance, $refs, [...$context, 'notified_balance_usd' => $balance]));

            return;
        }

        if ($open?->type !== AlertType::LowBalance) {
            return;
        }

        $this->resolveOpenAlert($open, $hasNewLimit ? 'An admin has changed the limit.' : 'The balance is above the limit again.');

        if (! $hasNewLimit) {
            $this->dispatch($this->upsertOpen($key, AlertType::BalanceRestored, $refs, $context));
        }
    }

    private function updateHealth(Supplier $supplier): void
    {
        [$previous, $current] = DB::transaction(function () use ($supplier): array {
            $fresh = Supplier::whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            $previous = SupplierHealth::tryFrom((string) $fresh->health) ?? SupplierHealth::Unknown;
            $current = $this->health->evaluate($fresh->code);
            $fresh->update(['health' => $current->value]);

            return [$previous, $current];
        });

        $key = "supplier_health:{$supplier->id}";
        $open = InventoryAlert::where('open_key', $key)->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])->first();
        $lastError = SupplierSyncRun::whereBelongsTo($supplier)->where('status', SyncRunStatus::Failed)->latest('id')->value('error_category');
        $context = [
            'supplier' => $supplier->code,
            'health' => $current->value,
            'previous_health' => $previous->value,
            'last_error' => $current === SupplierHealth::Healthy ? null : $lastError,
        ];

        if ($previous === $current) {
            if ($open !== null && in_array($current, [SupplierHealth::Degraded, SupplierHealth::Unavailable], true)) {
                $this->dispatch($this->touchOpen($open, $context));
            }

            return;
        }

        if ($open !== null) {
            $this->resolveOpenAlert($open, "The supplier health is now {$current->value}.");
        }

        $type = match ($current) {
            SupplierHealth::Degraded => AlertType::SupplierDegraded,
            SupplierHealth::Unavailable => AlertType::SupplierUnavailable,
            SupplierHealth::Healthy => in_array($previous, [SupplierHealth::Degraded, SupplierHealth::Unavailable], true) ? AlertType::SupplierRecovered : null,
            default => null,
        };

        if ($type !== null) {
            $this->dispatch($this->upsertOpen($key, $type, ['supplier_id' => $supplier->id], $context));
        }
    }

    /**
     * Opens a new alert, or updates and reminds the open one. The unique open_key makes sure that only one alert for the
     * same problem is open at a time, also when two processes report it at the same moment.
     *
     * @param  array<string, int|null>  $refs
     * @param  array<string, mixed>  $context
     * @return int|null the delivery that must be dispatched after the commit
     */
    private function upsertOpen(string $openKey, AlertType $type, array $refs, array $context): ?int
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                return DB::transaction(function () use ($openKey, $type, $refs, $context): ?int {
                    $now = now();
                    $refs = [
                        'supplier_id' => $refs['supplier_id'] ?? null,
                        'package_id' => $refs['package_id'] ?? null,
                        'supplier_product_id' => $refs['supplier_product_id'] ?? null,
                        'order_id' => $refs['order_id'] ?? null,
                    ];
                    // The unique open_key is the lock. A concurrent process waits here and then gets 0 rows inserted,
                    // instead of two gap locks that deadlock each other.
                    $inserted = DB::table('inventory_alerts')->insertOrIgnore([
                        'type' => $type->value,
                        'severity' => $type->severity()->value,
                        'status' => AlertStatus::Open->value,
                        'open_key' => $openKey,
                        ...$refs,
                        'context' => json_encode($context, JSON_THROW_ON_ERROR),
                        'detected_at' => $now,
                        'last_seen_at' => $now,
                        'last_notified_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $existing = InventoryAlert::where('open_key', $openKey)->lockForUpdate()->first();

                    if ($existing === null) {
                        return null;
                    }
                    if ($inserted === 1) {
                        return $this->outbox->enqueue($existing)->id;
                    }
                    if (! $existing->status->isActive()) {
                        // A closed alert should have released its key.
                        return null;
                    }

                    $existing->fill(array_filter($refs, fn ($value): bool => $value !== null));
                    $existing->context = array_merge($existing->context ?? [], $context);
                    $existing->last_seen_at = $now;
                    $notify = $this->reminderDue($existing);
                    if ($notify) {
                        $existing->last_notified_at = $now;
                    }
                    $existing->save();

                    return $notify ? $this->outbox->enqueue($existing)->id : null;
                }, 5);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt === 5) {
                    throw $e;
                }
                usleep(random_int(5_000, 40_000));
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return int|null the delivery that must be dispatched after the commit
     */
    private function touchOpen(InventoryAlert $alert, array $context): ?int
    {
        return DB::transaction(function () use ($alert, $context): ?int {
            $fresh = InventoryAlert::whereKey($alert->id)->lockForUpdate()->first();

            if ($fresh === null || ! $fresh->status->isActive()) {
                return null;
            }

            $fresh->context = array_merge($fresh->context ?? [], array_filter($context, fn ($value): bool => $value !== null));
            $fresh->last_seen_at = now();
            $notify = $this->reminderDue($fresh);
            if ($notify) {
                $fresh->last_notified_at = now();

                if ($fresh->type === AlertType::LowBalance) {
                    $fresh->context = [...$fresh->context, 'notified_balance_usd' => $fresh->context['balance_usd']];
                }
            }
            $fresh->save();

            return $notify ? $this->outbox->enqueue($fresh)->id : null;
        }, 5);
    }

    private function reminderDue(InventoryAlert $alert): bool
    {
        if ($alert->type->isRecovery()) {
            return false;
        }
        if ($alert->type === AlertType::LowBalance) {
            $balance = (float) $alert->context['balance_usd'];
            $told = (float) $alert->context['notified_balance_usd'];

            return $told - $balance >= self::BALANCE_DROP_USD
                || ($balance < self::BALANCE_CRITICAL_USD && $told >= self::BALANCE_CRITICAL_USD)
                || $alert->last_notified_at->lte(now()->subHours(self::BALANCE_REMINDER_HOURS));
        }

        $cooldown = (int) config('inventory.alerts.cooldown_minutes', 60);

        return $alert->last_notified_at === null || $alert->last_notified_at->lte(now()->subMinutes($cooldown));
    }

    private function resolveByOpenKey(string $openKey, string $note): void
    {
        $alert = InventoryAlert::where('open_key', $openKey)->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])->first();

        if ($alert !== null) {
            $this->resolveOpenAlert($alert, $note);
        }
    }

    private function resolveOpenAlert(InventoryAlert $alert, string $note): void
    {
        DB::transaction(function () use ($alert, $note): void {
            $fresh = InventoryAlert::whereKey($alert->id)->lockForUpdate()->first();

            if ($fresh === null || ! $fresh->status->isActive()) {
                return;
            }

            $before = ['status' => $fresh->status->value];
            $fresh->update([
                'status' => AlertStatus::Resolved,
                'open_key' => null,
                'resolved_at' => now(),
                'resolution_note' => $note,
            ]);
            AdminAuditLog::record('alert.auto_resolved', $fresh, $before, ['status' => AlertStatus::Resolved->value, 'resolution_note' => $note]);
        }, 5);
    }

    private function dispatch(?int $deliveryId): void
    {
        if ($deliveryId !== null) {
            DeliverAlertNotificationJob::dispatch($deliveryId);
        }
    }
}
