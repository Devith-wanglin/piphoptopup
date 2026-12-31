<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Exceptions\AlertNotFoundException;
use App\Exceptions\AlertStateInvalidException;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
use App\Models\NotificationDelivery;
use App\Services\Inventory\SupplierBalanceService;
use App\Support\BusinessDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The alerts for the admin panel. Every acknowledgement and resolution is written to admin_audit_logs.
 */
class AdminAlertService
{
    private const int DEFAULT_PER_PAGE = 20;

    private const array RELATIONS = ['supplier', 'package.game', 'supplierProduct', 'order', 'acknowledger', 'resolver', 'latestDelivery'];

    public function __construct(private readonly SupplierBalanceService $balances) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function list(array $filters): array
    {
        $page = InventoryAlert::query()->with(self::RELATIONS)
            ->when($filters['status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->when($filters['severity'] ?? null, fn (Builder $query, string $severity): Builder => $query->where('severity', $severity))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type): Builder => $query->where('type', $type))
            ->when($filters['supplier'] ?? null, fn (Builder $query, string $code): Builder => $query->whereRelation('supplier', 'code', $code))
            ->when($filters['package_id'] ?? null, fn (Builder $query, int $id): Builder => $query->where('package_id', $id))
            ->when($filters['q'] ?? null, fn (Builder $query, string $text): Builder => $query->where(fn (Builder $any): Builder => $any
                ->whereHas('package', fn (Builder $package): Builder => $package
                    ->where('name', 'like', "%{$text}%")
                    ->orWhere('primary_sku', 'like', "%{$text}%"))
                ->orWhereHas('order', fn (Builder $order): Builder => $order->where('order_number', 'like', "%{$text}%"))))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('detected_at', '>=', BusinessDay::range($date)[0]))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date): Builder => $query->where('detected_at', '<=', BusinessDay::range($date)[1]))
            ->orderByDesc('detected_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), page: (int) ($filters['page'] ?? 1));

        return [
            'data' => array_map(fn (InventoryAlert $alert): array => $this->present($alert), $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    /**
     * @return array{open: int, acknowledged: int, critical_open: int}
     */
    public function summary(): array
    {
        $row = InventoryAlert::toBase()->selectRaw(
            'sum(case when status = ? then 1 else 0 end) as open, sum(case when status = ? then 1 else 0 end) as acknowledged, sum(case when status = ? and severity = ? then 1 else 0 end) as critical_open',
            [AlertStatus::Open->value, AlertStatus::Acknowledged->value, AlertStatus::Open->value, AlertSeverity::Critical->value],
        )->first();

        return [
            'open' => (int) ($row->open ?? 0),
            'acknowledged' => (int) ($row->acknowledged ?? 0),
            'critical_open' => (int) ($row->critical_open ?? 0),
            // Here, because every page of the admin panel asks for this summary.
            'low_balances' => $this->balances->low(),
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AlertNotFoundException
     */
    public function show(int $id): array
    {
        return $this->present($this->find($id), detail: true);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AlertNotFoundException
     * @throws AlertStateInvalidException
     */
    public function acknowledge(int $id, int $adminId): array
    {
        DB::transaction(function () use ($id, $adminId): void {
            $alert = InventoryAlert::whereKey($id)->lockForUpdate()->first() ?? throw new AlertNotFoundException;

            if ($alert->status === AlertStatus::Acknowledged) {
                return;
            }
            if ($alert->status !== AlertStatus::Open) {
                throw new AlertStateInvalidException;
            }

            $before = ['status' => $alert->status->value];
            $alert->update([
                'status' => AlertStatus::Acknowledged,
                'acknowledged_at' => now(),
                'acknowledged_by' => $adminId,
            ]);
            AdminAuditLog::record('alert.acknowledged', $alert, $before, ['status' => AlertStatus::Acknowledged->value]);
        }, 3);

        return $this->show($id);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AlertNotFoundException
     * @throws AlertStateInvalidException
     */
    public function resolve(int $id, int $adminId, string $note): array
    {
        DB::transaction(function () use ($id, $adminId, $note): void {
            $alert = InventoryAlert::whereKey($id)->lockForUpdate()->first() ?? throw new AlertNotFoundException;

            if (! $alert->status->isActive()) {
                throw new AlertStateInvalidException;
            }

            $before = ['status' => $alert->status->value, 'resolution_note' => $alert->resolution_note];
            $alert->update([
                'status' => AlertStatus::Resolved,
                'open_key' => null,
                'resolved_at' => now(),
                'resolved_by' => $adminId,
                'resolution_note' => $note,
            ]);
            AdminAuditLog::record('alert.resolved', $alert, $before, ['status' => AlertStatus::Resolved->value, 'resolution_note' => $note]);
        }, 3);

        return $this->show($id);
    }

    /**
     * @throws AlertNotFoundException
     */
    private function find(int $id): InventoryAlert
    {
        return InventoryAlert::query()->with(self::RELATIONS)->with('deliveries')->find($id) ?? throw new AlertNotFoundException;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(InventoryAlert $alert, bool $detail = false): array
    {
        $data = [
            'id' => $alert->id,
            'type' => $alert->type->value,
            'severity' => $alert->severity->value,
            'status' => $alert->status->value,
            'supplier' => $alert->supplier?->code,
            'package' => $alert->package === null ? null : [
                'id' => $alert->package->id,
                'name' => $alert->package->name,
                'game' => $alert->package->game?->slug,
                'primary_sku' => $alert->package->primary_sku,
            ],
            'supplier_product' => $alert->supplierProduct === null ? null : [
                'id' => $alert->supplierProduct->id,
                'product_code' => $alert->supplierProduct->product_code,
                'is_shared_pool' => $alert->supplierProduct->is_shared_pool,
            ],
            'order' => $alert->order === null ? null : [
                'id' => $alert->order->id,
                'order_number' => $alert->order->order_number,
                'status' => $alert->order->status->value,
            ],
            'context' => $alert->context ?? [],
            'detected_at' => $alert->detected_at->toIso8601ZuluString(),
            'last_seen_at' => $alert->last_seen_at?->toIso8601ZuluString(),
            'acknowledged_at' => $alert->acknowledged_at?->toIso8601ZuluString(),
            'acknowledged_by' => $alert->acknowledger?->name,
            'resolved_at' => $alert->resolved_at?->toIso8601ZuluString(),
            'resolved_by' => $alert->resolver?->name,
            'resolution_note' => $alert->resolution_note,
            'delivery' => $this->delivery($alert->latestDelivery),
        ];

        if ($detail) {
            $data['deliveries'] = $alert->deliveries->sortByDesc('id')->map(fn (NotificationDelivery $delivery): array => [
                'id' => $delivery->id,
                ...$this->delivery($delivery),
                'channel' => $delivery->channel,
                'last_error' => $delivery->last_error,
                'created_at' => $delivery->created_at->toIso8601ZuluString(),
            ])->values()->all();
        }

        return $data;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function delivery(?NotificationDelivery $delivery): ?array
    {
        if ($delivery === null) {
            return null;
        }

        return [
            'status' => $delivery->status->value,
            'attempts' => $delivery->attempts,
            'next_attempt_at' => $delivery->next_attempt_at?->toIso8601ZuluString(),
            'last_attempt_at' => $delivery->last_attempt_at?->toIso8601ZuluString(),
            'delivered_at' => $delivery->delivered_at?->toIso8601ZuluString(),
        ];
    }
}
