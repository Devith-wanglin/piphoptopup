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
use App\Exceptions\RouteUnavailableException;
use App\Exceptions\SupplierException;
use App\Jobs\CheckSupplierBalanceJob;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\SupplierRoutingDecision;
use App\Services\Inventory\LiveStockService;
use App\Services\Inventory\SellabilityGuard;
use App\Services\Roblox\PinStockService;
use App\Services\Roblox\RobuxFallbackService;
use App\Services\Supplier\RobloxPinDriver;
use App\Services\Supplier\SmileOneService;
use App\Services\Suppliers\GameCoreCatalog;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;
use Closure;
use Illuminate\Support\Facades\Cache;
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
    public const string REASON_DELIVERY_UNCLEAR = 'delivery_unclear';

    public function __construct(
        private readonly SmileOneService $supplier,
        private readonly RobloxPinDriver $robloxPins,
        private readonly PinStockService $pins,
        private readonly OrderNotificationService $notifications,
        private readonly AlertQueue $alerts,
        private readonly SellabilityGuard $sellability,
        private readonly RobuxFallbackService $fallback,
    ) {}

    /**
     * Submit an order that an owner routed by hand. The chosen supplier was already revalidated right before this call.
     * The order must already be processing (set when the routing decision was saved).
     *
     * @throws SupplierException
     * @throws Throwable when a message cannot be queued, so the caller can report the order as unclear
     */
    public function fulfillRouted(Order $order, string $supplier): void
    {
        $started = $this->start($order);

        if ($started === null) {
            Log::info('order.fulfill.skipped', ['order_number' => $order->order_number]);
            $order->refresh();

            return;
        }

        // No SellabilityGuard: it checks the preferred supplier from the settings, and this order was revalidated for
        // the chosen supplier just before. The driver checks the chosen supplier again before it sends.
        $this->complete($started, $this->deliver($started, routedSupplier: $supplier));
    }

    /**
     * Deliver a paid order. Safe to run again: an order that is not paid or processing is never delivered. But when it waits
     * for an admin, and the worker that gave up could not queue its message, this queues it.
     *
     * @throws SupplierException
     * @throws Throwable when that message cannot be queued, so the job tries again
     */
    public function fulfill(Order $order): void
    {
        $started = $this->start($order);

        if ($started === null) {
            Log::info('order.fulfill.skipped', ['order_number' => $order->order_number]);
            $order->refresh();

            if ($order->status === OrderStatus::ManualReview) {
                $this->alerts->failure($order);
            }

            return;
        }

        // Before anything is sent: paid orders whose package is out of stock, or that cannot be checked, wait for an admin.
        // No supplier call and no claim has happened, so an admin can still deliver or route it by hand.
        $this->sellability->assertCanSubmit($started);

        // The supplier call stays outside the transactions so that no database lock waits on the network.
        $this->complete($started, $this->deliver($started));
    }

    /**
     * For an admin who completes an order by hand. The customer of a gift card still needs a PIN, so this takes one from
     * the stock. Everything else returns nothing, because the admin has delivered the order outside this app. So does a
     * card in Robux whose code we do not have, because the stock has no such cards.
     *
     * @return array<string, string|null> the columns to save with the order
     *
     * @throws PinOutOfStockException
     * @throws DeliveryUnavailableException
     */
    public function deliverByHand(Order $order): array
    {
        if (! $order->package->isGiftCard()) {
            return [];
        }

        if ($order->pinCode === null) {
            if (TopixCatalog::isGiftCard($order->package->primary_sku)
                || (GameCoreCatalog::linkOf($order->package) !== null && $this->pins->valueOf($order->package) === null)) {
                return [];
            }

            // Without a PIN of its own, the order gets one from our stock, whatever supplier has tried it before.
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

    /**
     * @param  (Closure(Order): bool)|null  $settle  a last look at the supplier when the delivery is unclear. It returns
     *                                               whether it has settled the order, which also tells the admin. The order
     *                                               is saved for review before, so that a webhook that arrives now counts
     */
    public function markSupplierFailed(Order $order, ?Throwable $exception = null, ?Closure $settle = null): void
    {
        $flagged = DB::transaction(function () use ($order, $exception): ?Order {
            $fresh = $this->lock($order);

            if (! $this->isInProgress($fresh)) {
                return null;
            }
            if ($exception instanceof DeliveryPendingException) {
                $this->recordFailure($fresh, $exception->getMessage());
            }

            $fresh->update([
                'status' => OrderStatus::ManualReview,
                'failure_reason' => $this->failureReason($fresh, $exception),
            ]);

            return $fresh;
        });

        if ($flagged === null) {
            return;
        }

        $isSettled = $settle !== null
            && $flagged->failure_reason === self::REASON_DELIVERY_UNCLEAR
            // The admin must hear about the order, whatever goes wrong here.
            && rescue(fn (): bool => $settle($flagged), false);

        // After the commit, so that a queue problem cannot undo the status change. The next report of the supplier queues a
        // message that is lost here.
        if (! $isSettled) {
            rescue(fn () => $this->alerts->failure($flagged));
        }
    }

    /**
     * For a supplier that reports the result later: it has delivered the order. Safe to call again.
     *
     * An order that waits for an admin is completed too, because nobody knew whether the supplier had it.
     *
     * The report has no gift card code. So this asks for it first, and an order without its code stays open. The question
     * needs the number of the order at the supplier. Without it, an admin has to look for the code there.
     *
     * @param  string|null  $supplierRef  the short reference for the customer when it is not the supplier's order ID
     * @param  string|null  $costUsd  the real price of the order; without it the planned cost of the package is used
     * @return bool whether this has changed the order
     *
     * @throws SupplierException when the code of a gift card is not there yet
     */
    public function completeReported(Order $order, ?string $supplierRef = null, ?string $costUsd = null): bool
    {
        if ($order->package->isGiftCard() && $this->isOpen($order) && $order->fulfillment_ref === null) {
            $this->flagDeliveredCard($order);

            return false;
        }

        $pinRef = $order->package->isGiftCard() && $this->isOpen($order)
            ? $this->robloxPins->fulfill($order)['supplier_ref']
            : null;

        [$fresh, $isCompleted] = DB::transaction(function () use ($order, $pinRef, $supplierRef, $costUsd): array {
            $fresh = $this->lock($order);

            if (! $this->isOpen($fresh)) {
                return [$fresh, false];
            }

            $fresh->update([
                ...$this->recordSuccess($fresh, [
                    'supplier_ref' => $pinRef ?? $supplierRef ?? $fresh->fulfillment_ref ?? $fresh->fulfillment_request_ref,
                    'cost_usd' => $costUsd,
                ]),
                'status' => OrderStatus::Completed,
                'failure_reason' => $this->reasonAfterDelivery($fresh),
                'completed_at' => now(),
                // The admin may already have a message that the delivery is unclear.
                'telegram_fulfillment_notified_at' => null,
            ]);

            if ($fresh->pinCode !== null) {
                $this->pins->markUsed($fresh->pinCode, $fresh);
            }

            $this->notifications->delivered($fresh);

            return [$fresh, true];
        });

        $this->alertIfUnexpected($fresh);

        return $isCompleted;
    }

    /**
     * For a supplier that reports the result later: it could not deliver the order and has given our money back. Safe to
     * call again.
     *
     * An order that waits for an admin stays there, because the admin may be delivering it by hand right now.
     *
     * @return bool whether this has changed the order
     *
     * @throws Throwable when the admin could not be told, so the supplier must repeat the report
     */
    public function failReported(Order $order, string $report): bool
    {
        [$fresh, $isChanged] = DB::transaction(function () use ($order, $report): array {
            $fresh = $this->lock($order);
            $isWithAdmin = $fresh->status === OrderStatus::ManualReview
                && $fresh->failure_reason === self::REASON_DELIVERY_UNCLEAR;

            if (! $this->isInProgress($fresh) && ! $isWithAdmin) {
                return [$fresh, false];
            }

            $this->recordFailure($fresh, $report);
            $fresh->update([
                'status' => $isWithAdmin ? OrderStatus::ManualReview : OrderStatus::Failed,
                'failure_reason' => self::REASON_SUPPLIER_FAILED,
                // The admin may already have a message that the delivery is unclear.
                'telegram_fulfillment_notified_at' => null,
            ]);

            return [$fresh, true];
        });

        $this->alertAboutFailure($fresh);

        return $isChanged;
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
    private function deliver(Order $order, bool $byHand = false, ?string $routedSupplier = null): array
    {
        // A routed order keeps the supplier of its decision, also when the worker asks for the status later.
        $supplier = $routedSupplier ?? $this->routedSupplier($order);

        try {
            $result = match (true) {
                ! $order->package->isGiftCard() => $supplier !== null
                    ? $this->supplier->fulfillWithSupplier($order, $supplier)
                    : $this->topUp($order),
                $byHand => $this->robloxPins->fulfillFromStock($order),
                default => $this->robloxPins->fulfill($order),
            };

            if (! $result['success']) {
                throw new SupplierException("The supplier rejected order {$order->order_number}.");
            }
        } catch (DeliveryPendingException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->recordFailure($order, $e->getMessage());

            throw $e;
        }

        return $this->recordSuccess($order, $result);
    }

    /**
     * The supplier of the settings, or GameCore when Limblox cannot send the Robux.
     *
     * @return array{success: bool, supplier_ref: string|null, cost_usd?: string|null}
     *
     * @throws SupplierException
     */
    private function topUp(Order $order): array
    {
        $supplier = $this->fallback->supplierFor($order);

        if ($supplier === null) {
            try {
                return $this->supplier->fulfill($order);
            } catch (RouteUnavailableException $e) {
                if (! $this->fallback->takeOver($order)) {
                    throw $e;
                }

                $this->recordFailure($order, $e->getMessage());
                $supplier = GameCoreService::SUPPLIER;
            }
        }

        return $this->supplier->fulfillWithSupplier($order, $supplier);
    }

    /**
     * @param  array{supplier_ref: string|null, cost_usd?: string|null}  $result
     * @return array<string, string|null> the columns to save with the order
     */
    private function recordSuccess(Order $order, array $result): array
    {
        $order->fulfillmentAttempts()->create([
            'method' => $order->package->delivery_type,
            'status' => FulfillmentAttemptStatus::Success,
            'cost_usd' => $result['cost_usd'] ?? $order->cost_price_snapshot,
            'supplier_ref' => $result['supplier_ref'],
        ]);

        // Not from the settings when it was sent before, because they may have changed since.
        $supplier = $order->boundSupplier()
            ?? (string) ($order->package->isGiftCard()
                ? config('services.roblox.pin_driver')
                : $this->supplier->supplierNameFor($order->package));

        $this->checkBalance($supplier);

        if ($supplier === LimbloxService::SUPPLIER) {
            // The order is already paid and delivered, so a cache that is down must not stop or repeat it.
            rescue(fn (): bool => Cache::forget(LiveStockService::CACHE_KEY));
        }

        // A real supplier has already saved its name and its reference with the order.
        return [
            'supplier_ref' => $result['supplier_ref'],
            'fulfillment_method' => $order->package->delivery_type,
            'fulfillment_supplier' => $supplier,
            'fulfillment_ref' => $order->fulfillment_ref ?? $result['supplier_ref'],
        ];
    }

    /**
     * The supplier of an active routing decision, or null for an ordinary order.
     */
    private function routedSupplier(Order $order): ?string
    {
        $code = SupplierRoutingDecision::with('supplier')
            ->where('order_id', $order->id)
            ->whereNotNull('active_order_id')
            ->first()
            ?->supplier
            ?->code;

        return is_string($code) && $code !== '' ? $code : null;
    }

    private function recordFailure(Order $order, string $error): void
    {
        $order->fulfillmentAttempts()->create([
            'method' => $order->package->delivery_type,
            'status' => FulfillmentAttemptStatus::Failed,
            'error_message' => Str::limit($error, 500),
        ]);
        $this->checkBalance($order->boundSupplier());
    }

    /**
     * The order has changed our balance at the supplier, or the balance was too low for it.
     */
    private function checkBalance(?string $supplier): void
    {
        if (! in_array($supplier, [TopixService::SUPPLIER, LimbloxService::SUPPLIER, GameCoreService::SUPPLIER], true)) {
            return;
        }

        // After the commit, so that no database lock waits for the queue.
        DB::afterCommit(function () use ($supplier): void {
            // dispatch() returns an object that queues the job when it is destroyed. So rescue() must not return it. A queue that
            // is down must not stop the order, and the scheduler checks the balance too.
            rescue(function () use ($supplier): void {
                CheckSupplierBalanceJob::dispatch($supplier);
            });
        });
    }

    /**
     * @param  array<string, string|null>  $delivery
     */
    private function complete(Order $order, array $delivery): void
    {
        $settled = DB::transaction(function () use ($order, $delivery): ?Order {
            $fresh = $this->lock($order);

            // The money of a failed order may be on its way back, so only an admin can decide.
            if (in_array($fresh->status, [OrderStatus::Completed, OrderStatus::Failed], true)) {
                return $fresh;
            }

            $fresh->update([
                ...$delivery,
                'status' => OrderStatus::Completed,
                'failure_reason' => $this->reasonAfterDelivery($fresh),
                'completed_at' => now(),
                // An order that went to an admin in the meantime is completed too, and the admin may have a message about that.
                'telegram_fulfillment_notified_at' => null,
            ]);

            // In the same transaction, so a customer who sees the order as completed always gets the PIN.
            if ($fresh->pinCode !== null) {
                $this->pins->markUsed($fresh->pinCode, $fresh);
            }

            $this->notifications->delivered($fresh);

            return null;
        });

        if ($settled !== null) {
            $this->alertIfUnexpected($settled);
        }
    }

    /**
     * Topix says that it has delivered a gift card, but we do not have the number that is needed to ask for the code. The
     * order must not be sent again to get it. While our request is still open, the report fails, so that Topix repeats it.
     *
     * @throws DeliveryPendingException
     */
    private function flagDeliveredCard(Order $order): void
    {
        $flagged = DB::transaction(function () use ($order): Order {
            $fresh = $this->lock($order);

            // An admin has settled it since the report was read.
            if (! $this->isOpen($fresh)) {
                return $fresh;
            }

            if ($this->isInProgress($fresh) || $fresh->fulfillment_ref !== null) {
                throw new DeliveryPendingException("TIMEOUT: the number of order {$fresh->order_number} at the supplier is not saved yet.");
            }

            // Topix may have refused the card at first. Now it must not look as if nobody had it.
            $fresh->update([
                'fulfillment_supplier' => $fresh->fulfillment_supplier ?: TopixService::SUPPLIER,
                'failure_reason' => self::REASON_DELIVERY_UNCLEAR,
            ]);

            return $fresh;
        });

        if (! $this->isOpen($flagged)) {
            $this->alertIfUnexpected($flagged);

            return;
        }

        $this->alertLateDelivery($flagged, 'The supplier has delivered this gift card. Take the code from our account there and send it to the customer.');
    }

    /**
     * The admin was told that nobody has this order, and then the supplier has delivered it. The order keeps the reason of
     * the review, so a repeated report can still send an alert that could not be queued the first time.
     */
    public function isDeliveredAfterRefusal(Order $order): bool
    {
        return $order->status === OrderStatus::Completed
            && $order->supplier_ref !== null
            && ! in_array($order->failure_reason, [null, self::REASON_DELIVERY_UNCLEAR], true);
    }

    /**
     * The supplier has delivered an order that was settled or refused before. Only an order that was completed by hand has
     * no `supplier_ref`, so a repeated report about a normal delivery says nothing new.
     */
    private function alertIfUnexpected(Order $order): void
    {
        if ($order->status === OrderStatus::Failed) {
            $this->alertLateDelivery($order, 'The supplier says that this failed order was delivered.');
        } elseif ($order->status === OrderStatus::Completed && $order->supplier_ref === null) {
            $this->alertLateDelivery($order, 'The supplier has delivered this order, but an admin completed it by hand. It may be delivered twice.');
        } elseif ($this->isDeliveredAfterRefusal($order)) {
            $this->alertLateDelivery($order, 'The supplier has delivered this order after all. Do not deliver it again or pay the money back.');
        }
    }

    /**
     * Usually one message per order and day, because suppliers repeat their reports. When the message cannot be queued,
     * this throws, and the next report tries again. A queued message can still fail to reach Telegram.
     */
    private function alertLateDelivery(Order $order, string $reason): void
    {
        $details = [
            'order_number' => $order->order_number,
            'reason' => $reason,
            'supplier' => $order->fulfillment_supplier,
            'supplier_ref' => $order->fulfillment_ref ?? $order->fulfillment_request_ref,
        ];
        Log::critical('supplier.late_delivery', $details);

        $this->alerts->once($order, "supplier.late_delivery.{$order->id}", new NotifyAdminJob(AdminAlert::DeliveryUnclear, $details));
    }

    /**
     * The supplier has reported a failure, and the admin has to pay the money back. A repeated report queues a message that
     * could not be queued before. An order that an admin has set to failed needs none.
     */
    private function alertAboutFailure(Order $order): void
    {
        if ($order->status === OrderStatus::ManualReview || $order->failure_reason === self::REASON_SUPPLIER_FAILED) {
            $this->alerts->failure($order);
        }
    }

    /**
     * SupplierClient::claim() marks an order that is sent again as unclear. After the delivery, only an order that an
     * admin has seen keeps its reason.
     */
    private function reasonAfterDelivery(Order $order): ?string
    {
        return $this->isInProgress($order) ? null : $order->failure_reason;
    }

    private function lock(Order $order): Order
    {
        return Order::with(['game', 'package'])->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function isInProgress(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true);
    }

    /**
     * Neither the supplier nor an admin has settled the order yet.
     */
    private function isOpen(Order $order): bool
    {
        return $this->isInProgress($order) || $order->status === OrderStatus::ManualReview;
    }
}
