<?php

declare(strict_types=1);

namespace App\Interfaces;

use App\Models\Order;
use Carbon\CarbonInterface;

/**
 * Any exception thrown by a method means that the gateway is unavailable.
 */
interface PaymentInterface
{
    /**
     * Generate a payment QR for an order that may not be saved yet.
     *
     * @return array{qr_string: string, qr_image_url: string|null, reference: string, expires_at: CarbonInterface}
     */
    public function generateQr(Order $order): array;

    /**
     * Ask the gateway whether a QR was paid. The hash is the MD5 of the full QR string.
     * All fields except raw are null when no payment was found. paid_at is the time at the bank, or null when it is unknown.
     *
     * @param  bool  $isCustomerWaiting  answer or throw within a few seconds, without trying again
     * @return array{found: bool, external_ref: string|null, amount: string|null, currency: string|null, transaction_hash: string|null, paid_at: CarbonInterface|null, raw: array<string, mixed>}
     */
    public function checkTransactionByMd5(string $md5Hash, bool $isCustomerWaiting = false): array;
}
