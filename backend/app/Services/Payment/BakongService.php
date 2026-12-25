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
        'real' => RealBakongDriver::class,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @throws PaymentUnavailableException
     */
    public function generateQr(Order $order): array
    {
        $driver = $this->driver();

        try {
            $payment = $driver->generateQr($order);
        } catch (Throwable $e) {
            report($e);

            throw new PaymentUnavailableException($e);
        }

        Log::info('bakong.generate_qr', ['order_number' => $order->order_number]);

        return $payment;
    }

    public function checkTransactionByMd5(string $md5Hash, bool $isCustomerWaiting = false): array
    {
        return $this->driver()->checkTransactionByMd5($md5Hash, $isCustomerWaiting);
    }

    /**
     * The hash that identifies the QR of an order at the gateway. It is not the webhook signature.
     */
    public function transactionMd5(Order $order): string
    {
        return md5((string) $order->qr_string);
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

    /**
     * @throws PaymentUnavailableException
     */
    private function driver(): PaymentInterface
    {
        $driver = (string) config('services.bakong.driver');

        // A mock QR cannot be paid, and the mock check reports unpaid orders as paid.
        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('bakong.mock_driver_in_production');

            throw new PaymentUnavailableException;
        }

        if (! isset(self::DRIVERS[$driver])) {
            $error = new RuntimeException("Bakong driver [{$driver}] does not exist.");
            report($error);

            throw new PaymentUnavailableException($error);
        }

        return $this->container->make(self::DRIVERS[$driver]);
    }
}
