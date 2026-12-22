<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Enums\TransactionStatus;
use App\Exceptions\InvalidWebhookSignatureException;
use App\Exceptions\OrderNotFoundException;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class BakongWebhookService
{
    public function __construct(private readonly BakongService $bakong) {}

    /**
     * Record a payment confirmation. Every payment with a valid signature and a known order is stored.
     *
     * @param  array<string, mixed>  $payload  validated fields
     * @param  array<string, mixed>  $raw  payload as received
     *
     * @throws InvalidWebhookSignatureException
     * @throws OrderNotFoundException
     */
    public function handle(array $payload, array $raw): void
    {
        $payload['amount'] = number_format((float) $payload['amount'], 2, '.', '');

        if (! $this->bakong->verifyWebhook($payload)) {
            Log::warning('bakong.webhook.invalid_signature', $this->alertDetails($payload));
            $this->alertOncePerMinute('invalid-signature', AdminAlert::InvalidSignature, $payload);

            throw new InvalidWebhookSignatureException;
        }

        $orderId = Order::where('order_number', $payload['external_ref'])->value('id');

        if ($orderId === null) {
            Log::warning('bakong.webhook.unknown_order', $this->alertDetails($payload));
            $this->alertOncePerMinute("unknown-order:{$payload['external_ref']}", AdminAlert::UnknownOrder, $payload);

            throw new OrderNotFoundException;
        }

        // Jobs are queued before the commit on purpose. When queueing fails, everything rolls back and the gateway
        // sends the webhook again. FulfillOrderJob starts by locking the order row, so it waits for this commit.
        DB::transaction(fn () => $this->record((int) $orderId, $payload, $raw));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function record(int $orderId, array $payload, array $raw): void
    {
        $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
        $first = Transaction::where('external_ref', $order->order_number)->first();

        if ($first !== null) {
            $this->recordRepeatedPayment($order, $first, $payload, $raw);

            return;
        }

        match ($order->status) {
            OrderStatus::PendingPayment => $this->recordPayment($order, $payload, $raw),
            OrderStatus::Failed, OrderStatus::ManualReview => $this->recordLatePayment($order, $payload, $raw),
            OrderStatus::Paid, OrderStatus::Processing, OrderStatus::Completed => $this->recordDuplicatePayment(
                $order,
                $order->order_number,
                $payload,
                $raw,
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function recordPayment(Order $order, array $payload, array $raw): void
    {
        if (! $this->amountMatches($order, $payload)) {
            $this->createTransaction($order, $order->order_number, TransactionStatus::AmountMismatch, $payload, $raw);
            $order->update([
                'status' => OrderStatus::ManualReview,
                'failure_reason' => TransactionStatus::AmountMismatch->value,
                'paid_at' => now(),
            ]);
            NotifyAdminJob::dispatch(AdminAlert::AmountMismatch, $this->alertDetails($payload));

            return;
        }

        $this->createTransaction($order, $order->order_number, TransactionStatus::Verified, $payload, $raw);
        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        FulfillOrderJob::dispatch($order);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function recordLatePayment(Order $order, array $payload, array $raw): void
    {
        $keepsReason = $order->status === OrderStatus::ManualReview && $order->failure_reason !== null;

        $this->createTransaction($order, $order->order_number, TransactionStatus::LatePayment, $payload, $raw);
        $order->update([
            'status' => OrderStatus::ManualReview,
            'failure_reason' => $keepsReason ? $order->failure_reason : TransactionStatus::LatePayment->value,
            'paid_at' => $order->paid_at ?? now(),
        ]);
        NotifyAdminJob::dispatch(AdminAlert::LatePayment, $this->alertDetails($payload));
    }

    /**
     * The gateway sends order_number as external_ref every time, so only transaction_hash can tell
     * a repeated webhook apart from a customer who paid the same QR twice.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function recordRepeatedPayment(Order $order, Transaction $first, array $payload, array $raw): void
    {
        if (($first->raw_payload['transaction_hash'] ?? null) === $payload['transaction_hash']) {
            return;
        }

        $reference = "{$order->order_number}:{$payload['transaction_hash']}";

        if (Transaction::where('external_ref', $reference)->doesntExist()) {
            $this->recordDuplicatePayment($order, $reference, $payload, $raw);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function recordDuplicatePayment(Order $order, string $reference, array $payload, array $raw): void
    {
        $this->createTransaction($order, $reference, TransactionStatus::DuplicatePayment, $payload, $raw);
        NotifyAdminJob::dispatch(AdminAlert::DuplicatePayment, $this->alertDetails($payload));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function createTransaction(
        Order $order,
        string $reference,
        TransactionStatus $status,
        array $payload,
        array $raw,
    ): void {
        $order->transactions()->create([
            'gateway' => 'bakong',
            'md5_hash' => $payload['md5_hash'],
            'external_ref' => $reference,
            'amount' => $payload['amount'],
            'currency' => $payload['currency'],
            'status' => $status,
            'raw_payload' => $raw,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function amountMatches(Order $order, array $payload): bool
    {
        $expected = $payload['currency'] === 'KHR' ? $order->amount_khr : $order->amount_usd;

        return $payload['amount'] === number_format((float) $expected, 2, '.', '');
    }

    /**
     * Keeps repeated bad requests from flooding the admin.
     *
     * @param  array<string, mixed>  $payload
     */
    private function alertOncePerMinute(string $key, AdminAlert $alert, array $payload): void
    {
        RateLimiter::attempt(
            "admin-alert:{$key}",
            1,
            fn () => NotifyAdminJob::dispatch($alert, $this->alertDetails($payload)),
            60,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function alertDetails(array $payload): array
    {
        return [
            'order_number' => $payload['external_ref'],
            'amount' => "{$payload['amount']} {$payload['currency']}",
            'transaction_hash' => $payload['transaction_hash'],
        ];
    }
}
