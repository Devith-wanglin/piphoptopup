<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Orders\OrderProfitService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class DailyReportService
{
    public function __construct(private readonly OrderProfitService $profits) {}

    /**
     * Completed orders count on the day they were completed, the other two states on the day the order was created.
     * A day runs from 00:00 to 23:59 UTC. The exact rules are in API-CONTRACT.md, Section 5.7.
     *
     * @return array<string, mixed>
     */
    public function forDate(string $date): array
    {
        $day = CarbonImmutable::parse($date, 'UTC');
        $range = [$day->startOfDay(), $day->endOfDay()];

        $completed = Order::with(['game', 'package'])
            ->where('status', OrderStatus::Completed)
            ->whereBetween('completed_at', $range)
            ->get(['id', 'game_id', 'package_id', 'amount_usd', 'cost_price_snapshot']);
        $totals = $this->totals($completed);
        $byGame = $completed
            ->groupBy(fn (Order $order): string => $order->game->slug)
            ->map(fn (Collection $orders): array => Arr::except($this->totals($orders), 'cost_usd'));

        return [
            'date' => $date,
            'currency' => 'USD',
            'orders_completed' => $totals['orders'],
            'orders_manual_review' => $this->countCreated(OrderStatus::ManualReview, $range),
            'orders_failed' => $this->countCreated(OrderStatus::Failed, $range),
            'revenue_usd' => $totals['revenue_usd'],
            'cost_usd' => $totals['cost_usd'],
            'profit_usd' => $totals['profit_usd'],
            // An empty PHP array would become [] in JSON, but clients expect an object.
            'by_game' => (object) $byGame->all(),
        ];
    }

    /**
     * Adds decimal strings with bcmath, because sums of floats can be wrong by a cent.
     *
     * @param  Collection<int, Order>  $orders
     * @return array{orders: int, revenue_usd: string, cost_usd: string, profit_usd: string}
     */
    private function totals(Collection $orders): array
    {
        $revenue = $orders->reduce(fn (string $sum, Order $order): string => bcadd($sum, $order->amount_usd, 2), '0.00');
        $cost = $orders->reduce(fn (string $sum, Order $order): string => bcadd($sum, $this->profits->cost($order), 2), '0.00');

        return [
            'orders' => $orders->count(),
            'revenue_usd' => $revenue,
            'cost_usd' => $cost,
            'profit_usd' => bcsub($revenue, $cost, 2),
        ];
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}  $range
     */
    private function countCreated(OrderStatus $status, array $range): int
    {
        return Order::where('status', $status)->whereBetween('created_at', $range)->count();
    }
}
