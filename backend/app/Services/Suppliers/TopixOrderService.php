<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\OrderStatus;
use App\Enums\TopixOrderStatus;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\OrderNotFoundException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reads what became of the orders that Topix has accepted. Topix calls our webhook, and when that does not happen
 * within three minutes, we ask.
 */
class TopixOrderService
{
    private const int ASK_AFTER_MINUTES = 3;

    /**
     * Topix allows 20 requests per minute. The rest is for customers who are ordering.
     */
    private const int BATCH_SIZE = 12;

    /**
     * After this time, an admin has to look at the order. Robux can wait at Roblox for up to a week.
     */
    private const int MAX_WAIT_MINUTES = 20;

    private const int MAX_WAIT_DAYS_ROBUX = 8;

    private const string CURSOR_KEY = 'topix.poll.cursor';

    private const int CURSOR_SECONDS = 3600;

    public function __construct(
        private readonly TopixService $topix,
        private readonly FulfillmentService $fulfillment,
    ) {}

    /**
     * The caller must have checked the signature.
     *
     * @throws OrderNotFoundException
     */
    public function handleWebhook(string $reference, string $status, ?string $message): void
    {
        $order = Order::where('fulfillment_request_ref', $reference)->first();

        if ($order === null) {
            Log::warning('topix.webhook.unknown_order', ['reference' => $reference, 'status' => $status]);

            throw new OrderNotFoundException;
        }

        $this->settle($order, $status, $message, source: 'webhook');
    }

    /**
     * @return array{checked: int, settled: int, errors: int}
     */
    public function pollPending(): array
    {
        $summary = ['checked' => 0, 'settled' => 0, 'errors' => 0];

        foreach ($this->nextBatch() as $order) {
            $summary['checked']++;
            $isSettled = false;
            $isTopixAvailable = true;

            try {
                $answer = $this->topix->trackOrder($order->fulfillment_ref);
                $message = is_string($answer['message'] ?? null) ? $answer['message'] : null;
                $isSettled = $this->settle($order, $answer['order_status'], $message, source: 'polling');
            } catch (SupplierException $e) {
                $summary['errors']++;
                $isTopixAvailable = $e instanceof PermanentSupplierException;
                Log::warning('topix.poll.failed', ['order_number' => $order->order_number, 'error' => $e->getMessage()]);
            }

            if ($isSettled) {
                $summary['settled']++;
            } elseif ($this->hasWaitedTooLong($order)) {
                $this->fulfillment->markSupplierFailed(
                    $order,
                    new DeliveryPendingException("TIMEOUT: Topix has not delivered {$order->fulfillment_ref} yet."),
                );
            }
            // Every further order would run into the same problem.
            if (! $isTopixAvailable) {
                break;
            }
        }

        return $summary;
    }

    /**
     * @return bool whether this has changed the order
     */
    private function settle(Order $order, string $status, ?string $message, string $source): bool
    {
        $isChanged = match (TopixOrderStatus::tryFrom($status)) {
            TopixOrderStatus::Successful => $this->fulfillment->completeReported($order),
            TopixOrderStatus::Error, TopixOrderStatus::Cancelled => $this->fulfillment->failReported(
                $order,
                "UNKNOWN: Topix could not deliver the order ({$status}: {$message}).",
            ),
            // Not decided yet, or a status that is not in the documentation. The next report may say more.
            TopixOrderStatus::Pending, null => false,
        };

        Log::info('topix.report', [
            'source' => $source,
            'order_number' => $order->order_number,
            'status' => $status,
            'message' => $message,
            'is_changed' => $isChanged,
        ]);

        return $isChanged;
    }

    /**
     * Oldest orders first. Each run continues where the last one stopped, so that orders which wait for a long time do
     * not keep all newer ones from being checked.
     *
     * @return Collection<int, Order>
     */
    private function nextBatch(): Collection
    {
        $orders = Order::with('package')
            ->where('status', OrderStatus::Processing)
            ->where('fulfillment_supplier', TopixService::SUPPLIER)
            ->whereNotNull('fulfillment_ref')
            ->where('paid_at', '<', now()->subMinutes(self::ASK_AFTER_MINUTES))
            ->where('id', '>', (int) Cache::get(self::CURSOR_KEY, 0))
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->get();

        $reachedTheEnd = $orders->count() < self::BATCH_SIZE;
        Cache::put(self::CURSOR_KEY, $reachedTheEnd ? 0 : $orders->last()->id, self::CURSOR_SECONDS);

        return $orders;
    }

    private function hasWaitedTooLong(Order $order): bool
    {
        $limit = TopixCatalog::isRobux($order->package->primary_sku)
            ? now()->subDays(self::MAX_WAIT_DAYS_ROBUX)
            : now()->subMinutes(self::MAX_WAIT_MINUTES);

        return $order->paid_at?->lt($limit) === true;
    }
}
