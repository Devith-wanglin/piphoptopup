<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Services\Supplier\SmileOneService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FulfillmentService
{
    private const string REASON_SUPPLIER_FAILED = 'supplier_failed';

    public function __construct(private readonly SmileOneService $supplier) {}

    /**
     * Deliver a paid order. Safe to run again: an order that is not paid or processing is left alone.
     *
     * @throws SupplierException
     */
    public function fulfill(Order $order): void
    {
        $started = $this->start($order);

        if ($started === null) {
            Log::info('order.fulfill.skipped', ['order_number' => $order->order_number]);

            return;
        }

        // The supplier call stays outside the transactions so that no database lock waits on the network.
        $result = $this->supplier->fulfill($started);

        if (! $result['success']) {
            throw new SupplierException("The supplier rejected order {$started->order_number}.");
        }

        $this->complete($started, $result['supplier_ref']);
    }

    public function markSupplierFailed(Order $order): void
    {
        $flagged = DB::transaction(function () use ($order): bool {
            $fresh = $this->lock($order);

            if (! $this->isInProgress($fresh)) {
                return false;
            }

            return $fresh->update([
                'status' => OrderStatus::ManualReview,
                'failure_reason' => self::REASON_SUPPLIER_FAILED,
            ]);
        });

        // Sent after the commit, so that a queue problem cannot undo the status change.
        if ($flagged) {
            NotifyAdminJob::dispatch(AdminAlert::ManualReview, [
                'order_number' => $order->order_number,
                'reason' => self::REASON_SUPPLIER_FAILED,
            ]);
        }
    }

    private function start(Order $order): ?Order
    {
        return DB::transaction(function () use ($order): ?Order {
            $fresh = $this->lock($order);

            if (! $this->isInProgress($fresh)) {
                return null;
            }

            $fresh->update(['status' => OrderStatus::Processing]);

            return $fresh;
        });
    }

    private function complete(Order $order, ?string $supplierRef): void
    {
        DB::transaction(function () use ($order, $supplierRef): void {
            $fresh = $this->lock($order);

            if ($fresh->status === OrderStatus::Completed) {
                return;
            }

            $fresh->update([
                'status' => OrderStatus::Completed,
                'supplier_ref' => $supplierRef,
                'completed_at' => now(),
            ]);
        });
    }

    private function lock(Order $order): Order
    {
        return Order::with('package')->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function isInProgress(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true);
    }
}
