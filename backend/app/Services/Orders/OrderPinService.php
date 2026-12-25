<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Exceptions\OrderNotFoundException;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * Shows a delivered PIN to the customer. Anyone can guess an order number, so the number alone is not enough:
 * only the answer to POST /api/orders contains the public token of the order.
 */
class OrderPinService
{
    /**
     * Only for a completed order, and only for somebody who has its public token.
     *
     * @return string|null null when an admin has sent the code to the customer in another way
     */
    public function codeOf(Order $order): ?string
    {
        $pin = $order->pinCode;

        if ($pin !== null) {
            Log::info('order.pin.shown', ['order_number' => $order->order_number, 'pin' => $pin->maskedCode()]);
        }

        return $pin?->code;
    }

    /**
     * A wrong token, an unknown order and an order without a PIN all get the same answer.
     *
     * @return array{order_number: string, code: string, value_usd: string|null}
     *
     * @throws OrderNotFoundException
     */
    public function reveal(string $orderNumber, string $publicToken): array
    {
        $order = Order::with('pinCode')
            ->where('order_number', $orderNumber)
            ->where('status', OrderStatus::Completed)
            ->first();

        if ($order === null || ! hash_equals($order->public_token, $publicToken)) {
            throw new OrderNotFoundException;
        }

        $code = $this->codeOf($order) ?? throw new OrderNotFoundException;

        return ['order_number' => $orderNumber, 'code' => $code, 'value_usd' => $order->pinCode->value_usd];
    }
}
