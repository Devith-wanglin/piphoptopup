<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\OrderStatus;
use App\Interfaces\PaymentInterface;
use App\Models\Order;

/**
 * Deterministic stand-in until Bakong credentials exist. Its QR cannot be paid.
 *
 * It reports the QR of every pending or failed order as paid, or none when BAKONG_MOCK_PAID is false.
 */
class MockBakongDriver implements PaymentInterface
{
    public static function made(Order $order): bool
    {
        return str_starts_with((string) $order->qr_string, 'MOCK-KHQR|');
    }

    public function generateQr(Order $order): array
    {
        return [
            'qr_string' => "MOCK-KHQR|{$order->order_number}|{$order->amount_khr}|KHR",
            'qr_image_url' => null,
            'reference' => $order->order_number,
            'expires_at' => $order->expires_at,
        ];
    }

    public function verifyTransaction(Order $order, bool $isCustomerWaiting = false): array
    {
        if (! config('services.bakong.mock_paid') || ! $this->isUnpaidMock($order)) {
            return [
                'found' => false,
                'external_ref' => null,
                'amount' => null,
                'currency' => null,
                'transaction_hash' => null,
                'paid_at' => null,
                'raw' => ['mock' => true],
            ];
        }

        [, $orderNumber, $amount, $currency] = explode('|', $order->qr_string);

        return [
            'found' => true,
            'external_ref' => $orderNumber,
            'amount' => $amount,
            'currency' => $currency,
            'transaction_hash' => hash('sha256', md5($order->qr_string)),
            'paid_at' => null,
            'raw' => ['mock' => true],
        ];
    }

    private function isUnpaidMock(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::PendingPayment, OrderStatus::Failed], true)
            && self::made($order);
    }
}
