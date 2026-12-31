<?php

declare(strict_types=1);

namespace App\Services\Roblox\Suppliers;

use App\Exceptions\DeliveryPendingException;
use App\Exceptions\SupplierException;
use App\Interfaces\PinSupplierInterface;
use App\Models\Order;
use App\Models\Package;
use App\Models\Supplier;
use App\Services\Supplier\SupplierClient;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\GameCoreSupplierDriver;

/**
 * Buys Roblox gift cards from GameCore, for the packages that an admin has linked there, see GameCoreCatalog.
 */
class GameCorePinSupplier implements PinSupplierInterface
{
    public function __construct(
        private readonly SupplierClient $client,
        private readonly GameCoreService $gamecore,
        private readonly GameCoreSupplierDriver $driver,
    ) {}

    public function assertConfigured(): void
    {
        $this->client->assertConfigured(GameCoreService::SUPPLIER);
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

        $purchase = $this->driver->result($order);

        // GameCore calls it delivered, but there is no code that we can read. An admin must look there, and nobody buys a second one.
        if ($purchase['code'] === null) {
            throw new DeliveryPendingException("TIMEOUT: GameCore has delivered {$order->fulfillment_ref} without a readable code.");
        }

        return ['code' => $purchase['code'], 'cost_usd' => $purchase['cost_usd']];
    }

    public function getOrderStatus(string $supplierRef): array
    {
        return array_intersect_key($this->gamecore->order($supplierRef), array_flip(['status', 'code', 'cost_usd']));
    }

    public function checkBalance(): string
    {
        return (string) (Supplier::where('code', GameCoreService::SUPPLIER)->value('balance_usd')
            ?? throw new SupplierException('UNKNOWN: nobody has entered our balance at GameCore.'));
    }
}
