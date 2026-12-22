<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Interfaces\PaymentInterface;
use App\Models\Order;
use RuntimeException;

/**
 * Real gateway. Not implemented until NBC credentials and the official API document are available.
 */
class BakongDriver implements PaymentInterface
{
    public function generateQr(Order $order): array
    {
        // TODO: build a dynamic KHQR with the merchant ID, amount, order_number and expires_at.
        throw new RuntimeException('Bakong QR generation is not implemented.');
    }

    public function checkTransactionByMd5(string $md5Hash): array
    {
        // TODO: send POST {BAKONG_API_URL}/v1/check_transaction_by_md5 with BAKONG_TOKEN and a short timeout.
        // Confirm the request, the response fields and the limits with the official NBC document first.
        // "Not found" must return found = false. Every other error must throw, so that it is not taken for "unpaid".
        throw new RuntimeException('Bakong transaction check is not implemented.');
    }
}
