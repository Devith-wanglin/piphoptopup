<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\PermanentSupplierException;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class FulfillOrderJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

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
        } catch (PermanentSupplierException $e) {
            $this->fail($e);
        }
    }

    /**
     * Runs once, after the last attempt or after a permanent failure.
     */
    public function failed(?Throwable $exception): void
    {
        app(FulfillmentService::class)->markSupplierFailed($this->order, $exception);
    }
}
