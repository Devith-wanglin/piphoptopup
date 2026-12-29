<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentMethod;
use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentRateLimitedException;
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
        // Never a value of BAKONG_DRIVER. With its own name, a problem of ABA Pay does not hide or pause the Bakong KHQR.
        PaymentMethod::AbaKhqr->value => AnajakPayDriver::class,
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

        // Only AnajakPay has ABA Pay, whichever gateway makes the other QRs.
        if ($driver !== 'mock' && $order->payment_method === PaymentMethod::AbaKhqr->value) {
            $driver = PaymentMethod::AbaKhqr->value;
        }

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
        } catch (PaymentRateLimitedException $e) {
            throw $e;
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
    public function paymentMethod(PaymentMethod $choice): string
    {
        return match (true) {
            $choice === PaymentMethod::AbaKhqr => $choice->value,
            config('services.bakong.driver') === self::ANAJAKPAY => self::ANAJAKPAY,
            default => 'bakong',
        };
    }

    /**
     * ABA Pay is off until its settings are there, so that customers cannot choose a method that always fails.
     */
    public function isAvailable(PaymentMethod $choice): bool
    {
        $settings = config('services.anajakpay');

        return $choice === PaymentMethod::BakongKhqr
            || config('services.bakong.driver') === 'mock'
            || ($settings['aba_profile_id'] && $settings['aba_secret_key'] && $settings['aba_account_id']);
    }

    /**
     * An order stays with the gateway that made its QR, also when BAKONG_DRIVER changes while customers are paying.
     */
    public function driverOf(Order $order): string
    {
        $driver = (string) config('services.bakong.driver');

        return match (true) {
            $order->payment_method === self::ANAJAKPAY => self::ANAJAKPAY,
            $order->payment_method === PaymentMethod::AbaKhqr->value => $driver === 'mock' && MockBakongDriver::made($order)
                ? $driver
                : PaymentMethod::AbaKhqr->value,
            $driver === self::ANAJAKPAY => 'real',
            default => $driver,
        };
    }

    /**
     * The mock never checks the payment of such an order, also when BAKONG_DRIVER is mock now.
     */
    public static function hasQrOfAnajakPay(?Order $order): bool
    {
        return $order?->payment_method === self::ANAJAKPAY
            || ($order?->payment_method === PaymentMethod::AbaKhqr->value && ! MockBakongDriver::made($order));
    }

    /**
     * The hash that identifies the QR of an order at Bakong.
     */
    public function transactionMd5(Order $order): string
    {
        return md5((string) $order->qr_string);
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
