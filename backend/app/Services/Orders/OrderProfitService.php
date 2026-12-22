<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\Order;

/**
 * The only place that decides what an order cost. The admin order pages and the daily report both use it.
 */
class OrderProfitService
{
    /**
     * The cost at the time of the order, so that a later price change never changes the profit of old orders.
     * Orders without a snapshot use the current cost of their package.
     */
    public function cost(Order $order): string
    {
        return $order->cost_price_snapshot ?? $order->package->cost_price;
    }

    public function profit(Order $order): string
    {
        return bcsub($order->amount_usd, $this->cost($order), 2);
    }
}
