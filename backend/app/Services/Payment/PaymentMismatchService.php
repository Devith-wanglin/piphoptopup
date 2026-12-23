<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\NoPaymentMismatchException;
use App\Exceptions\OrderNotFoundException;
use App\Models\Order;
use App\Support\BusinessDay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Marks orders for which we received a wrong amount of money, until an admin has settled the difference.
 * The notes are a history: every entry is added at the end, and nothing is removed.
 */
class PaymentMismatchService
{
    /**
     * The caller must hold the lock of the order row.
     */
    public function flag(Order $order, string $problem): void
    {
        $order->update([
            'payment_mismatch_flag' => true,
            'payment_mismatch_notes' => $this->append($order, $problem),
        ]);
    }

    /**
     * @return array{order_number: string, payment_mismatch_flag: bool, payment_mismatch_notes: string, updated_at: string}
     *
     * @throws OrderNotFoundException
     * @throws NoPaymentMismatchException
     */
    public function resolve(string $id, string $note, int $adminId): array
    {
        $order = DB::transaction(function () use ($id, $note, $adminId): Order {
            $order = Order::whereKey($id)->lockForUpdate()->first() ?? throw new OrderNotFoundException;

            if (! $order->payment_mismatch_flag) {
                throw new NoPaymentMismatchException;
            }

            $order->update([
                'payment_mismatch_flag' => false,
                'payment_mismatch_notes' => $this->append($order, "Settled by admin #{$adminId}: {$note}"),
            ]);

            return $order;
        });

        Log::info('admin.order.payment_mismatch_settled', [
            'order_number' => $order->order_number,
            'note' => $note,
            'admin_id' => $adminId,
        ]);

        return [
            'order_number' => $order->order_number,
            'payment_mismatch_flag' => $order->payment_mismatch_flag,
            'payment_mismatch_notes' => $order->payment_mismatch_notes,
            'updated_at' => $order->updated_at->toIso8601ZuluString(),
        ];
    }

    private function append(Order $order, string $entry): string
    {
        $time = now()->setTimezone(BusinessDay::TIMEZONE)->format('Y-m-d H:i');

        return ltrim("{$order->payment_mismatch_notes}\n[{$time}] {$entry}");
    }
}
