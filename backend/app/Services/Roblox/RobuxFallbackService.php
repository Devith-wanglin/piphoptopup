<?php

declare(strict_types=1);

namespace App\Services\Roblox;

use App\Enums\OrderStatus;
use App\Enums\RobuxRoute;
use App\Exceptions\AccountNotEligibleException;
use App\Exceptions\DeliveryUnavailableException;
use App\Exceptions\OutOfStockException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Models\Order;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Supplier\SmileOneService;
use App\Services\Suppliers\GameCoreCatalog;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\GameCoreSupplierDriver;
use App\Services\Suppliers\LimbloxService;
use App\Support\ServiceMode;
use Illuminate\Support\Facades\Log;

/**
 * Robux by Instant Transfer come from Limblox. While Limblox cannot send them, GameCore sends the same amount to the username of the
 * customer, if an admin has linked and started a product there. The customer notices nothing.
 *
 * An order that a supplier has or may have never moves. It only changes to GameCore before the first request, or after Limblox has
 * clearly refused the only one.
 */
class RobuxFallbackService
{
    public function __construct(
        private readonly SmileOneService $suppliers,
        private readonly GameCoreCatalog $catalog,
    ) {}

    /**
     * The packages that GameCore delivers now, because Limblox has too few Robux for them or its stock check does not work. This reads
     * only our own tables.
     *
     * @param  iterable<Package>  $packages
     * @return array<int, SupplierProduct> by the ID of the package
     */
    public function replaced(iterable $packages): array
    {
        $offers = $this->offers($packages);

        if ($offers === []) {
            return [];
        }

        $pool = SupplierProduct::where('product_code', RobuxRoute::Instant)->whereRelation('supplier', 'code', LimbloxService::SUPPLIER)->first();

        if ($pool?->isFresh((int) config('inventory.suppliers.limblox.fresh')) !== true) {
            return $offers;
        }

        foreach ($packages as $package) {
            if ($pool->canFill((int) RobuxRoute::robuxIn($package->primary_sku))) {
                unset($offers[$package->id]);
            }
        }

        return $offers;
    }

    public function isNeeded(Package $package): bool
    {
        return $this->replaced([$package]) !== [];
    }

    /**
     * Checked before the customer pays.
     *
     * @throws AccountNotEligibleException
     * @throws DeliveryUnavailableException
     * @throws OutOfStockException
     * @throws SupplierCheckUnavailableException
     */
    public function assertCanDeliver(Package $package, ?string $robloxUserId): void
    {
        if (! $this->isNeeded($package)) {
            try {
                $this->suppliers->assertCanDeliver($package, $robloxUserId);

                return;
            } catch (OutOfStockException|SupplierCheckUnavailableException|DeliveryUnavailableException $e) {
                if ($this->offers([$package]) === []) {
                    throw $e;
                }
            }
        }

        $this->suppliers->assertSupplierCanDeliver($package, GameCoreService::SUPPLIER);
    }

    /**
     * @return string|null GameCore for an order that it has or that it gets now. Null when the supplier of the settings delivers it
     */
    public function supplierFor(Order $order): ?string
    {
        $bound = $order->boundSupplier();

        return $bound === GameCoreService::SUPPLIER || ($bound === null && $this->isNeeded($order->package))
            ? GameCoreService::SUPPLIER
            : null;
    }

    /**
     * Limblox has refused the first and only request for this order, so nobody has it. One update moves it to GameCore. When another
     * worker has sent it to Limblox again in the meantime, that update finds nothing and the order stays there.
     */
    public function takeOver(Order $order): bool
    {
        $product = $this->offers([$order->package])[$order->package_id] ?? null;
        $limbloxKey = $order->fulfillment_request_ref;

        if ($product === null || $limbloxKey === null) {
            return false;
        }

        $isMoved = Order::whereKey($order->id)
            ->whereIn('status', [OrderStatus::Paid, OrderStatus::Processing])
            ->whereNull(['fulfillment_supplier', 'fulfillment_ref', 'failure_reason'])
            ->where('fulfillment_request_ref', $limbloxKey)
            ->update(['fulfillment_request_ref' => GameCoreSupplierDriver::referenceOf($order, $product)]) === 1;
        $order->refresh();

        if ($isMoved) {
            Log::warning('robux.fallback', ['order_number' => $order->order_number, 'refused_by' => LimbloxService::SUPPLIER, 'refused_key' => $limbloxKey]);
        }

        return $isMoved;
    }

    /**
     * @param  iterable<Package>  $packages
     * @return array<int, SupplierProduct> by the ID of the package
     */
    private function offers(iterable $packages): array
    {
        $driver = config('services.roblox.supplier_driver') ?: config('services.supplier.driver');

        // In mock mode, the mock plays Limblox.
        if ($driver !== LimbloxService::SUPPLIER && ! ($driver === 'mock' && ServiceMode::isMock())) {
            return [];
        }

        return $this->catalog->offers(collect($packages)->filter(
            fn (Package $package): bool => ! $package->isGiftCard() && RobuxRoute::ofSku($package->primary_sku) === RobuxRoute::Instant,
        ));
    }
}
