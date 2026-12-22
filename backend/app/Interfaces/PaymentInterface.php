<?php

declare(strict_types=1);

namespace App\Interfaces;

use App\Models\Order;
use Carbon\CarbonInterface;

interface PaymentInterface
{
    /**
     * Generate a payment QR for an order that may not be saved yet.
     * Any exception thrown means that the gateway is unavailable.
     *
     * @return array{qr_string: string, qr_image_url: string|null, reference: string, expires_at: CarbonInterface}
     */
    public function generateQr(Order $order): array;
}
