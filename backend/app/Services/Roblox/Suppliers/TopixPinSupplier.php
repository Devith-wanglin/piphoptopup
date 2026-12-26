<?php

declare(strict_types=1);

namespace App\Services\Roblox\Suppliers;

use App\Enums\TopixOrderStatus;
use App\Exceptions\DeliveryReportedLaterException;
use App\Interfaces\PinSupplierInterface;
use App\Models\Order;
use App\Models\Package;
use App\Services\Supplier\SupplierClient;
use App\Services\Suppliers\TopixService;
use App\Services\Suppliers\TopixSupplierDriver;
use Illuminate\Support\Facades\Log;

/**
 * Buys Roblox gift cards in Robux from Topix. Written after their documentation and not tried with a real order yet.
 *
 * Only /track_order returns the code of a card, as `voucher`. The answer to the order does not have it, and neither does
 * the webhook. So buyPin() asks right after the order, and TopixOrderService calls it again when Topix reports a result.
 */
class TopixPinSupplier implements PinSupplierInterface
{
    public function __construct(
        private readonly SupplierClient $client,
        private readonly TopixService $topix,
        private readonly TopixSupplierDriver $driver,
    ) {}

    public function assertConfigured(): void
    {
        $this->client->assertConfigured(TopixService::SUPPLIER);
    }

    public function assertCanBuy(Package $package): void
    {
        $this->driver->assertCanDeliver($package);
    }

    public function buyPin(Order $order): array
    {
        if ($order->fulfillment_ref === null) {
            $this->driver->submit($order);
        }

        $purchase = $this->client->poll(fn (): array => $this->getOrderStatus($order->fulfillment_ref));

        // Also when Topix could not deliver the card: TopixOrderService asks again soon and reads that report.
        if ($purchase['code'] === null) {
            throw new DeliveryReportedLaterException(
                "TIMEOUT: Topix has not delivered the code of {$order->fulfillment_ref} yet (status {$purchase['status']}).",
            );
        }

        return ['code' => $purchase['code'], 'cost_usd' => $purchase['cost_usd']];
    }

    public function getOrderStatus(string $supplierRef): array
    {
        $answer = $this->topix->trackOrder($supplierRef);
        $status = $answer['order_status'];
        $voucher = is_scalar($answer['voucher'] ?? null) ? trim((string) $answer['voucher']) : '';

        if ($status === TopixOrderStatus::Successful->value && $voucher === '') {
            // Only the names of the fields, because one of them may be the code.
            Log::error('topix.voucher.missing', ['supplier_ref' => $supplierRef, 'fields' => array_keys($answer)]);
        }

        return [
            'status' => $status,
            'code' => $status === TopixOrderStatus::Successful->value && $voucher !== '' ? $voucher : null,
            'cost_usd' => null,
        ];
    }

    public function checkBalance(): string
    {
        return (string) $this->topix->getBalance()['balance'];
    }
}
