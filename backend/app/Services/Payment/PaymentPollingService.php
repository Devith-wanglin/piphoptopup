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

    private const int LIMIT_HOURS = 24;

    private const string CURSOR_KEY = 'payments.poll.cursor';

    private const int CURSOR_SECONDS = 3600;

    private const string PAUSE_KEY = 'payments.check-now.paused';

    private const int PAUSE_SECONDS = 30;

    private const int CHECK_NOW_SECONDS = 5;

    public function __construct(
        private readonly BakongService $bakong,
        private readonly PaymentConfirmationService $confirmation,
        private readonly OrderService $orders,
        private readonly PaymentAlertService $alerts,
    ) {}

    /**
     * Ask the gateway about unpaid orders, also for some time after their expiry, and confirm those that were paid.
     * An order that was paid after its expiry becomes a late payment in manual review.
     *
     * @return array{checked: int, confirmed: int, errors: int}
     */
    public function pollPending(): array
    {
        $this->orders->expireOverdue();
        $summary = ['checked' => 0, 'confirmed' => 0, 'errors' => 0];

        $orders = $this->nextBatch();

        foreach ($orders as $order) {
            $summary['checked']++;

            try {
                $summary['confirmed'] += $this->checkOrder($order) ? 1 : 0;
            } catch (Throwable $e) {
                $summary['errors']++;
                $this->reportFailure($order, $e);

                // Every further order would fail too, each after up to 3 tries of 10 seconds. The next run starts with the
                // next order, in case it is only this one that fails.
                if ($e instanceof PaymentGatewayException) {
                    if (! $order->is($orders->last())) {
                        Cache::put(self::CURSOR_KEY, $order->id, self::CURSOR_SECONDS);
                    }

                    break;
                }
            }
        }

        return $summary;
    }

    /**
     * Ask the gateway about one order while its customer is looking at it, so that a payment is found within seconds even
     * without a scheduler. Whatever the gateway does, the customer still gets the status of the order.
     */
    public function checkNow(string $publicToken): void
    {
        // The mock would report every order as paid.
        if (config('services.bakong.driver') !== 'real' || Cache::has(self::PAUSE_KEY)) {
            return;
        }

        $order = $this->unpaid()->where('public_token', $publicToken)->first();

        // The page asks every 3 seconds, and a customer can have it open more than once.
        if ($order === null || ! Cache::add("payments.check-now.{$order->id}", true, self::CHECK_NOW_SECONDS)) {
            return;
        }

        try {
            $this->checkOrder($order, isCustomerWaiting: true);
        } catch (Throwable $e) {
            $this->reportFailure($order, $e);

            // Every waiting customer blocks a PHP process until the timeout, so a gateway that is down could stop the shop.
            if ($e instanceof PaymentGatewayException) {
                Cache::put(self::PAUSE_KEY, true, self::PAUSE_SECONDS);
            }
        }
    }

    /**
     * Oldest orders first. Each run continues where the last one stopped, because otherwise 50 abandoned
     * orders would keep every newer order from being checked until they expire.
     *
     * @return Collection<int, Order>
     */
    private function nextBatch(): Collection
    {
        $orders = $this->unpaid()
            ->where('id', '>', (int) Cache::get(self::CURSOR_KEY, 0))
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->get();

        $reachedTheEnd = $orders->count() < self::BATCH_SIZE;
        Cache::put(self::CURSOR_KEY, $reachedTheEnd ? 0 : $orders->last()->id, self::CURSOR_SECONDS);

        return $orders;
    }

    /**
     * The orders whose payment can still be found. The 15 minutes after the expiry only start when the gateway has said that
     * the order is not paid. Otherwise a customer who paid while the gateway was down would lose the money.
     *
     * @return Builder<Order>
     */
    private function unpaid(): Builder
    {
        return Order::where('expires_at', '>', now()->subHours(self::LIMIT_HOURS))
            ->where(fn (Builder $unanswered): Builder => $unanswered
                ->whereNull('unpaid_confirmed_at')
                ->orWhere('unpaid_confirmed_at', '>', now()->subMinutes(self::GRACE_MINUTES)))
            ->where(fn (Builder $unpaid): Builder => $unpaid
                ->where('status', OrderStatus::PendingPayment)
                ->orWhere(fn (Builder $expired): Builder => $expired
                    ->where('status', OrderStatus::Failed)
                    ->where('failure_reason', OrderService::REASON_PAYMENT_EXPIRED)))
            ->whereNotNull('qr_string');
    }

    private function reportFailure(Order $order, Throwable $e): void
    {
        Log::warning('payments.poll.failed', [
            'order_number' => $order->order_number,
            'error' => ($e->getPrevious() ?? $e)->getMessage(),
        ]);

        if ($e instanceof PaymentAccessDeniedException) {
            // A problem with the alert must not stop the polling.
            rescue(fn () => $this->alerts->sendAccessDenied());
        }
    }

    private function checkOrder(Order $order, bool $isCustomerWaiting = false): bool
    {
        $md5Hash = $this->bakong->transactionMd5($order);
        $result = $this->bakong->checkTransactionByMd5($md5Hash, $isCustomerWaiting);

        if (! $result['found']) {
            if ($order->expires_at->isPast() && $order->unpaid_confirmed_at === null) {
                $order->update(['unpaid_confirmed_at' => now()]);
            }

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
            ['external_ref' => $order->order_number, 'paid_at' => $result['paid_at'] ?? null, ...$payment],
            ['source' => 'polling', 'external_ref' => $result['external_ref'], ...$payment, 'raw' => $result['raw']],
        );

        Log::info('payments.poll.found', ['order_number' => $order->order_number, ...$confirmation]);

        return $confirmation['status'] === 'ok';
    }
}
