<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Services\Payment\BakongService;
use Illuminate\Console\Command;
use Throwable;

/**
 * For a new token or a new server: shows whether payments could be found, without an order and without a payment.
 */
class CheckPaymentGatewayCommand extends Command
{
    protected $signature = 'payments:check-gateway {--aba : Check ABA Pay instead of the Bakong KHQR}';

    protected $description = 'Build a payment QR and ask the payment gateway about it, without saving or paying anything';

    public function handle(BakongService $bakong): int
    {
        // Not a problem of the gateway, so no admin gets an alert about it.
        if ($this->option('aba') && blank(config('services.payway.api_key'))) {
            $this->error('PAYWAY_API_KEY is empty. Paste the API key of PayWay into .env and run this again.');

            return self::FAILURE;
        }

        $order = new Order([
            'order_number' => 'TKH-GATEWAY-CHECK',
            'payment_method' => $bakong->paymentMethod($this->option('aba') ? PaymentMethod::AbaKhqr : PaymentMethod::BakongKhqr),
            'amount_usd' => '0.03',
            'amount_khr' => 100,
            'expires_at' => now()->addMinute(),
        ]);

        try {
            $payment = $bakong->generateQr($order);
            $result = $bakong->verifyTransaction($order->fill([
                'qr_string' => $payment['qr_string'],
                'payment_ref' => $payment['reference'],
            ]));
        } catch (Throwable $e) {
            $this->error('Failed: '.($e->getPrevious() ?? $e)->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'OK: driver %s built a QR of %d characters, and the gateway answered "%s".',
            $bakong->driverOf($order),
            strlen($order->qr_string),
            $result['found'] ? 'paid' : 'not paid',
        ));

        return self::SUCCESS;
    }
}
