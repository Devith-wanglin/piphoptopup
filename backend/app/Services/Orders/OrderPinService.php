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
     * A wrong token, an unknown order and an order without a PIN all get the same answer.
     *
     * @return array{order_number: string, code: string, value_usd: string}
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

        $pin = $order->pinCode ?? throw new OrderNotFoundException;

        Log::info('order.pin.shown', ['order_number' => $orderNumber, 'pin' => $pin->maskedCode()]);

        return ['order_number' => $orderNumber, 'code' => $pin->code, 'value_usd' => $pin->value_usd];
    }
}
