<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Queues an alert about an order that the admin must get. When this returns, the queue has accepted the alert, now or
 * before. When it throws, nobody knows that, so a webhook must not answer with 2xx.
 *
 * - Reserved: the row lock of the order, only while the job is queued. It ends with the process, so a crash leaves nothing.
 * - Queued: the key in the cache. It only stops repeats. When it is lost, the alert is queued again.
 *
 * Whether Telegram has got the message is not known here, see `failed_jobs`.
 */
class AlertQueue
{
    /**
     * The message that an order has failed or waits for an admin. It cannot be switched off, because nothing else tells the
     * admin about this order. Every recorded failure gets one message.
     *
     * @param  string  ...$otherKeys  alerts that have already told the admin the same
     */
    public function failure(Order $order, string ...$otherKeys): void
    {
        if (! in_array($order->status, [OrderStatus::Failed, OrderStatus::ManualReview], true)
            || $order->telegram_fulfillment_notified_at !== null) {
            return;
        }

        $attempt = $order->fulfillmentAttempts()->where('status', FulfillmentAttemptStatus::Failed)->max('id');
        $this->once(
            $order,
            "supplier.delivery_failed.{$order->id}.{$attempt}",
            new SendOrderTelegramNotificationJob($order, OrderNotification::Delivery),
            ...$otherKeys,
        );
    }

    public function once(Order $order, string $key, ShouldQueue $job, string ...$otherKeys): void
    {
        DB::transaction(function () use ($order, $key, $job, $otherKeys): void {
            Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            // A cache that does not answer must not silence the alert.
            foreach ([$key, ...$otherKeys] as $known) {
                if (rescue(fn (): mixed => Cache::get($known)) !== null) {
                    return;
                }
            }

            Bus::dispatch($job);
            rescue(fn (): bool => Cache::put($key, true, now()->addDay()));
        });
    }
}
