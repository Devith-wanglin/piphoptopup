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

    /**
     * Compare md5_hash with md5("external_ref|amount|currency|secret"), where amount always has 2 decimals.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyWebhook(array $payload): bool
    {
        $secret = (string) config('services.bakong.webhook_secret');

        // Without a secret anyone could compute a valid signature.
        if ($secret === '') {
            Log::critical('bakong.webhook.secret_not_configured');

            return false;
        }

        $expected = md5(implode('|', [
            $payload['external_ref'],
            number_format((float) $payload['amount'], 2, '.', ''),
            $payload['currency'],
            $secret,
        ]));

        return hash_equals($expected, $payload['md5_hash']);
    }
}
