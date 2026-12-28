<?php

declare(strict_types=1);

namespace App\Services\ActionCenter;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\OrderStatus;
use App\Exceptions\AlertNotFoundException;
use App\Exceptions\AlertStateInvalidException;
use App\Exceptions\IssueNotFoundException;
use App\Exceptions\IssueStateInvalidException;
use App\Models\AdminAuditLog;
use App\Models\AdminIssueNote;
use App\Models\InventoryAlert;
use App\Models\Order;
use App\Models\User;
use App\Services\Admin\AdminAlertService;
use App\Services\Orders\FulfillmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One operational feed of open alerts and orders that need an admin. Acknowledging or resolving an issue here only
 * changes the issue: it never changes an order, a payment or a supplier delivery.
 */
class ActionCenterService
{
    private const int DEFAULT_PER_PAGE = 20;

    private const array ALERT_RELATIONS = ['supplier', 'package.game', 'supplierProduct', 'order', 'acknowledger', 'resolver'];

    private const array SEVERITY_RANK = ['CRITICAL' => 4, 'HIGH' => 3, 'MEDIUM' => 2, 'LOW' => 1];

    private const string SYSTEM = 'ប្រព័ន្ធ';

    public function __construct(private readonly AdminAlertService $alerts) {}

    /**
     * @return array{active: int, open: int, acknowledged: int, by_severity: array<string, int>, by_item_type: array<string, int>, by_type: array<string, int>}
     */
    public function summary(): array
    {
        $issues = $this->collectIssues('ACTIVE');
        $bySeverity = ['CRITICAL' => 0, 'HIGH' => 0, 'MEDIUM' => 0, 'LOW' => 0];
        $byItemType = ['alert' => 0, 'order' => 0];
        $byType = [];
        $open = 0;
        $acknowledged = 0;

        foreach ($issues as $issue) {
            $bySeverity[$issue['severity']] = ($bySeverity[$issue['severity']] ?? 0) + 1;
            $byItemType[$issue['item_type']] = ($byItemType[$issue['item_type']] ?? 0) + 1;
            $byType[$issue['type']] = ($byType[$issue['type']] ?? 0) + 1;
            $open += $issue['status'] === AlertStatus::Open->value ? 1 : 0;
            $acknowledged += $issue['status'] === AlertStatus::Acknowledged->value ? 1 : 0;
        }

        return [
            'active' => count($issues),
            'open' => $open,
            'acknowledged' => $acknowledged,
            'by_severity' => $bySeverity,
            'by_item_type' => $byItemType,
            'by_type' => $byType,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function list(array $filters): array
    {
        $status = strtoupper((string) ($filters['status'] ?? 'ACTIVE'));
        $issues = $this->collectIssues($status);

        if (! empty($filters['severity'])) {
            $issues = array_values(array_filter($issues, fn (array $issue): bool => $issue['severity'] === $filters['severity']));
        }
        if (! empty($filters['item_type'])) {
            $issues = array_values(array_filter($issues, fn (array $issue): bool => $issue['item_type'] === $filters['item_type']));
        }
        if (! empty($filters['q'])) {
            $text = mb_strtolower(trim((string) $filters['q']));
            $issues = array_values(array_filter($issues, fn (array $issue): bool => $this->matchesSearch($issue, $text)));
        }

        $perPage = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = count($issues);
        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'data' => array_slice($issues, ($page - 1) * $perPage, $perPage),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws IssueNotFoundException
     */
    public function get(string $issue): array
    {
        [$kind, $id] = $this->parse($issue);

        if ($kind === 'alert') {
            $alert = InventoryAlert::query()->with(self::ALERT_RELATIONS)->find($id) ?? throw new IssueNotFoundException;
            $data = $this->presentAlert($alert, $this->alertNoteCount($alert->id));
            $data['timeline'] = $this->alertTimeline($alert);

            return $data;
        }

        $order = Order::with(['package.game'])->find($id) ?? throw new IssueNotFoundException;
        $derived = $this->orderIssueFor($order);

        if ($derived === null || $this->hasActiveAlertForOrder($order->id)) {
            throw new IssueNotFoundException;
        }

        $state = $this->latestOrderState($order->id, $derived['type']);
        $state?->loadMissing('admin');
        $data = $this->presentOrder($order, $derived, $state, $this->orderNoteCount($order->id));
        $data['timeline'] = $this->orderTimeline($order, $derived['type'], $derived['detected_at']);

        return $data;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws IssueNotFoundException
     */
    public function addNote(string $issue, int $adminId, string $body): array
    {
        [$kind, $id] = $this->parse($issue);

        DB::transaction(function () use ($kind, $id, $adminId, $body): void {
            if ($kind === 'alert') {
                $alert = InventoryAlert::whereKey($id)->lockForUpdate()->first() ?? throw new IssueNotFoundException;
                AdminIssueNote::create([
                    'inventory_alert_id' => $alert->id,
                    'admin_id' => $adminId,
                    'action' => AdminIssueNote::NOTE,
                    'body' => $body,
                    'metadata' => ['issue_type' => $alert->type->value],
                ]);
                AdminAuditLog::record('issue.note_added', $alert, [], ['issue_type' => $alert->type->value, 'note' => $body], $adminId);

                return;
            }

            $order = Order::with(['package.game'])->whereKey($id)->lockForUpdate()->first() ?? throw new IssueNotFoundException;
            $derived = $this->orderIssueFor($order);

            if ($derived === null || $this->hasActiveAlertForOrder($order->id)) {
                throw new IssueNotFoundException;
            }

            AdminIssueNote::create([
                'order_id' => $order->id,
                'admin_id' => $adminId,
                'action' => AdminIssueNote::NOTE,
                'body' => $body,
                'metadata' => ['issue_type' => $derived['type']],
            ]);
            AdminAuditLog::record('issue.note_added', $order, [], ['issue_type' => $derived['type'], 'note' => $body], $adminId);
        }, 3);

        return $this->get($issue);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws IssueNotFoundException
     * @throws IssueStateInvalidException
     */
    public function acknowledge(string $issue, int $adminId): array
    {
        [$kind, $id] = $this->parse($issue);

        if ($kind === 'alert') {
            try {
                $this->alerts->acknowledge($id, $adminId);
            } catch (AlertNotFoundException) {
                throw new IssueNotFoundException;
            } catch (AlertStateInvalidException) {
                throw new IssueStateInvalidException;
            }

            return $this->get($issue);
        }

        DB::transaction(function () use ($id, $adminId): void {
            $order = Order::with(['package.game'])->whereKey($id)->lockForUpdate()->first() ?? throw new IssueNotFoundException;
            $derived = $this->orderIssueFor($order);

            if ($derived === null || $this->hasActiveAlertForOrder($order->id)) {
                throw new IssueNotFoundException;
            }

            $status = $this->orderIssueStatus($this->latestOrderState($order->id, $derived['type']));

            if ($status === AlertStatus::Acknowledged->value) {
                return;
            }
            if ($status !== AlertStatus::Open->value) {
                throw new IssueStateInvalidException;
            }

            AdminIssueNote::create([
                'order_id' => $order->id,
                'admin_id' => $adminId,
                'action' => AdminIssueNote::ACKNOWLEDGED,
                'metadata' => ['issue_type' => $derived['type'], 'previous_status' => AlertStatus::Open->value, 'new_status' => AlertStatus::Acknowledged->value],
            ]);
            AdminAuditLog::record(
                'issue.acknowledged',
                $order,
                ['issue_type' => $derived['type'], 'status' => AlertStatus::Open->value],
                ['issue_type' => $derived['type'], 'status' => AlertStatus::Acknowledged->value],
                $adminId,
            );
        }, 3);

        return $this->get($issue);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws IssueNotFoundException
     * @throws IssueStateInvalidException
     */
    public function resolve(string $issue, int $adminId, string $note): array
    {
        [$kind, $id] = $this->parse($issue);

        if ($kind === 'alert') {
            try {
                $this->alerts->resolve($id, $adminId, $note);
            } catch (AlertNotFoundException) {
                throw new IssueNotFoundException;
            } catch (AlertStateInvalidException) {
                throw new IssueStateInvalidException;
            }

            return $this->get($issue);
        }

        DB::transaction(function () use ($id, $adminId, $note): void {
            $order = Order::with(['package.game'])->whereKey($id)->lockForUpdate()->first() ?? throw new IssueNotFoundException;
            $derived = $this->orderIssueFor($order);

            if ($derived === null || $this->hasActiveAlertForOrder($order->id)) {
                throw new IssueNotFoundException;
            }

            $status = $this->orderIssueStatus($this->latestOrderState($order->id, $derived['type']));

            if (! in_array($status, [AlertStatus::Open->value, AlertStatus::Acknowledged->value], true)) {
                throw new IssueStateInvalidException;
            }

            AdminIssueNote::create([
                'order_id' => $order->id,
                'admin_id' => $adminId,
                'action' => AdminIssueNote::RESOLVED,
                'body' => $note,
                'metadata' => ['issue_type' => $derived['type'], 'previous_status' => $status, 'new_status' => AlertStatus::Resolved->value],
            ]);
            AdminAuditLog::record(
                'issue.resolved',
                $order,
                ['issue_type' => $derived['type'], 'status' => $status],
                ['issue_type' => $derived['type'], 'status' => AlertStatus::Resolved->value, 'note' => $note],
                $adminId,
            );
        }, 3);

        return $this->get($issue);
    }

    /**
     * @return array{0: string, 1: int}
     *
     * @throws IssueNotFoundException
     */
    private function parse(string $issue): array
    {
        if (preg_match('/^(alert|order)-(\d+)$/D', $issue, $match) !== 1) {
            throw new IssueNotFoundException;
        }

        return [$match[1], (int) $match[2]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectIssues(string $status): array
    {
        $alertStatuses = match ($status) {
            'ACTIVE' => [AlertStatus::Open, AlertStatus::Acknowledged],
            'OPEN' => [AlertStatus::Open],
            'ACKNOWLEDGED' => [AlertStatus::Acknowledged],
            'RESOLVED' => [AlertStatus::Resolved],
            'SUPPRESSED' => [AlertStatus::Suppressed],
            'ALL' => null,
            default => [],
        };

        if ($alertStatuses === []) {
            return [];
        }

        $cutoff = now()->subMinutes((int) config('inventory.alerts.stuck_order_minutes', 25));
        $alertQuery = InventoryAlert::query()->with(self::ALERT_RELATIONS);
        if ($alertStatuses !== null) {
            $alertQuery->whereIn('status', array_map(fn (AlertStatus $s): string => $s->value, $alertStatuses));
        }
        $alerts = $alertQuery->orderBy('id')->get();

        $activeAlertOrderIds = InventoryAlert::whereIn('status', [AlertStatus::Open->value, AlertStatus::Acknowledged->value])
            ->whereNotNull('order_id')
            ->pluck('order_id')
            ->all();
        $orders = Order::with(['package.game'])
            ->when($activeAlertOrderIds !== [], fn ($query) => $query->whereNotIn('id', $activeAlertOrderIds))
            ->where(function ($query) use ($cutoff): void {
                $query->where('status', OrderStatus::ManualReview->value)
                    ->orWhere('payment_mismatch_flag', true)
                    ->orWhere(function ($paid) use ($cutoff): void {
                        $paid->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Processing->value])
                            ->whereNotNull('paid_at')
                            ->where('paid_at', '<=', $cutoff);
                    });
            })
            ->orderBy('id')
            ->get();

        $orderIds = $orders->modelKeys();
        $alertIds = $alerts->modelKeys();
        $stateRows = AdminIssueNote::with('admin')
            ->whereIn('order_id', $orderIds)
            ->whereIn('action', [AdminIssueNote::ACKNOWLEDGED, AdminIssueNote::RESOLVED])
            ->orderBy('id')
            ->get();
        $states = [];
        foreach ($stateRows as $row) {
            $type = $row->metadata['issue_type'] ?? null;
            if (is_string($type)) {
                $states["{$row->order_id}|{$type}"] = $row;
            }
        }
        $orderNoteCounts = AdminIssueNote::where('action', AdminIssueNote::NOTE)
            ->whereIn('order_id', $orderIds)
            ->selectRaw('order_id, count(*) as total')
            ->groupBy('order_id')
            ->pluck('total', 'order_id');
        $alertNoteCounts = AdminIssueNote::where('action', AdminIssueNote::NOTE)
            ->whereIn('inventory_alert_id', $alertIds)
            ->selectRaw('inventory_alert_id, count(*) as total')
            ->groupBy('inventory_alert_id')
            ->pluck('total', 'inventory_alert_id');

        $issues = [];
        foreach ($alerts as $alert) {
            $issue = $this->presentAlert($alert, (int) ($alertNoteCounts[$alert->id] ?? 0));
            if ($this->matchesStatus($issue['status'], $status)) {
                $issues[] = $issue;
            }
        }
        foreach ($orders as $order) {
            $derived = $this->orderIssueFor($order);
            if ($derived === null) {
                continue;
            }
            $state = $states["{$order->id}|{$derived['type']}"] ?? null;
            $issue = $this->presentOrder($order, $derived, $state, (int) ($orderNoteCounts[$order->id] ?? 0));
            if ($this->matchesStatus($issue['status'], $status)) {
                $issues[] = $issue;
            }
        }

        usort($issues, function (array $a, array $b): int {
            $rank = (self::SEVERITY_RANK[$b['severity']] ?? 0) <=> (self::SEVERITY_RANK[$a['severity']] ?? 0);
            if ($rank !== 0) {
                return $rank;
            }

            $time = strtotime($a['detected_at']) <=> strtotime($b['detected_at']);

            return $time !== 0 ? $time : strcmp($a['id'], $b['id']);
        });

        return $issues;
    }

    private function matchesStatus(string $issueStatus, string $filter): bool
    {
        return match ($filter) {
            'ACTIVE' => in_array($issueStatus, [AlertStatus::Open->value, AlertStatus::Acknowledged->value], true),
            'ALL' => true,
            default => $issueStatus === $filter,
        };
    }

    /**
     * @param  array<string, mixed>  $issue
     */
    private function matchesSearch(array $issue, string $text): bool
    {
        $parts = [
            $issue['id'], $issue['type'], $issue['title'], $issue['description'], $issue['supplier'] ?? '',
            $issue['package']['name'] ?? '', $issue['package']['primary_sku'] ?? '',
            $issue['supplier_product']['product_code'] ?? '', $issue['order']['order_number'] ?? '',
        ];

        foreach ($parts as $part) {
            if (mb_stripos((string) $part, $text) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{type: string, severity: AlertSeverity, detected_at: Carbon}
     */
    private function orderIssueFor(Order $order): ?array
    {
        if ($order->payment_mismatch_flag) {
            return ['type' => 'order_payment_mismatch', 'severity' => AlertSeverity::High, 'detected_at' => $order->updated_at];
        }

        if ($order->status === OrderStatus::ManualReview) {
            $isUnclear = $order->failure_reason === FulfillmentService::REASON_DELIVERY_UNCLEAR;

            return [
                'type' => 'order_manual_review',
                'severity' => $isUnclear ? AlertSeverity::Critical : AlertSeverity::High,
                'detected_at' => $order->updated_at,
            ];
        }

        $minutes = (int) config('inventory.alerts.stuck_order_minutes', 25);

        if (in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true)
            && $order->paid_at !== null
            && $order->paid_at->lte(now()->subMinutes($minutes))) {
            return ['type' => 'order_unresolved_delivery', 'severity' => AlertSeverity::Critical, 'detected_at' => $order->paid_at];
        }

        return null;
    }

    private function hasActiveAlertForOrder(int $orderId): bool
    {
        return InventoryAlert::where('order_id', $orderId)
            ->whereIn('status', [AlertStatus::Open->value, AlertStatus::Acknowledged->value])
            ->exists();
    }

    private function latestOrderState(int $orderId, string $type): ?AdminIssueNote
    {
        return AdminIssueNote::with('admin')
            ->where('order_id', $orderId)
            ->whereIn('action', [AdminIssueNote::ACKNOWLEDGED, AdminIssueNote::RESOLVED])
            ->orderByDesc('id')
            ->get()
            ->first(fn (AdminIssueNote $note): bool => ($note->metadata['issue_type'] ?? null) === $type);
    }

    private function orderIssueStatus(?AdminIssueNote $state): string
    {
        return match ($state?->action) {
            AdminIssueNote::ACKNOWLEDGED => AlertStatus::Acknowledged->value,
            AdminIssueNote::RESOLVED => AlertStatus::Resolved->value,
            default => AlertStatus::Open->value,
        };
    }

    private function alertNoteCount(int $alertId): int
    {
        return AdminIssueNote::where('inventory_alert_id', $alertId)->where('action', AdminIssueNote::NOTE)->count();
    }

    private function orderNoteCount(int $orderId): int
    {
        return AdminIssueNote::where('order_id', $orderId)->where('action', AdminIssueNote::NOTE)->count();
    }

    /**
     * @param  array{type: string, severity: AlertSeverity, detected_at: Carbon}  $derived
     * @return array<string, mixed>
     */
    private function presentOrder(Order $order, array $derived, ?AdminIssueNote $state, int $notesCount): array
    {
        $text = ActionCenterText::order($order, $derived['type']);
        $status = $this->orderIssueStatus($state);
        $isResolved = $state?->action === AdminIssueNote::RESOLVED;
        $isAcknowledged = $state?->action === AdminIssueNote::ACKNOWLEDGED;
        $package = $order->package;
        $supplier = $order->fulfillment_supplier ?: $order->boundSupplier();

        return [
            'id' => "order-{$order->id}",
            'item_type' => 'order',
            'type' => $derived['type'],
            'severity' => $derived['severity']->value,
            'status' => $status,
            'title' => $text['title'],
            'description' => $text['description'],
            'next_step' => $text['next_step'],
            'detected_at' => $derived['detected_at']->toIso8601ZuluString(),
            'age_minutes' => max(0, (int) $derived['detected_at']->diffInMinutes(now())),
            'supplier' => $supplier,
            'package' => $package === null ? null : [
                'id' => $package->id,
                'name' => $package->name,
                'game' => $package->game?->slug,
                'primary_sku' => $package->primary_sku,
            ],
            'supplier_product' => null,
            'order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status->value,
            ],
            'context' => [
                'order_number' => $order->order_number,
                'order_status' => $order->status->value,
                'failure_reason' => $order->failure_reason,
                'payment_mismatch_flag' => $order->payment_mismatch_flag,
                'paid_at' => $order->paid_at?->toIso8601ZuluString(),
                'fulfillment_supplier' => $supplier,
            ],
            'acknowledged_at' => $isAcknowledged ? $state->created_at->toIso8601ZuluString() : null,
            'acknowledged_by' => $isAcknowledged ? $state?->admin?->name : null,
            'resolved_at' => $isResolved ? $state->created_at->toIso8601ZuluString() : null,
            'resolved_by' => $isResolved ? $state?->admin?->name : null,
            'resolution_note' => $isResolved ? $state->body : null,
            'notes_count' => $notesCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentAlert(InventoryAlert $alert, int $notesCount): array
    {
        $text = ActionCenterText::alert($alert);
        $package = $alert->package;

        return [
            'id' => "alert-{$alert->id}",
            'item_type' => 'alert',
            'type' => $alert->type->value,
            'severity' => $alert->severity->value,
            'status' => $alert->status->value,
            'title' => $text['title'],
            'description' => $text['description'],
            'next_step' => $text['next_step'],
            'detected_at' => $alert->detected_at->toIso8601ZuluString(),
            'age_minutes' => max(0, (int) $alert->detected_at->diffInMinutes(now())),
            'supplier' => $alert->supplier?->code,
            'package' => $package === null ? null : [
                'id' => $package->id,
                'name' => $package->name,
                'game' => $package->game?->slug,
                'primary_sku' => $package->primary_sku,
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
            'acknowledged_at' => $alert->acknowledged_at?->toIso8601ZuluString(),
            'acknowledged_by' => $alert->acknowledger?->name,
            'resolved_at' => $alert->resolved_at?->toIso8601ZuluString(),
            'resolved_by' => $alert->resolver?->name,
            'resolution_note' => $alert->resolution_note,
            'notes_count' => $notesCount,
        ];
    }

    /**
     * @return list<array{id: string, kind: string, actor: string, body: string|null, created_at: string}>
     */
    private function alertTimeline(InventoryAlert $alert): array
    {
        $entries = [$this->entry("opened-{$alert->id}", 'opened', self::SYSTEM, null, $alert->detected_at)];
        $logs = AdminAuditLog::where('subject_type', 'inventory_alerts')
            ->where('subject_id', $alert->id)
            ->whereIn('action', ['alert.acknowledged', 'alert.resolved', 'alert.auto_resolved'])
            ->orderBy('id')
            ->get();
        $names = $this->adminNames($logs->pluck('admin_id')->filter()->unique()->all());

        foreach ($logs as $log) {
            $kind = match ($log->action) {
                'alert.acknowledged' => 'acknowledged',
                'alert.auto_resolved' => 'auto_resolved',
                default => 'resolved',
            };
            $body = in_array($kind, ['resolved', 'auto_resolved'], true)
                ? ($log->changes['after']['resolution_note'] ?? $alert->resolution_note)
                : null;
            $actor = ($log->admin_id !== null && isset($names[$log->admin_id])) ? $names[$log->admin_id] : self::SYSTEM;
            $entries[] = $this->entry("audit-{$log->id}", $kind, $actor, $body, $log->created_at);
        }

        $notes = AdminIssueNote::with('admin')
            ->where('inventory_alert_id', $alert->id)
            ->where('action', AdminIssueNote::NOTE)
            ->orderBy('id')
            ->get();
        foreach ($notes as $note) {
            $entries[] = $this->entry("note-{$note->id}", 'note', $note->admin?->name ?? self::SYSTEM, $note->body, $note->created_at);
        }

        return $this->sortedTimeline($entries);
    }

    /**
     * @return list<array{id: string, kind: string, actor: string, body: string|null, created_at: string}>
     */
    private function orderTimeline(Order $order, string $type, Carbon $detectedAt): array
    {
        $entries = [$this->entry("opened-{$order->id}", 'opened', self::SYSTEM, null, $detectedAt)];
        $logs = AdminAuditLog::where('subject_type', 'orders')
            ->where('subject_id', $order->id)
            ->whereIn('action', ['issue.acknowledged', 'issue.resolved'])
            ->orderBy('id')
            ->get()
            ->filter(fn (AdminAuditLog $log): bool => ($log->changes['after']['issue_type'] ?? null) === $type);
        $names = $this->adminNames($logs->pluck('admin_id')->filter()->unique()->all());

        foreach ($logs as $log) {
            $kind = $log->action === 'issue.acknowledged' ? 'acknowledged' : 'resolved';
            $body = $kind === 'resolved' ? ($log->changes['after']['note'] ?? null) : null;
            $actor = ($log->admin_id !== null && isset($names[$log->admin_id])) ? $names[$log->admin_id] : self::SYSTEM;
            $entries[] = $this->entry("audit-{$log->id}", $kind, $actor, $body, $log->created_at);
        }

        $notes = AdminIssueNote::with('admin')
            ->where('order_id', $order->id)
            ->where('action', AdminIssueNote::NOTE)
            ->orderBy('id')
            ->get();
        foreach ($notes as $note) {
            $entries[] = $this->entry("note-{$note->id}", 'note', $note->admin?->name ?? self::SYSTEM, $note->body, $note->created_at);
        }

        return $this->sortedTimeline($entries);
    }

    /**
     * @return array{id: string, kind: string, actor: string, body: string|null, created_at: string}
     */
    private function entry(string $id, string $kind, string $actor, ?string $body, Carbon $createdAt): array
    {
        return [
            'id' => $id,
            'kind' => $kind,
            'actor' => $actor,
            'body' => $body,
            'created_at' => $createdAt->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  list<array{id: string, kind: string, actor: string, body: string|null, created_at: string}>  $entries
     * @return list<array{id: string, kind: string, actor: string, body: string|null, created_at: string}>
     */
    private function sortedTimeline(array $entries): array
    {
        $kindRank = ['opened' => 0, 'note' => 1, 'acknowledged' => 2, 'auto_resolved' => 3, 'resolved' => 4];

        usort($entries, function (array $a, array $b) use ($kindRank): int {
            return strtotime($a['created_at']) <=> strtotime($b['created_at'])
                ?: ($kindRank[$a['kind']] ?? 9) <=> ($kindRank[$b['kind']] ?? 9)
                ?: strcmp($a['id'], $b['id']);
        });

        return $entries;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function adminNames(array $ids): array
    {
        return $ids === [] ? [] : User::whereIn('id', $ids)->pluck('name', 'id')->all();
    }
}
