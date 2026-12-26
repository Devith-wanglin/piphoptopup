<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentUnavailableException;
use App\Exceptions\UnreadablePaymentException;
use App\Interfaces\PaymentInterface;
use App\Models\Order;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class BakongService implements PaymentInterface
{
    /**
     * The name of the driver, and of the payment method of its orders. Both other drivers are "bakong" there.
     */
    public const string ANAJAKPAY = 'anajakpay';

    /**
     * @var array<string, class-string<PaymentInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockBakongDriver::class,
        'real' => RealBakongDriver::class,
        self::ANAJAKPAY => AnajakPayDriver::class,
    ];

    public function __construct(
        private readonly Container $container,
        private readonly PaymentAlertService $alerts,
    ) {}

    /**
     * @throws PaymentUnavailableException
     */
    public function generateQr(Order $order): array
    {
        $driver = (string) config('services.bakong.driver');

        try {
            $payment = $this->driver($driver)->generateQr($order);
        } catch (Throwable $e) {
            report($e);
            rescue(fn () => $this->alerts->sendGatewayProblem($driver, $e));

            throw new PaymentUnavailableException($e);
        }

        Log::info('bakong.generate_qr', ['order_number' => $order->order_number]);

        return $payment;
    }

    public function verifyTransaction(Order $order, bool $isCustomerWaiting = false): array
    {
        $driver = $this->driverOf($order);

        try {
            return $this->driver($driver)->verifyTransaction($order, $isCustomerWaiting);
        } catch (Throwable $e) {
            // While a customer waits, there is only one short try. That can fail without a real problem.
            if (! $isCustomerWaiting || $e instanceof PaymentAccessDeniedException) {
                // A problem with the alert must not stop the polling.
                rescue(fn () => $e instanceof UnreadablePaymentException
                    ? $this->alerts->sendUnreadablePayment($order, $e)
                    : $this->alerts->sendGatewayProblem($driver, $e));
            }

            throw $e;
        }
    }

    /**
     * What orders.payment_method says about a new order.
     */
    public function paymentMethod(): string
    {
        return config('services.bakong.driver') === self::ANAJAKPAY ? self::ANAJAKPAY : 'bakong';
    }

    /**
     * An order stays with the gateway that made its QR, also when BAKONG_DRIVER changes while customers are paying.
     */
    public function driverOf(Order $order): string
    {
        $driver = (string) config('services.bakong.driver');

        return match (true) {
            $order->payment_method === self::ANAJAKPAY => self::ANAJAKPAY,
            $driver === self::ANAJAKPAY => 'real',
            default => $driver,
        };
    }

    /**
     * The hash that identifies the QR of an order at Bakong. It is not the webhook signature.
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
    private function driver(string $driver): PaymentInterface
    {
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
