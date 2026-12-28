<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Enums\DeliveryStatus;
use App\Jobs\DeliverAlertNotificationJob;
use App\Models\InventoryAlert;
use App\Models\NotificationDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The deliveries of alerts to Telegram. A row is written with its alert in one transaction. A job sends it, and the
 * one-minute sweep queues every row that is due again, so a dead worker or a Telegram outage loses nothing.
 */
class AlertOutbox
{
    public const string CHANNEL = 'telegram';

    /**
     * Must be written inside the transaction of its alert.
     */
    public function enqueue(InventoryAlert $alert): NotificationDelivery
    {
        return $alert->deliveries()->create([
            'channel' => self::CHANNEL,
            'status' => DeliveryStatus::Pending,
            'attempts' => 0,
            'next_attempt_at' => now(),
        ]);
    }

    /**
     * For the scheduler, once per minute. Every due row waits at least a minute before the next sweep, so that a row
     * whose job is still in the queue is not queued again and again.
     */
    public function queueDue(): int
    {
        $now = now();
        $leasedUntil = $now->copy()->addMinute();

        $ids = DB::transaction(function () use ($now, $leasedUntil): array {
            $ids = NotificationDelivery::whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Failed])
                ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
                ->orderBy('id')
                ->limit(100)
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($ids !== []) {
                NotificationDelivery::whereKey($ids)->update(['next_attempt_at' => $leasedUntil]);
            }

            return $ids;
        });

        foreach ($ids as $id) {
            DeliverAlertNotificationJob::dispatch($id);
        }

        return count($ids);
    }

    public function markDelivered(NotificationDelivery $delivery): void
    {
        NotificationDelivery::whereKey($delivery->id)->update([
            'status' => DeliveryStatus::Delivered,
            'attempts' => $delivery->attempts + 1,
            'last_attempt_at' => now(),
            'delivered_at' => now(),
            'next_attempt_at' => null,
            'last_error' => null,
        ]);
    }

    public function markFailed(NotificationDelivery $delivery, Throwable $error, ?int $retryAfterSeconds = null): void
    {
        $attempts = $delivery->attempts + 1;
        $waitMinutes = $retryAfterSeconds !== null
            ? null
            : min(
                (int) config('inventory.alerts.retry_max_minutes', 60),
                (int) config('inventory.alerts.retry_base_minutes', 1) * 2 ** min($attempts - 1, 10),
            );

        NotificationDelivery::whereKey($delivery->id)->update([
            'status' => DeliveryStatus::Failed,
            'attempts' => $attempts,
            'last_attempt_at' => now(),
            'next_attempt_at' => $retryAfterSeconds !== null ? now()->addSeconds($retryAfterSeconds) : now()->addMinutes($waitMinutes),
            'last_error' => self::safe($error->getMessage()),
        ]);
    }

    /**
     * A key or a token must never reach this table or a log.
     */
    public static function safe(string $text): string
    {
        $token = (string) config('services.telegram.bot_token');

        if ($token !== '') {
            $text = str_replace($token, '***', $text);
        }

        return Str::limit($text, 480);
    }
}
