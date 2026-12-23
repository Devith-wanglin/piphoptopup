<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryUnavailableException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\PinOutOfStockException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Models\Game;
use App\Models\Order;
use App\Services\Roblox\PinStockService;
use App\Services\Supplier\RobloxPinDriver;
use App\Services\Supplier\SmileOneService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class FulfillmentService
{
    private const string REASON_SUPPLIER_FAILED = 'supplier_failed';

    public function __construct(
        private readonly SmileOneService $supplier,
        private readonly RobloxPinDriver $robloxPins,
        private readonly PinStockService $pins,
    ) {}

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
        $this->complete($started, $this->deliver($started));
    }

    /**
     * For an admin who completes an order by hand. A Roblox customer still needs a PIN, so this takes one from the
     * stock. Other games return nothing, because the admin has delivered the order outside this app.
     *
     * @return array<string, string|null> the columns to save with the order
     *
     * @throws PinOutOfStockException
     * @throws DeliveryUnavailableException
     */
    public function deliverByHand(Order $order): array
    {
        if ($order->game->slug !== Game::ROBLOX) {
            return [];
        }

        try {
            $columns = $this->deliver($order);
        } catch (PermanentSupplierException $e) {
            throw $e->reason === RobloxPinDriver::OUT_OF_STOCK
                ? new PinOutOfStockException
                : new DeliveryUnavailableException($e);
        }
        $this->pins->markUsed($order->pinCode()->firstOrFail(), $order);

        return $columns;
    }

    public function markSupplierFailed(Order $order, ?Throwable $exception = null): void
    {
        $reason = $exception instanceof PermanentSupplierException && $exception->reason !== null
            ? $exception->reason
            : self::REASON_SUPPLIER_FAILED;

        $flagged = DB::transaction(function () use ($order, $reason): bool {
            $fresh = $this->lock($order);

            if (! $this->isInProgress($fresh)) {
                return false;
            }

            return $fresh->update([
                'status' => OrderStatus::ManualReview,
                'failure_reason' => $reason,
            ]);
        });

        // Sent after the commit, so that a queue problem cannot undo the status change.
        if ($flagged) {
            NotifyAdminJob::dispatch(AdminAlert::ManualReview, [
                'order_number' => $order->order_number,
                'reason' => $reason,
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

    /**
     * Every call is recorded in fulfillment_attempts, also when it fails.
     *
     * @return array<string, string|null> the columns to save with the order
     *
     * @throws SupplierException
     */
    private function deliver(Order $order): array
    {
        $isRoblox = $order->game->slug === Game::ROBLOX;
        $attempt = ['method' => $order->package->delivery_type];

        try {
            $result = ($isRoblox ? $this->robloxPins : $this->supplier)->fulfill($order);

            if (! $result['success']) {
                throw new SupplierException("The supplier rejected order {$order->order_number}.");
            }
        } catch (Throwable $e) {
            $order->fulfillmentAttempts()->create([
                ...$attempt,
                'status' => FulfillmentAttemptStatus::Failed,
                'error_message' => Str::limit($e->getMessage(), 500),
            ]);

            throw $e;
        }

        $order->fulfillmentAttempts()->create([
            ...$attempt,
            'status' => FulfillmentAttemptStatus::Success,
            'cost_usd' => $order->cost_price_snapshot,
            'supplier_ref' => $result['supplier_ref'],
        ]);

        return [
            'supplier_ref' => $result['supplier_ref'],
            'fulfillment_method' => $attempt['method'],
            'fulfillment_supplier' => (string) config($isRoblox ? 'services.roblox.pin_driver' : 'services.supplier.driver'),
            'fulfillment_ref' => $result['supplier_ref'],
        ];
    }

    /**
     * @param  array<string, string|null>  $delivery
     */
    private function complete(Order $order, array $delivery): void
    {
        DB::transaction(function () use ($order, $delivery): void {
            $fresh = $this->lock($order);

            if ($fresh->status === OrderStatus::Completed) {
                return;
            }

            $fresh->update([
                ...$delivery,
                'status' => OrderStatus::Completed,
                'completed_at' => now(),
            ]);

            // In the same transaction, so a customer who sees the order as completed always gets the PIN.
            if ($fresh->pinCode !== null) {
                $this->pins->markUsed($fresh->pinCode, $fresh);
            }
        });
    }

    private function lock(Order $order): Order
    {
        return Order::with(['game', 'package'])->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function isInProgress(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true);
    }
}
