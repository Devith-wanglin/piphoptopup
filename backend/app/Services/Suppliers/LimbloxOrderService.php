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
use App\Support\SecretRedactor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Handles the webhook events of Limblox. The event is only a hint: the status in it can be old, and an event can arrive
 * twice or out of order. The order is always read again with GET /orders/{id}, and the row lock and the status in
 * FulfillmentService make every step safe to repeat. There is no table for events.
 */
class LimbloxOrderService
{
    public function __construct(
        private readonly LimbloxService $limblox,
        private readonly FulfillmentService $fulfillment,
        private readonly SupplierClient $client,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  the validated webhook body; the signature was checked before
     *
     * @throws Throwable when Limblox could not be asked, or an alert could not be queued. It sends an event again that fails
     */
    public function handleEvent(array $payload): void
    {
        $event = is_string($payload['event'] ?? null) ? $payload['event'] : null;

        if (($payload['test'] ?? false) === true) {
            Log::info('limblox.webhook.test_event', ['event' => $event]);

            return;
        }

        $id = $payload['data']['order']['id'] ?? null;

        if (! is_string($id) || $id === '') {
            Log::warning('limblox.webhook.without_order', ['event' => $event]);

            return;
        }

        // A failed order has no supplier any more, but it still has its number.
        $order = Order::where('fulfillment_ref', $id)
            ->where(fn (Builder $query): Builder => $query->where('fulfillment_supplier', LimbloxService::SUPPLIER)->orWhereNull('fulfillment_supplier'))
            ->first();

        if ($order === null) {
            $order = $this->findWithoutNumber($id, $event);

            if ($order === null) {
                return;
            }
        }

        if (in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true)) {
            Log::info('limblox.webhook.ask_again', [
                'event' => $event,
                'order_number' => $order->order_number,
                'limblox_order' => $id,
            ]);
            // FulfillOrderJob reads GET /orders/{id}. A second job for the same order only asks again.
            FulfillOrderJob::dispatch($order);

            // The worker may have given up since the order was read, without getting its alert into the queue. This event must
            // not get a 2xx before the alert is there. The new job is no proof, because the lock of the order can drop it.
            $order->refresh();

            if (in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true)) {
                return;
            }
        }

        // An admin may have delivered the order by hand, or paid the money back, before Limblox delivered it.
        // The alert about a refused order may have failed too, so that order is read again.
        if ($order->status !== OrderStatus::Completed || $order->supplier_ref === null || $this->fulfillment->isDeliveredAfterRefusal($order)) {
            $this->settle($order, $id, $event);

            return;
        }

        Log::info('limblox.webhook.ignored', [
            'event' => $event,
            'order_number' => $order->order_number,
            'limblox_order' => $id,
            'status' => $order->status->value,
        ]);
    }

    /**
     * Asks once more about an order that was just saved as unclear. Never sends an order.
     *
     * @return bool whether Limblox has given a final result
     */
    public function settleAfterLastTry(Order $order): bool
    {
        return $order->fulfillment_supplier === LimbloxService::SUPPLIER
            && $order->fulfillment_ref !== null
            && $this->settle($order, $order->fulfillment_ref, event: null);
    }

    /**
     * The answer with the number of an order can get lost. The event does not have our order number, but Limblox returns it
     * as `externalId`. A test server with the same account can use the same order number, so the recipient must match too.
     *
     * @throws SupplierException
     */
    private function findWithoutNumber(string $id, ?string $event): ?Order
    {
        $answer = $this->read($id, $event);
        $number = is_string($answer['externalId'] ?? null) ? $answer['externalId'] : '';
        $order = Order::where('order_number', $number)->whereNotNull('fulfillment_request_ref')->first();

        if ($order === null || (string) $order->roblox_user_id !== ($answer['robloxUserId'] ?? null)) {
            Log::warning('limblox.webhook.unknown_order', ['event' => $event, 'limblox_order' => $id]);

            return null;
        }

        try {
            // Another event may have saved the number without getting its alert into the queue. So a saved number proves
            // nothing, and settle() decides what the admin must hear.
            $this->client->saveAccepted(LimbloxService::SUPPLIER, $order, $id, isReportNext: true);
        } catch (PermanentSupplierException) {
            // The order has another delivery, and the admin was told.
            return null;
        }

        return $order;
    }

    /**
     * A late result for an order that waits for an admin, or that an admin has settled. FulfillmentService never changes a
     * settled order, but tells the admin that Limblox has delivered it.
     *
     * @return bool whether Limblox has given a final result
     *
     * @throws SupplierException
     */
    private function settle(Order $order, string $id, ?string $event): bool
    {
        $answer = $this->read($id, $event);
        $status = is_string($answer['status'] ?? null) ? $answer['status'] : 'unknown';

        if ($status === 'completed') {
            $reference = is_string($answer['reference'] ?? null) && $answer['reference'] !== '' ? $answer['reference'] : $id;
            $cost = is_numeric($answer['priceUsd'] ?? null) ? (string) $answer['priceUsd'] : null;
            $this->fulfillment->completeReported($order, $reference, $cost);
        } elseif ($status === 'failed') {
            $failure = is_string($answer['failureReason'] ?? null) ? $answer['failureReason'] : 'no reason given';
            $refund = is_string($answer['refundState'] ?? null) ? $answer['refundState'] : 'none';
            $this->fulfillment->failReported($order, "UNKNOWN: Limblox could not deliver {$id} ({$failure}, refund {$refund}).");
        } else {
            $this->client->reportUnderway(LimbloxService::SUPPLIER, $order, $id);
        }

        Log::info('limblox.webhook.settled', [
            'event' => $event,
            'order_number' => $order->order_number,
            'limblox_order' => $id,
            'status' => $status,
        ]);

        return in_array($status, ['completed', 'failed'], true);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SupplierException
     */
    private function read(string $id, ?string $event): array
    {
        try {
            return $this->limblox->order($id);
        } catch (SupplierException $e) {
            Log::warning('limblox.webhook.read_failed', ['event' => $event, 'limblox_order' => $id, 'error' => SecretRedactor::redact($e->getMessage())]);

            throw $e;
        }
    }
}
