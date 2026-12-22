<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\PaymentUnavailableException;
use App\Interfaces\PaymentInterface;
use App\Models\Order;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class BakongService implements PaymentInterface
{
    /**
     * @var array<string, class-string<PaymentInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockBakongDriver::class,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @throws PaymentUnavailableException
     */
    public function generateQr(Order $order): array
    {
        $driver = (string) config('services.bakong.driver');

        // A mock QR cannot be paid, so in production customers would be stuck at checkout.
        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('bakong.generate_qr.mock_driver_in_production');

            throw new PaymentUnavailableException;
        }

        try {
            $class = self::DRIVERS[$driver]
                ?? throw new RuntimeException("Bakong driver [{$driver}] is not implemented.");
            $payment = $this->container->make($class)->generateQr($order);
        } catch (Throwable $e) {
            report($e);

            throw new PaymentUnavailableException($e);
        }

        Log::info('bakong.generate_qr', ['driver' => $driver, 'order_number' => $order->order_number]);

        return $payment;
    }
}
