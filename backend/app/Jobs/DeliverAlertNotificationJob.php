<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DeliveryStatus;
use App\Exceptions\NotificationRateLimitedException;
use App\Models\NotificationDelivery;
use App\Services\Alerts\AlertMessage;
use App\Services\Alerts\AlertOutbox;
use App\Services\Notification\TelegramService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends the Telegram message of one alert delivery. A failure is written to the delivery row, and the one-minute sweep
 * queues it again, so the job itself never fails. The HTTP call runs without any database lock.
 */
class DeliverAlertNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * The Telegram driver may need 32 seconds: three requests of 10 seconds and the waits between them.
     */
    public int $timeout = 40;

    public function __construct(public int $deliveryId)
    {
        $this->onQueue('default');
    }

    public function handle(TelegramService $telegram, AlertOutbox $outbox): void
    {
        $delivery = NotificationDelivery::with('alert')->find($this->deliveryId);

        if ($delivery === null || $delivery->status === DeliveryStatus::Delivered) {
            return;
        }

        $lock = Cache::lock("alert-delivery:{$delivery->id}", $this->timeout);

        if (! $lock->get()) {
            return;
        }

        try {
            $delivery->refresh();

            if ($delivery->status === DeliveryStatus::Delivered) {
                return;
            }

            try {
                $telegram->send(AlertMessage::text($delivery->alert), isHtml: true);
                $outbox->markDelivered($delivery);
            } catch (NotificationRateLimitedException $e) {
                $outbox->markFailed($delivery, $e, $e->retryAfter);
            } catch (Throwable $e) {
                Log::warning('alerts.delivery_failed', [
                    'delivery_id' => $delivery->id,
                    'attempt' => $delivery->attempts + 1,
                    'error' => AlertOutbox::safe($e->getMessage()),
                ]);
                $outbox->markFailed($delivery, $e);
            }
        } finally {
            $lock->release();
        }
    }
}
