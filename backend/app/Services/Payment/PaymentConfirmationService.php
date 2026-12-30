<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Enums\TransactionStatus;
use App\Jobs\FulfillOrderJob;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\Orders\OrderNotificationService;
use App\Services\Orders\OrderService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only place that turns a payment into an order change. The polling and the webhook of AnajakPay both use it.
 */
class PaymentConfirmationService
{
    public const array CURRENCIES = ['USD', 'KHR'];

    private const int FOUND_IN_TIME_MINUTES = 15;

    public function __construct(
        private readonly PaymentAlertService $alerts,
        private readonly PaymentMismatchService $mismatches,
        private readonly OrderNotificationService $notifications,
    ) {}

    /**
     * For a gateway that does not say when the customer paid. An expired QR takes no money, so a payment that is found soon
     * after the expiry was made in time. One that is found later counts as late, and an admin decides.
     */
    public static function assumedPaidAt(Order $order): CarbonInterface
    {
        return now()->subMinutes(self::FOUND_IN_TIME_MINUTES)->greaterThan($order->expires_at)
            ? now()
            : now()->min($order->expires_at);
    }

    /**
     * Record a payment that the gateway confirmed. Every payment for a known order is stored.
     *
     * The caller must have proof that the payment is real, which is an answer from the gateway.
     *
     * @param  array<string, mixed>  $payload  external_ref, amount, currency, transaction_hash, md5_hash, and paid_at when the
     *                                         gateway says it
     * @param  array<string, mixed>  $raw  stored as raw_payload; must contain transaction_hash
     * @return array{status: 'ok'|'not_found'|'invalid', handled_case: string}
     */
    public function confirm(array $payload, array $raw): array
    {
        if (! $this->isUsable($payload)) {
            Log::warning('payment.confirm.invalid_payload', ['external_ref' => $payload['external_ref'] ?? null]);

            return ['status' => 'invalid', 'handled_case' => 'invalid_payload'];
        }

        $payload['amount'] = number_format((float) $payload['amount'], 2, '.', '');
        $orderId = Order::where('order_number', $payload['external_ref'])->value('id');

        if ($orderId === null) {
            Log::warning('payment.confirm.unknown_order', $this->alerts->details($payload));
            $this->alerts->sendOncePerMinute(
                "unknown-order:{$payload['external_ref']}",
                AdminAlert::UnknownOrder,
                $payload,
            );

            return ['status' => 'not_found', 'handled_case' => 'unknown_order'];
        }

        // Jobs are queued before the commit on purpose. When queueing fails, everything rolls back and the payment
        // is confirmed again later. FulfillOrderJob starts by locking the order row, so it waits for this commit.
        // Only the message about a paid order is queued after the commit, because it must never undo a payment.
        $case = DB::transaction(fn (): string => $this->record((int) $orderId, $payload, $raw));

        return ['status' => 'ok', 'handled_case' => $case];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isUsable(array $payload): bool
    {
        foreach (['external_ref', 'transaction_hash', 'md5_hash'] as $field) {
            if (! is_string($payload[$field] ?? null) || $payload[$field] === '') {
                return false;
            }
        }

        return in_array($payload['currency'] ?? null, self::CURRENCIES, true)
            && is_numeric($payload['amount'] ?? null)
            && $payload['amount'] > 0;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function record(int $orderId, array $payload, array $raw): string
    {
        $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
        $first = Transaction::where('external_ref', $order->order_number)->first();

        if ($first !== null) {
            return $this->recordRepeatedPayment($order, $first, $payload, $raw);
        }

        if ($this->wasPaidBeforeItExpired($order, $payload)) {
            return $this->recordPayment($order, $payload, $raw);
        }

        return match ($order->status) {
            // Nobody has marked the order as expired yet, for example while the scheduler was down.
            OrderStatus::PendingPayment => $this->wasPaidAfterItExpired($order, $payload)
                ? $this->recordLatePayment($order, $payload, $raw)
                : $this->recordPayment($order, $payload, $raw),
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
     * The customer did everything right, and only we heard about it late, for example after an outage of the gateway.
     *
     * @param  array<string, mixed>  $payload
     */
    private function wasPaidBeforeItExpired(Order $order, array $payload): bool
    {
        return $order->status === OrderStatus::Failed
            && $order->failure_reason === OrderService::REASON_PAYMENT_EXPIRED
            && ($payload['paid_at'] ?? null)?->lessThanOrEqualTo($order->expires_at) === true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function wasPaidAfterItExpired(Order $order, array $payload): bool
    {
        return ($payload['paid_at'] ?? null)?->greaterThan($order->expires_at) === true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function recordPayment(Order $order, array $payload, array $raw): string
    {
        if (! $this->amountMatches($order, $payload)) {
            $this->createTransaction($order, $order->order_number, TransactionStatus::AmountMismatch, $payload, $raw);
            $order->update([
                'status' => OrderStatus::ManualReview,
                'failure_reason' => TransactionStatus::AmountMismatch->value,
                'paid_at' => now(),
            ]);
            $this->mismatches->flag($order, $this->describeWrongAmount($order, $payload));
            $this->alerts->send(AdminAlert::AmountMismatch, $payload, $this->expected($order, $payload));

            return TransactionStatus::AmountMismatch->value;
        }

        $this->createTransaction($order, $order->order_number, TransactionStatus::Verified, $payload, $raw);
        $order->update(['status' => OrderStatus::Paid, 'failure_reason' => null, 'paid_at' => now()]);
        FulfillOrderJob::dispatch($order);
        $this->notifications->paid($order);

        return OrderStatus::Paid->value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function recordLatePayment(Order $order, array $payload, array $raw): string
    {
        $keepsReason = $order->status === OrderStatus::ManualReview && $order->failure_reason !== null;

        $this->createTransaction($order, $order->order_number, TransactionStatus::LatePayment, $payload, $raw);
        $order->update([
            'status' => OrderStatus::ManualReview,
            'failure_reason' => $keepsReason ? $order->failure_reason : TransactionStatus::LatePayment->value,
            'paid_at' => $order->paid_at ?? now(),
        ]);

        if (! $this->amountMatches($order, $payload)) {
            $this->mismatches->flag($order, $this->describeWrongAmount($order, $payload));
        }

        $this->alerts->send(AdminAlert::LatePayment, $payload, $this->expected($order, $payload));

        return TransactionStatus::LatePayment->value;
    }

    /**
     * The same order_number arrives as external_ref every time, so only transaction_hash can tell
     * a repeated confirmation apart from a customer who paid the same QR twice.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function recordRepeatedPayment(Order $order, Transaction $first, array $payload, array $raw): string
    {
        $reference = "{$order->order_number}:{$payload['transaction_hash']}";

        if (($first->raw_payload['transaction_hash'] ?? null) === $payload['transaction_hash']
            || Transaction::where('external_ref', $reference)->exists()) {
            return 'already_processed';
        }

        return $this->recordDuplicatePayment($order, $reference, $payload, $raw);
    }

    /**
     * Nothing was due any more, so the whole amount is too much. The order keeps its status: its delivery goes on.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $raw
     */
    private function recordDuplicatePayment(Order $order, string $reference, array $payload, array $raw): string
    {
        $this->createTransaction($order, $reference, TransactionStatus::DuplicatePayment, $payload, $raw);
        $this->mismatches->flag(
            $order,
            "Received another payment of {$payload['amount']} {$payload['currency']} (transaction {$payload['transaction_hash']}).",
        );
        $this->alerts->send(AdminAlert::DuplicatePayment, $payload);

        return TransactionStatus::DuplicatePayment->value;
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
            'gateway' => $order->payment_method,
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
        return $payload['amount'] === $this->amountDue($order, $payload['currency']);
    }

    private function amountDue(Order $order, string $currency): string
    {
        return number_format((float) ($currency === 'KHR' ? $order->amount_khr : $order->amount_usd), 2, '.', '');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function describeWrongAmount(Order $order, array $payload): string
    {
        return "Received {$payload['amount']} {$payload['currency']} instead of "
            ."{$this->amountDue($order, $payload['currency'])} {$payload['currency']} (transaction {$payload['transaction_hash']}).";
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{expected: string}
     */
    private function expected(Order $order, array $payload): array
    {
        return ['expected' => "{$this->amountDue($order, $payload['currency'])} {$payload['currency']}"];
    }
}
