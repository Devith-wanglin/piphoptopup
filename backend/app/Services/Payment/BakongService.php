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
use App\Services\Payments\Drivers\AbaPayWayDriver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;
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
     * The driver of ABA Pay, never a value of BAKONG_DRIVER. With its own name, a problem of ABA Pay does not hide or pause the
     * Bakong KHQR.
     */
    public const string PAYWAY = 'payway';

    /**
     * @var array<string, class-string<PaymentInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockBakongDriver::class,
        'real' => RealBakongDriver::class,
        self::ANAJAKPAY => AnajakPayDriver::class,
        self::PAYWAY => AbaPayWayDriver::class,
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

        // Whichever gateway makes the other QRs.
        if ($driver !== 'mock' && $order->payment_method === PaymentMethod::AbaKhqr->value) {
            $driver = self::PAYWAY;
        }

        try {
            $problem = $driver === self::PAYWAY ? $this->payWayProblem() : null;

            if ($problem !== null) {
                throw new RuntimeException($problem);
            }

            $payment = $this->driver($driver, $order)->generateQr($order);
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
            return $this->driver($driver, $order)->verifyTransaction($order, $isCustomerWaiting);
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
        return $choice === PaymentMethod::BakongKhqr
            || config('services.bakong.driver') === 'mock'
            || $this->payWayProblem() === null;
    }

    /**
     * An order stays with the gateway that made its QR, also when BAKONG_DRIVER or ABA_DRIVER changes while customers are paying.
     */
    public function driverOf(Order $order): string
    {
        $driver = (string) config('services.bakong.driver');

        return match (true) {
            $order->payment_method === self::ANAJAKPAY => self::ANAJAKPAY,
            $order->payment_method === PaymentMethod::AbaKhqr->value => $driver === 'mock' && MockBakongDriver::made($order)
                ? $driver
                : self::PAYWAY,
            $driver === self::ANAJAKPAY => 'real',
            default => $driver,
        };
    }

    /**
     * Why an order can count as paid without real money, or null when it cannot. A supplier that takes real money must not get
     * such an order. Without an order, this is about the orders to come.
     */
    public static function testMoneyReason(?Order $order): ?string
    {
        return match (true) {
            $order !== null && self::isPaidInPayWaySandbox($order) => 'this order was paid in the sandbox of PayWay',
            // The mock never checks the payment of these two, also when BAKONG_DRIVER is mock now.
            $order?->payment_method === self::ANAJAKPAY, self::hasQrOfPayWay($order) => null,
            config('services.bakong.driver') === 'mock' => 'BAKONG_DRIVER is mock',
            default => null,
        };
    }

    /**
     * The payment remembers the sandbox. Otherwise its orders would count as paid with real money as soon as PAYWAY_BASE_URL is the
     * real address.
     */
    public static function isPaidInPayWaySandbox(Order $order): bool
    {
        return self::hasQrOfPayWay($order)
            && (AbaPayWayDriver::isSandbox() || $order->transactions()->where('raw_payload->raw->sandbox', true)->exists());
    }

    private static function hasQrOfPayWay(?Order $order): bool
    {
        return $order?->payment_method === PaymentMethod::AbaKhqr->value && ! MockBakongDriver::made($order);
    }

    /**
     * The hash that identifies the QR of an order at Bakong.
     */
    public function transactionMd5(Order $order): string
    {
        return md5((string) $order->qr_string);
    }

    /**
     * Why PayWay must not take new payments, or null when it can.
     */
    private function payWayProblem(): ?string
    {
        $missing = Arr::first(
            ['merchant_id', 'api_key', 'callback_url'],
            fn (string $setting): bool => blank(config("services.payway.{$setting}")),
        );

        return match (true) {
            config('services.aba.driver') !== self::PAYWAY => 'ABA Pay is off, because ABA_DRIVER is not payway.',
            $missing !== null => 'PAYWAY_'.strtoupper($missing).' is not set.',
            app()->environment('production') && AbaPayWayDriver::isSandbox() => 'PAYWAY_BASE_URL is the sandbox, which takes no real money.',
            default => null,
        };
    }

    /**
     * @throws PaymentUnavailableException
     */
    private function driver(string $driver, Order $order): PaymentInterface
    {
        // A mock QR cannot be paid, and the mock check reports unpaid orders as paid.
        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('bakong.mock_driver_in_production');

            throw new PaymentUnavailableException;
        }

        // As a value of BAKONG_DRIVER, payway would ask PayWay about the Bakong KHQRs, and it knows none of them.
        $isWrongPayWay = $driver === self::PAYWAY && $order->payment_method !== PaymentMethod::AbaKhqr->value;

        if ($isWrongPayWay || ! isset(self::DRIVERS[$driver])) {
            $error = new RuntimeException("Bakong driver [{$driver}] does not exist.");
            report($error);

            throw new PaymentUnavailableException($error);
        }

        return $this->container->make(self::DRIVERS[$driver]);
    }
}
