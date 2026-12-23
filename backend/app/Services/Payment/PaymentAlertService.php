<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\AdminAlert;
use App\Jobs\NotifyAdminJob;
use Illuminate\Support\Facades\RateLimiter;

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
     * The polling runs every 10 seconds, but one message per hour is enough until the access works again.
     */
    public function sendAccessDenied(): void
    {
        RateLimiter::attempt(
            'admin-alert:payment-access-denied',
            1,
            fn () => NotifyAdminJob::dispatch(AdminAlert::PaymentAccessDenied),
            3600,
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
