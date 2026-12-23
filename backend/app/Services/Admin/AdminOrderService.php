<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\OrderStatus;
use App\Exceptions\InvalidStatusTransitionException;
use App\Exceptions\OrderNotFoundException;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\Orders\OrderProfitService;
use App\Support\BusinessDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdminOrderService
{
    private const int DEFAULT_PER_PAGE = 20;

    public function __construct(private readonly OrderProfitService $profits) {}

    /**
     * List orders, newest first. `from` and `to` are days in Cambodia and compare with created_at.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function list(array $filters): array
    {
        $page = Order::with(['game', 'package'])
            ->when($filters['status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->when($filters['game'] ?? null, fn (Builder $query, string $slug): Builder => $query->whereRelation('game', 'slug', $slug))
            ->when($filters['order_number'] ?? null, fn (Builder $query, string $number): Builder => $query->where('order_number', $number))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('created_at', '>=', BusinessDay::range($date)[0]))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date): Builder => $query->where('created_at', '<=', BusinessDay::range($date)[1]))
            ->orderByDesc('id')
            ->paginate(
                perPage: (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE),
                page: (int) ($filters['page'] ?? 1),
            );

        return [
            'data' => array_map($this->summary(...), $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws OrderNotFoundException
     */
    public function get(string $id): array
    {
        $order = Order::with(['game', 'package', 'transactions'])->whereKey($id)->first()
            ?? throw new OrderNotFoundException;

        return [
            ...$this->summary($order),
            'failure_reason' => $order->failure_reason,
            'payment_mismatch_notes' => $order->payment_mismatch_notes,
            'payment_method' => $order->payment_method,
            'expires_at' => $order->expires_at?->toIso8601ZuluString(),
            'paid_at' => $order->paid_at?->toIso8601ZuluString(),
            'updated_at' => $order->updated_at->toIso8601ZuluString(),
            'transactions' => $order->transactions->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'gateway' => $transaction->gateway,
                'external_ref' => $transaction->external_ref,
                'md5_hash' => $transaction->md5_hash,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
                'status' => $transaction->status->value,
                'raw_payload' => $transaction->raw_payload,
                'created_at' => $transaction->created_at->toIso8601ZuluString(),
            ])->all(),
        ];
    }

    /**
     * Settle an order by hand. The lock makes a second click, a second admin and a late payment wait,
     * and they then see the new status.
     *
     * @return array{order_number: string, status: string, updated_at: string}
     *
     * @throws OrderNotFoundException
     * @throws InvalidStatusTransitionException
     */
    public function updateStatus(string $id, OrderStatus $status, ?string $note, int $adminId): array
    {
        $order = DB::transaction(function () use ($id, $status): Order {
            $order = Order::whereKey($id)->lockForUpdate()->first() ?? throw new OrderNotFoundException;

            if ($order->status !== OrderStatus::ManualReview
                || ! in_array($status, [OrderStatus::Completed, OrderStatus::Failed], true)) {
                throw new InvalidStatusTransitionException($order->status, $status);
            }

            $order->update([
                'status' => $status,
                'completed_at' => $status === OrderStatus::Completed ? now() : null,
            ]);

            return $order;
        });

        // The log is the only record of who settled the order and why.
        Log::info('admin.order.status_changed', [
            'order_number' => $order->order_number,
            'from' => OrderStatus::ManualReview->value,
            'to' => $status->value,
            'note' => $note,
            'admin_id' => $adminId,
        ]);

        return [
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'updated_at' => $order->updated_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Order $order): array
    {
        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'game' => $order->game->slug,
            'package_name' => $order->package->name,
            'player_id' => $order->player_id,
            'zone_id' => $order->zone_id,
            'player_name' => $order->player_name,
            'amount_usd' => $order->amount_usd,
            'amount_khr' => $order->amount_khr,
            'cost_usd' => $this->profits->cost($order),
            'profit_usd' => $this->profits->profit($order),
            'supplier_ref' => $order->supplier_ref,
            'payment_mismatch_flag' => $order->payment_mismatch_flag,
            'created_at' => $order->created_at->toIso8601ZuluString(),
            'completed_at' => $order->completed_at?->toIso8601ZuluString(),
        ];
    }
}
