<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Interfaces\PaymentInterface;
use App\Models\Order;

/**
 * Deterministic stand-in until Bakong credentials exist. Its QR cannot be paid.
 */
class MockBakongDriver implements PaymentInterface
{
    public function generateQr(Order $order): array
    {
        return [
            'qr_string' => "MOCK-KHQR|{$order->order_number}|{$order->amount_khr}|KHR",
            'qr_image_url' => null,
            'reference' => $order->order_number,
            'expires_at' => $order->expires_at,
        ];
    }
}
