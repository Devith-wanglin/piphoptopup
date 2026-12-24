<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\DeliveryPendingException;
use App\Exceptions\DeliveryReportedLaterException;
use App\Exceptions\PermanentSupplierException;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class FulfillOrderJob implements ShouldQueue
{
    use Queueable;

    /**
     * Seconds until we ask again about an order that the supplier is still delivering, 20 minutes in total.
     */
    private const array WAITING_TIMES = [60, 60, 60, 120, 300, 300, 300];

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
                $this->release($seconds);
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
        app(FulfillmentService::class)->markSupplierFailed($this->order, $exception);
    }
}
