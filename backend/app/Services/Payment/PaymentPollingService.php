<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentRateLimitedException;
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

    private const string CURSOR_KEY = 'payments.poll.cursor.';

    private const int CURSOR_SECONDS = 3600;

    private const int PAUSE_SECONDS = 30;

    /**
     * How often a waiting customer may ask about the same order. The mock is not here, because it would report every order
     * as paid.
     */
    private const array CHECK_NOW_SECONDS = ['real' => 5, BakongService::ANAJAKPAY => 3, BakongService::PAYWAY => 3];

    /**
     * After the expiry, a payment can only be one that the gateway has heard about late.
     */
    private const int CHECK_EXPIRED_SECONDS = 10;

    private const int UNSIGNED_REPORT_SECONDS = 3;

    public function __construct(
        private readonly BakongService $bakong,
        private readonly PaymentConfirmationService $confirmation,
        private readonly OrderService $orders,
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

        // Each gateway has its own batch. Otherwise 50 orders of one that is down would hold up the orders of the other.
        foreach ([BakongService::ANAJAKPAY, PaymentMethod::AbaKhqr->value, 'bakong'] as $paymentMethod) {
            $orders = $this->nextBatch($paymentMethod);

            foreach ($orders as $order) {
                $summary['checked']++;

                try {
                    $summary['confirmed'] += $this->checkOrder($order) ? 1 : 0;
                } catch (PaymentRateLimitedException) {
                    // Nobody was asked about this order. The next run starts with it.
                    $summary['checked']--;
                    Cache::put(self::CURSOR_KEY.$paymentMethod, $order->id - 1, self::CURSOR_SECONDS);

                    break;
                } catch (Throwable $e) {
                    $summary['errors']++;
                    $this->logFailure($order, $e);

                    if ($e instanceof PaymentGatewayException) {
                        // The next run starts with the next order, in case it is only this one that fails.
                        if (! $order->is($orders->last())) {
                            Cache::put(self::CURSOR_KEY.$paymentMethod, $order->id, self::CURSOR_SECONDS);
                        }

                        // Every further order would fail too, each after up to 3 tries of 10 seconds.
                        break;
                    }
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
        $order = $this->unpaid()->where('public_token', $publicToken)->first();

        if ($order === null) {
            return;
        }

        $gateway = $this->bakong->driverOf($order);
        $pauseKey = "payments.check-now.paused.{$gateway}";

        // The page asks every 3 seconds, and a customer can have it open more than once.
        if (! isset(self::CHECK_NOW_SECONDS[$gateway])
            || Cache::has($pauseKey)
            || ! Cache::add("pay_verify:{$order->id}", true, $order->expires_at->isPast() ? self::CHECK_EXPIRED_SECONDS : self::CHECK_NOW_SECONDS[$gateway])) {
            return;
        }

        try {
            $this->checkOrder($order, isCustomerWaiting: true);
        } catch (PaymentRateLimitedException) {
            // The page asks again.
        } catch (Throwable $e) {
            $this->logFailure($order, $e);

            // Every waiting customer blocks a PHP process until the timeout, so a gateway that is down could stop the shop.
            if ($e instanceof PaymentGatewayException) {
                Cache::put($pauseKey, true, self::PAUSE_SECONDS);
            }
        }
    }

    /**
     * A gateway says that something happened to a payment. That is only a reason to ask it now: an order is never paid
     * because of a webhook alone. The gateway wants the same answer in every case, so nothing is thrown here.
     *
     * @param  string  $paymentMethod  the orders.payment_method of this gateway, which knows nothing about other orders
     */
    public function checkReported(string $paymentRef, string $paymentMethod): void
    {
        $order = Order::where('payment_method', $paymentMethod)->where('payment_ref', $paymentRef)->first();

        if ($order === null) {
            Log::warning("{$paymentMethod}.webhook.unknown_order", ['payment_ref' => $paymentRef]);

            return;
        }

        // The gateway sends some webhooks more than once.
        if (! in_array($order->status, [OrderStatus::PendingPayment, OrderStatus::Failed], true)) {
            return;
        }

        // PayWay signs nothing. Without this limit, anybody with an order could make us ask it until it blocks the whole shop.
        if ($paymentMethod === PaymentMethod::AbaKhqr->value
            && ! Cache::add("payments.reported:{$order->id}", true, self::UNSIGNED_REPORT_SECONDS)) {
            return;
        }

        try {
            $this->checkOrder($order, isCustomerWaiting: true);
        } catch (Throwable $e) {
            $this->logFailure($order, $e);
            // It is not reported again. So the polling must ask about it in every run, also when it counted as unpaid before.
            $order->update(['unpaid_confirmed_at' => null]);
        }
    }

    /**
     * Oldest orders first. Each run continues where the last one stopped, because otherwise 50 abandoned
     * orders would keep every newer order from being checked until they expire.
     *
     * @return Collection<int, Order>
     */
    private function nextBatch(string $paymentMethod): Collection
    {
        $orders = $this->unpaid()
            ->where('payment_method', $paymentMethod)
            ->where('id', '>', (int) Cache::get(self::CURSOR_KEY.$paymentMethod, 0))
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->get();

        $reachedTheEnd = $orders->count() < self::BATCH_SIZE;
        Cache::put(self::CURSOR_KEY.$paymentMethod, $reachedTheEnd ? 0 : $orders->last()->id, self::CURSOR_SECONDS);

        return $paymentMethod === BakongService::ANAJAKPAY ? $orders->concat($this->oneToAskAgain()) : $orders;
    }

    /**
     * AnajakPay asks Bakong itself, so it can hear late about a payment. That is why its "not paid" is not the last word: every
     * run asks again about one of these orders, until 24 hours after the expiry.
     *
     * @return Collection<int, Order>
     */
    private function oneToAskAgain(): Collection
    {
        return $this->withoutPayment()
            ->where('payment_method', BakongService::ANAJAKPAY)
            ->where('unpaid_confirmed_at', '<=', now()->subMinutes(self::GRACE_MINUTES))
            ->inRandomOrder()
            ->limit(1)
            ->get();
    }

    /**
     * The orders to ask about in every run. The 15 minutes after the expiry only start when the gateway has said that the
     * order is not paid. Otherwise a customer who paid while the gateway was down would lose the money.
     *
     * @return Builder<Order>
     */
    private function unpaid(): Builder
    {
        return $this->withoutPayment()
            ->where(fn (Builder $unanswered): Builder => $unanswered
                ->whereNull('unpaid_confirmed_at')
                ->orWhere('unpaid_confirmed_at', '>', now()->subMinutes(self::GRACE_MINUTES)));
    }

    /**
     * @return Builder<Order>
     */
    private function withoutPayment(): Builder
    {
        return Order::where('expires_at', '>', now()->subHours(self::LIMIT_HOURS))
            ->where(fn (Builder $unpaid): Builder => $unpaid
                ->where('status', OrderStatus::PendingPayment)
                ->orWhere(fn (Builder $expired): Builder => $expired
                    ->where('status', OrderStatus::Failed)
                    ->where('failure_reason', OrderService::REASON_PAYMENT_EXPIRED)))
            ->whereNotNull('qr_string');
    }

    private function logFailure(Order $order, Throwable $e): void
    {
        Log::warning('payments.poll.failed', [
            'order_number' => $order->order_number,
            'error' => ($e->getPrevious() ?? $e)->getMessage(),
        ]);
    }

    private function checkOrder(Order $order, bool $isCustomerWaiting = false): bool
    {
        $result = $this->bakong->verifyTransaction($order, $isCustomerWaiting);

        if (! $result['found']) {
            if ($order->expires_at->isPast() && $order->unpaid_confirmed_at === null) {
                $order->update(['unpaid_confirmed_at' => now()]);
            }

            return false;
        }

        // We asked about this order. The gateway may use external_ref for its own reference, so that value is only kept in
        // raw_payload.
        $payment = [
            'amount' => $result['amount'],
            'currency' => $result['currency'],
            'transaction_hash' => $result['transaction_hash'],
            'md5_hash' => $this->bakong->transactionMd5($order),
        ];
        $confirmation = $this->confirmation->confirm(
            ['external_ref' => $order->order_number, 'paid_at' => $result['paid_at'] ?? null, ...$payment],
            ['source' => 'polling', 'external_ref' => $result['external_ref'], ...$payment, 'raw' => $result['raw']],
        );

        Log::info('payments.poll.found', ['order_number' => $order->order_number, ...$confirmation]);

        return $confirmation['status'] === 'ok';
    }
}
