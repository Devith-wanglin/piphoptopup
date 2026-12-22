<?php

declare(strict_types=1);

namespace App\Services\Payment;

class ExchangeRateService
{
    /**
     * Convert a USD price to KHR, rounded to the nearest 100 riel.
     */
    public function usdToKhr(string $usd): int
    {
        $khr = (float) $usd * (float) config('services.bakong.exchange_rate');

        return (int) round($khr / 100) * 100;
    }
}
