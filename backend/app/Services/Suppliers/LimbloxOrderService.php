<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\OrderStatus;
use App\Exceptions\SupplierException;
use App\Jobs\FulfillOrderJob;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use Illuminate\Support\Facades\Log;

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
    ) {}

    /**
     * @param  array<string, mixed>  $payload  the validated webhook body; the signature was checked before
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

        $order = Order::where('fulfillment_ref', $id)
            ->where('fulfillment_supplier', LimbloxService::SUPPLIER)
            ->first();

        if ($order === null) {
            Log::warning('limblox.webhook.unknown_order', ['event' => $event, 'limblox_order' => $id]);

            return;
        }

        if (in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true)) {
            Log::info('limblox.webhook.ask_again', [
                'event' => $event,
                'order_number' => $order->order_number,
                'limblox_order' => $id,
            ]);
            // FulfillOrderJob reads GET /orders/{id}. A second job for the same order only asks again.
            FulfillOrderJob::dispatch($order);

            return;
        }

        if ($order->status === OrderStatus::ManualReview && $order->failure_reason === FulfillmentService::REASON_DELIVERY_UNCLEAR) {
            $this->settleUnclear($order, $id, $event);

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
            && $this->settleUnclear($order, $order->fulfillment_ref, event: null);
    }

    /**
     * An order that waited for an admin because nobody knew whether Limblox had delivered it. A late result arrives by
     * itself now, so the admin only has to settle the money with the customer.
     *
     * @return bool whether Limblox has given a final result
     */
    private function settleUnclear(Order $order, string $id, ?string $event): bool
    {
        try {
            $answer = $this->limblox->order($id);
        } catch (SupplierException $e) {
            Log::warning('limblox.webhook.read_failed', [
                'event' => $event,
                'order_number' => $order->order_number,
                'limblox_order' => $id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $status = is_string($answer['status'] ?? null) ? $answer['status'] : 'unknown';

        if ($status === 'completed') {
            $reference = is_string($answer['reference'] ?? null) && $answer['reference'] !== '' ? $answer['reference'] : $id;
            $cost = is_numeric($answer['priceUsd'] ?? null) ? (string) $answer['priceUsd'] : null;
            $this->fulfillment->completeReported($order, $reference, $cost);
        } elseif ($status === 'failed') {
            $failure = is_string($answer['failureReason'] ?? null) ? $answer['failureReason'] : 'no reason given';
            $refund = is_string($answer['refundState'] ?? null) ? $answer['refundState'] : 'none';
            $this->fulfillment->failReported($order, "UNKNOWN: Limblox could not deliver {$id} ({$failure}, refund {$refund}).");
        }

        Log::info('limblox.webhook.settled', [
            'event' => $event,
            'order_number' => $order->order_number,
            'limblox_order' => $id,
            'status' => $status,
        ]);

        return in_array($status, ['completed', 'failed'], true);
    }
}
