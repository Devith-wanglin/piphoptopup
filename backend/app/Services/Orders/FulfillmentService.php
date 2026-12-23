<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryPendingException;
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

    /**
     * The supplier has the order or may have it. An admin must ask the supplier before delivering it by hand.
     */
    private const string REASON_DELIVERY_UNCLEAR = 'delivery_unclear';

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

        // Without a PIN of its own, the order gets one from our stock, whatever supplier has tried it before.
        if ($order->pinCode === null) {
            $order->fill(['fulfillment_supplier' => null, 'fulfillment_ref' => null]);
        }

        try {
            $columns = $this->deliver($order, byHand: true);
        } catch (PermanentSupplierException $e) {
            throw $e->reason === PermanentSupplierException::OUT_OF_STOCK
                ? new PinOutOfStockException
                : new DeliveryUnavailableException($e);
        }
        $this->pins->markUsed($order->pinCode()->firstOrFail(), $order);

        return $columns;
    }

    public function markSupplierFailed(Order $order, ?Throwable $exception = null): void
    {
        $flagged = DB::transaction(function () use ($order, $exception): ?Order {
            $fresh = $this->lock($order);

            if (! $this->isInProgress($fresh)) {
                return null;
            }
            if ($exception instanceof DeliveryPendingException) {
                $this->recordFailure($fresh, $exception);
            }

            $fresh->update([
                'status' => OrderStatus::ManualReview,
                'failure_reason' => $this->failureReason($fresh, $exception),
            ]);

            return $fresh;
        });

        // Sent after the commit, so that a queue problem cannot undo the status change.
        if ($flagged !== null) {
            $this->alertAdmin($flagged);
        }
    }

    /**
     * The admin must not deliver an order that the supplier may have, so that alert says where to look first.
     */
    private function alertAdmin(Order $order): void
    {
        $details = ['order_number' => $order->order_number, 'reason' => $order->failure_reason];

        if ($order->failure_reason === self::REASON_DELIVERY_UNCLEAR) {
            NotifyAdminJob::dispatch(AdminAlert::DeliveryUnclear, [
                ...$details,
                'supplier' => $order->fulfillment_supplier,
                'supplier_ref' => $order->fulfillment_ref,
            ]);

            return;
        }

        NotifyAdminJob::dispatch(AdminAlert::ManualReview, $details);
    }

    private function failureReason(Order $order, ?Throwable $exception): string
    {
        return match (true) {
            $order->fulfillment_supplier !== null => self::REASON_DELIVERY_UNCLEAR,
            $exception instanceof PermanentSupplierException => $exception->reason ?? self::REASON_SUPPLIER_FAILED,
            default => self::REASON_SUPPLIER_FAILED,
        };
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
     * Every call is recorded in fulfillment_attempts, also when it fails. Only waiting for a supplier is not a result
     * yet: markSupplierFailed() records it when the supplier takes too long.
     *
     * @return array<string, string|null> the columns to save with the order
     *
     * @throws SupplierException
     */
    private function deliver(Order $order, bool $byHand = false): array
    {
        $isRoblox = $order->game->slug === Game::ROBLOX;

        try {
            $result = match (true) {
                ! $isRoblox => $this->supplier->fulfill($order),
                $byHand => $this->robloxPins->fulfillFromStock($order),
                default => $this->robloxPins->fulfill($order),
            };

            if (! $result['success']) {
                throw new SupplierException("The supplier rejected order {$order->order_number}.");
            }
        } catch (DeliveryPendingException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->recordFailure($order, $e);

            throw $e;
        }

        $order->fulfillmentAttempts()->create([
            'method' => $order->package->delivery_type,
            'status' => FulfillmentAttemptStatus::Success,
            'cost_usd' => $result['cost_usd'] ?? $order->cost_price_snapshot,
            'supplier_ref' => $result['supplier_ref'],
        ]);

        // A real supplier has already saved its name and its reference with the order.
        return [
            'supplier_ref' => $result['supplier_ref'],
            'fulfillment_method' => $order->package->delivery_type,
            'fulfillment_supplier' => $order->fulfillment_supplier
                ?? (string) config($isRoblox ? 'services.roblox.pin_driver' : 'services.supplier.driver'),
            'fulfillment_ref' => $order->fulfillment_ref ?? $result['supplier_ref'],
        ];
    }

    private function recordFailure(Order $order, Throwable $exception): void
    {
        $order->fulfillmentAttempts()->create([
            'method' => $order->package->delivery_type,
            'status' => FulfillmentAttemptStatus::Failed,
            'error_message' => Str::limit($exception->getMessage(), 500),
        ]);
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
