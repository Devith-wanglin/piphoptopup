<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Exceptions\OrderNotFoundException;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * Shows a delivered PIN to the customer. Anyone can guess an order number, so the number alone is not enough:
 * only the answer to POST /api/orders contains the PIN token of the order.
 */
class OrderPinService
{
    /**
     * Made from the order number and APP_KEY, so there is nothing to save.
     */
    public function tokenFor(Order $order): string
    {
        return $this->sign($order->order_number);
    }

    /**
     * A wrong token, an unknown order and an order without a PIN all get the same answer.
     *
     * @return array{order_number: string, code: string, value_usd: string}
     *
     * @throws OrderNotFoundException
     */
    public function reveal(string $orderNumber, string $token): array
    {
        if (! hash_equals($this->sign($orderNumber), $token)) {
            throw new OrderNotFoundException;
        }

        $order = Order::with('pinCode')
            ->where('order_number', $orderNumber)
            ->where('status', OrderStatus::Completed)
            ->first();
        $pin = $order?->pinCode ?? throw new OrderNotFoundException;

        Log::info('order.pin.shown', ['order_number' => $orderNumber, 'pin' => $pin->maskedCode()]);

        return ['order_number' => $orderNumber, 'code' => $pin->code, 'value_usd' => $pin->value_usd];
    }

    private function sign(string $orderNumber): string
    {
        return hash_hmac('sha256', "order-pin:{$orderNumber}", (string) config('app.key'));
    }
}
