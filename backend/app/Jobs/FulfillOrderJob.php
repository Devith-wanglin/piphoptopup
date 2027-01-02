<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\DeliveryReportedLaterException;
use App\Exceptions\PermanentSupplierException;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use App\Services\Suppliers\GameCoreOrderService;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\LimbloxOrderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class FulfillOrderJob implements ShouldQueue
{
    use Queueable;

    /**
     * Seconds until we ask again about an order that the supplier is still delivering, 20 minutes in total. It is longer
     * when the supplier asks for that.
     */
    private const array WAITING_TIMES = [60, 60, 60, 120, 300, 300, 300];

    /**
     * Longer than $timeout, so that the lock never ends before the job does. Shorter than `retry_after` of the queue:
     * after a crash, the lock must be gone when another worker gets the job.
     */
    private const int LOCK_SECONDS = 75;

    public int $maxExceptions = 3;

    /**
     * Waiting for a supplier counts as a try too, so this is the number of waits and of exceptions together.
     */
    public int $tries = 10;

    public int $timeout = 60;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(public Order $order)
    {
        $this->onQueue('high');
    }

    /**
     * One job at a time for each order. A second one is dropped, because the running one goes on until the order is
     * settled. This only saves work: when the lock is lost, the claim and the key of the supplier driver still count.
     *
     * An order that waits for an admin needs no lock, because this job never delivers it. The worker that gave up may still
     * hold the lock in failed() and lose its alert there. Then this job must not be dropped: it queues the alert.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        if ($this->order->status === OrderStatus::ManualReview) {
            return [];
        }

        return [(new WithoutOverlapping((string) $this->order->id))->dontRelease()->expireAfter(self::LOCK_SECONDS)];
    }

    public function handle(FulfillmentService $fulfillment): void
    {
        try {
            $fulfillment->fulfill($this->order);
        } catch (DeliveryReportedLaterException) {
            // The supplier has the order. Its report settles the order without this job.
            return;
        } catch (DeliveryPendingException $e) {
            $seconds = self::WAITING_TIMES[$this->attempts() - 1] ?? null;

            if ($seconds === null) {
                $this->fail($e);
            } else {
                $this->release(max($seconds, $e->retryAfterSeconds ?? 0));
            }
        } catch (PermanentSupplierException $e) {
            $this->fail($e);
        }
    }

    /**
     * Runs once: after the third exception, after a permanent failure, or when the supplier takes too long.
     */
    public function failed(?Throwable $exception): void
    {
        app(FulfillmentService::class)->markSupplierFailed(
            $this->order,
            $exception,
            // A webhook that came during the last try was dropped with its job, see middleware().
            fn (Order $order): bool => app($order->fulfillment_supplier === GameCoreService::SUPPLIER
                ? GameCoreOrderService::class
                : LimbloxOrderService::class)->settleAfterLastTry($order),
        );
    }
}
