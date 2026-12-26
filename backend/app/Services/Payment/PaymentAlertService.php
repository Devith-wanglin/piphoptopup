<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\AdminAlert;
use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\UnreadablePaymentException;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class PaymentAlertService
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $extra  further lines of the message
     */
    public function send(AdminAlert $alert, array $payload, array $extra = []): void
    {
        NotifyAdminJob::dispatch($alert, [...$this->details($payload), ...$extra]);
    }

    /**
     * Keeps repeated bad requests from flooding the admin.
     *
     * @param  array<string, mixed>  $payload
     */
    public function sendOncePerMinute(string $key, AdminAlert $alert, array $payload): void
    {
        RateLimiter::attempt("admin-alert:{$key}", 1, fn () => $this->send($alert, $payload), 60);
    }

    /**
     * The polling runs every 10 seconds, but one message per hour and problem is enough until the gateway works again.
     */
    public function sendGatewayProblem(string $gateway, Throwable $e): void
    {
        $alert = $e instanceof PaymentAccessDeniedException ? AdminAlert::PaymentAccessDenied : AdminAlert::PaymentGatewayDown;

        RateLimiter::attempt(
            "admin-alert:{$alert->value}:{$gateway}",
            1,
            fn () => NotifyAdminJob::dispatch($alert, ['gateway' => $gateway, 'error' => ($e->getPrevious() ?? $e)->getMessage()]),
            3600,
        );
    }

    /**
     * This customer may have paid. So every such order has its own message, and only one, although it is asked about for a day.
     */
    public function sendUnreadablePayment(Order $order, UnreadablePaymentException $e): void
    {
        RateLimiter::attempt(
            "admin-alert:unreadable-payment:{$order->order_number}",
            1,
            fn () => NotifyAdminJob::dispatch(
                AdminAlert::UnreadablePayment,
                ['order_number' => $order->order_number, 'error' => $e->getMessage()],
            ),
            86400,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public function details(array $payload): array
    {
        return [
            'order_number' => $payload['external_ref'],
            'amount' => number_format((float) $payload['amount'], 2, '.', '')." {$payload['currency']}",
            'transaction_hash' => $payload['transaction_hash'],
        ];
    }
}
