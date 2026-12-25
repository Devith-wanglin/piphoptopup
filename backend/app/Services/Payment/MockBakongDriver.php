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
    public function generateQr(Order $order): array
    {
        return [
            'qr_string' => "MOCK-KHQR|{$order->order_number}|{$order->amount_khr}|KHR",
            'qr_image_url' => null,
            'reference' => $order->order_number,
            'expires_at' => $order->expires_at,
        ];
    }

    public function checkTransactionByMd5(string $md5Hash, bool $isCustomerWaiting = false): array
    {
        $qrString = config('services.bakong.mock_paid') ? $this->findUnpaidQr($md5Hash) : null;

        if ($qrString === null) {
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

        [, $orderNumber, $amount, $currency] = explode('|', $qrString);

        return [
            'found' => true,
            'external_ref' => $orderNumber,
            'amount' => $amount,
            'currency' => $currency,
            'transaction_hash' => hash('sha256', $md5Hash),
            'paid_at' => null,
            'raw' => ['mock' => true],
        ];
    }

    private function findUnpaidQr(string $md5Hash): ?string
    {
        return Order::whereIn('status', [OrderStatus::PendingPayment, OrderStatus::Failed])
            ->where('qr_string', 'like', 'MOCK-KHQR|%')
            ->pluck('qr_string')
            ->first(fn (string $qrString): bool => md5($qrString) === $md5Hash);
    }
}
