<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\OrderStatus;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\FulfillOrderJob;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use App\Services\Supplier\SupplierClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Handles the webhook events of Nexus, like LimbloxOrderService does it for Limblox. An event is only a hint: the order is always
 * read again, and FulfillmentService makes every step safe to repeat. So an event that arrives twice changes nothing.
 */
class GameCoreOrderService
{
    public function __construct(
        private readonly GameCoreService $gamecore,
        private readonly FulfillmentService $fulfillment,
        private readonly SupplierClient $client,
    ) {}

    /**
     * @param  string  $code  the number of the order at Nexus
     *
     * @throws Throwable when Nexus could not be asked, or an alert could not be queued. It never sends an event again that has failed
     *                   here, so FulfillOrderJob must find the result without it
     */
    public function handleEvent(string $code): void
    {
        // A failed order has no supplier any more, but it still has its number.
        $order = Order::where('fulfillment_ref', $code)
            ->where(fn (Builder $query): Builder => $query->where('fulfillment_supplier', GameCoreService::SUPPLIER)->orWhereNull('fulfillment_supplier'))
            ->first() ?? $this->findWithoutNumber($code);

        if ($order === null) {
            return;
        }

        if ($this->isInProgress($order)) {
            // It reads the order at Nexus. A second job for the same order only asks again.
            FulfillOrderJob::dispatch($order);
            $order->refresh();

            // The worker may have given up in the meantime, without getting its alert into the queue.
            if ($this->isInProgress($order)) {
                return;
            }
        }

        // An admin may have settled the order before Nexus delivered it, or was told that nobody has it.
        if ($order->status !== OrderStatus::Completed || $order->supplier_ref === null || $this->fulfillment->isDeliveredAfterRefusal($order)) {
            $this->settle($order, $code);
        }
    }

    /**
     * Asks once more about an order that was just saved as unclear. Never sends an order.
     *
     * @return bool whether Nexus has given a final result
     */
    public function settleAfterLastTry(Order $order): bool
    {
        return $order->fulfillment_ref !== null && $this->settle($order, $order->fulfillment_ref);
    }

    /**
     * The answer with the number of an order can get lost. Nexus also returns our own number of the order. A test server with the same
     * shop token can use the same order number, so the hash behind it must match too.
     *
     * @throws SupplierException
     */
    private function findWithoutNumber(string $code): ?Order
    {
        $answer = $this->gamecore->order($code);
        $order = Order::where('order_number', Str::beforeLast((string) $answer['external_id'], '-'))->whereNotNull('fulfillment_request_ref')->first();
        $reference = (string) $order?->fulfillment_request_ref;

        if ($order?->idempotencyKey() !== $answer['external_id']
            || ! GameCoreSupplierDriver::isReference($reference)
            || GameCoreSupplierDriver::readReference($reference)[0] !== $answer['product_id']) {
            Log::warning('gamecore.webhook.unknown_order', ['gamecore_order' => $code]);

            return null;
        }

        try {
            $this->client->saveAccepted(GameCoreService::SUPPLIER, $order, $code, isReportNext: true);
        } catch (PermanentSupplierException) {
            // The order has another delivery, and the admin was told.
            return null;
        }

        return $order;
    }

    /**
     * @return bool whether Nexus has given a final result
     *
     * @throws SupplierException
     */
    private function settle(Order $order, string $code): bool
    {
        $answer = $this->gamecore->order($code);

        match ($answer['status']) {
            GameCoreService::COMPLETED => $this->fulfillment->completeReported($order, $code, $answer['cost_usd']),
            GameCoreService::FAILED => $this->fulfillment->failReported($order, GameCoreSupplierDriver::failureText($code, $answer['problem'])),
            // Also when Nexus does not know whether it has delivered the order.
            default => $this->client->reportUnderway(GameCoreService::SUPPLIER, $order, $code),
        };
        Log::info('gamecore.order.settled', ['order_number' => $order->order_number, 'gamecore_order' => $code, 'status' => $answer['status']]);

        return in_array($answer['status'], [GameCoreService::COMPLETED, GameCoreService::FAILED], true);
    }

    private function isInProgress(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true);
    }
}
