<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\OrderStatus;
use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentGatewayException;
use App\Models\Order;
use App\Services\Orders\OrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymentPollingService
{
    private const int BATCH_SIZE = 50;

    private const int GRACE_MINUTES = 15;

    private const string CURSOR_KEY = 'payments.poll.cursor';

    private const int CURSOR_SECONDS = 3600;

    public function __construct(
        private readonly BakongService $bakong,
        private readonly PaymentConfirmationService $confirmation,
        private readonly OrderService $orders,
        private readonly PaymentAlertService $alerts,
    ) {}

    /**
     * Ask the gateway about unpaid orders until 15 minutes after their expiry, and confirm those that were paid.
     * An expired order that was paid becomes a late payment in manual review.
     *
     * @return array{checked: int, confirmed: int, errors: int}
     */
    public function pollPending(): array
    {
        $this->orders->expireOverdue();
        $summary = ['checked' => 0, 'confirmed' => 0, 'errors' => 0];

        foreach ($this->nextBatch() as $order) {
            $summary['checked']++;

            try {
                $summary['confirmed'] += $this->checkOrder($order) ? 1 : 0;
            } catch (Throwable $e) {
                $summary['errors']++;
                Log::warning('payments.poll.failed', [
                    'order_number' => $order->order_number,
                    'error' => $e->getMessage(),
                ]);

                if ($e instanceof PaymentAccessDeniedException) {
                    // A problem with the alert must not stop the polling.
                    rescue(fn () => $this->alerts->sendAccessDenied());
                }

                // Every further order would fail too, each after up to 3 tries of 10 seconds.
                if ($e instanceof PaymentGatewayException) {
                    break;
                }
            }
        }

        return $summary;
    }

    /**
     * Oldest orders first. Each run continues where the last one stopped, because otherwise 50 abandoned
     * orders would keep every newer order from being checked until they expire.
     *
     * @return Collection<int, Order>
     */
    private function nextBatch(): Collection
    {
        $orders = Order::where('expires_at', '>', now()->subMinutes(self::GRACE_MINUTES))
            ->where(fn (Builder $unpaid): Builder => $unpaid
                ->where('status', OrderStatus::PendingPayment)
                ->orWhere(fn (Builder $expired): Builder => $expired
                    ->where('status', OrderStatus::Failed)
                    ->where('failure_reason', OrderService::REASON_PAYMENT_EXPIRED)))
            ->whereNotNull('qr_string')
            ->where('id', '>', (int) Cache::get(self::CURSOR_KEY, 0))
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->get();

        $reachedTheEnd = $orders->count() < self::BATCH_SIZE;
        Cache::put(self::CURSOR_KEY, $reachedTheEnd ? 0 : $orders->last()->id, self::CURSOR_SECONDS);

        return $orders;
    }

    private function checkOrder(Order $order): bool
    {
        $md5Hash = $this->bakong->transactionMd5($order);
        $result = $this->bakong->checkTransactionByMd5($md5Hash);

        if (! $result['found']) {
            return false;
        }

        // The hash already identifies the order. The gateway may use external_ref for its own reference,
        // so that value is only kept in raw_payload.
        $payment = [
            'amount' => $result['amount'],
            'currency' => $result['currency'],
            'transaction_hash' => $result['transaction_hash'],
            'md5_hash' => $md5Hash,
        ];
        $confirmation = $this->confirmation->confirm(
            ['external_ref' => $order->order_number, ...$payment],
            ['source' => 'polling', 'external_ref' => $result['external_ref'], ...$payment, 'raw' => $result['raw']],
        );

        Log::info('payments.poll.found', ['order_number' => $order->order_number, ...$confirmation]);

        return $confirmation['status'] === 'ok';
    }
}
