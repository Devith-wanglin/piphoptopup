<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\NotificationRateLimitedException;
use App\Models\Order;
use App\Services\Notification\TelegramService;
use App\Services\Orders\FulfillmentService;
use App\Services\Payment\BakongService;
use App\Services\Suppliers\GameCoreService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class SendOrderTelegramNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 5;

    /**
     * Waiting for Telegram or for the other message counts as a try too, so this is the number of waits and of exceptions
     * together.
     */
    public int $tries = 25;

    /**
     * The Telegram driver may need 32 seconds, like in NotifyAdminJob.
     */
    public int $timeout = 40;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(
        public Order $order,
        public OrderNotification $notification,
    ) {
        $this->onQueue('default');
    }

    /**
     * The lock lasts longer than $timeout, but not as long as retry_after of the queue. So when a worker is killed, the
     * lock is gone before another worker gets the job.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->order->id))->releaseAfter(5)->expireAfter(60)];
    }

    public function handle(TelegramService $telegram): void
    {
        // The order in the job was loaded before the lock, so it can be older than the last message.
        $order = Order::with(['game', 'package'])->whereKey($this->order->id)->firstOrFail();
        $column = $this->notification->value;

        if ($order->{$column} !== null) {
            return;
        }

        try {
            $telegram->send($this->text($order), isHtml: true);
        } catch (NotificationRateLimitedException $e) {
            $this->release($e->retryAfter);

            return;
        }

        // When the result has changed since we read it, the column stays empty for the job of the new result.
        Order::whereKey($order->id)
            ->whereNull($column)
            ->when($this->notification === OrderNotification::Delivery, fn (Builder $query): Builder => $query
                ->where('status', $order->status)
                ->where('failure_reason', $order->failure_reason))
            ->update([$column => now()]);
    }

    private function text(Order $order): string
    {
        $details = [
            'Order' => $order->order_number,
            'Package' => "{$order->game->name} - {$order->package->name}",
            'Player' => $order->player_name,
            'Player ID' => $order->player_id,
            'Zone' => $order->zone_id,
        ];
        // The name of the company, because the admin looks for the order there.
        $supplier = $order->fulfillment_supplier === GameCoreService::SUPPLIER ? GameCoreService::NAME : $order->fulfillment_supplier;
        $amount = "{$order->amount_usd} USD / ".number_format($order->amount_khr).' KHR';

        if ($this->notification === OrderNotification::Payment) {
            $transaction = $order->transactions()->firstWhere('external_ref', $order->order_number);

            return $this->format('💵', 'PAID', [
                ...$details,
                'Amount' => $amount,
                'Gateway' => match ($order->payment_method) {
                    PaymentMethod::AbaKhqr->value => 'ABA Pay (PayWay)',
                    BakongService::ANAJAKPAY => 'AnajakPay',
                    default => 'Bakong KHQR',
                },
                'Payment ref' => $transaction?->raw_payload['transaction_hash'] ?? null,
                'Bakong MD5' => $transaction?->md5_hash,
            ]);
        }

        if ($order->status === OrderStatus::Completed) {
            return $this->format('✅', 'DELIVERED', [
                ...$details,
                'Supplier' => $supplier,
                'Supplier ref' => $order->fulfillment_ref,
            ]);
        }

        $isUnclear = $order->failure_reason === FulfillmentService::REASON_DELIVERY_UNCLEAR;
        $attempts = $order->fulfillmentAttempts()->where('status', FulfillmentAttemptStatus::Failed);

        return $this->format($isUnclear ? '⚠️' : '❌', $isUnclear ? 'DELIVERY UNCLEAR' : 'FAILED', [
            ...$details,
            'Amount' => $amount,
            'Supplier' => $supplier,
            // A supplier that has refused the order does not have it, but our reference stays in the order.
            'Supplier ref' => $order->fulfillment_supplier === null ? null : ($order->fulfillment_ref ?? $order->fulfillment_request_ref),
            'Status' => $order->status->value,
            'Reason' => $order->failure_reason,
            'Error' => $attempts->latest('id')->value('error_message'),
        ], match (true) {
            $isUnclear => AdminAlert::DeliveryUnclear,
            $order->fulfillment_supplier !== null => AdminAlert::DeliveryFailed,
            default => AdminAlert::ManualReview,
        });
    }

    /**
     * Every value must go through this method. <code> also keeps Telegram from turning a player name into a link.
     *
     * @param  array<string, string|null>  $values
     */
    private function format(string $icon, string $event, array $values, ?AdminAlert $alert = null): string
    {
        $lines = ['<b>'.e("{$icon} [".config('app.name')."] {$event}").'</b>'];

        if ($alert !== null) {
            $lines[] = e($alert->title());
        }

        foreach ($values as $label => $value) {
            if ($value !== null && $value !== '') {
                $lines[] = "{$label}: <code>".e($value).'</code>';
            }
        }

        return implode("\n", $lines);
    }
}
