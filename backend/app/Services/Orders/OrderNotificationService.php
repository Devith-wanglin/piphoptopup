<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderNotification;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Queues the messages to the admin about an order. A problem with the queue is only logged, and nothing is queued before
 * the commit. So a message can never undo a payment or a delivery, and there is none about a payment that was undone.
 */
class OrderNotificationService
{
    public function paid(Order $order): void
    {
        if (config('services.telegram.order_alerts')) {
            $this->queue($order, OrderNotification::Payment);
        }
    }

    public function delivered(Order $order): void
    {
        if (config('services.telegram.order_alerts')) {
            $this->queue($order, OrderNotification::Delivery);
        }
    }

    /**
     * Cannot be switched off, because nothing else tells the admin about this order.
     */
    public function deliveryFailed(Order $order): void
    {
        $this->queue($order, OrderNotification::Delivery);
    }

    private function queue(Order $order, OrderNotification $notification): void
    {
        DB::afterCommit(function () use ($order, $notification): void {
            // dispatch() returns an object that queues the job when it is destroyed. So rescue() must not return it.
            rescue(function () use ($order, $notification): void {
                SendOrderTelegramNotificationJob::dispatch($order, $notification);
            });
        });
    }
}
