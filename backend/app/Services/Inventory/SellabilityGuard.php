<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\MappingState;
use App\Enums\RobuxRoute;
use App\Enums\StockStatus;
use App\Exceptions\OutOfStockException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Exceptions\SupplierException;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Services\Roblox\RobuxFallbackService;
use App\Services\Supplier\SmileOneService;
use App\Services\Suppliers\GameCoreCatalog;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;
use Illuminate\Support\Facades\Log;

/**
 * Decides whether a package may be sold, from the stock that StockSyncService saved. Checkout asks before the QR is
 * created, and FulfillmentService asks again before an order is sent to a supplier.
 *
 * - Topix (decision D1): a product in a fresh price list is listed and may be sold. Only a product that is missing from
 *   it is out of stock. A fresh list is the only evidence; a stale list or a failed check blocks.
 * - LimbLox (decision D2): a fresh pool that cannot fill this package is out of stock. While the pool is stale or its
 *   last check failed, the live quote decides, as it always did at checkout. But when GameCore can send this package instead, it
 *   may be sold, see RobuxFallbackService.
 * - An unverified, disabled or missing mapping cannot be verified, so it blocks and is never called out of stock.
 *
 * INVENTORY_GUARD: `off` does nothing, `log` only writes inventory.guard to the log, `enforce` blocks.
 */
class SellabilityGuard
{
    public const string OFF = 'off';

    public const string LOG = 'log';

    public const string ENFORCE = 'enforce';

    public const string OUT_OF_STOCK = 'OUT_OF_STOCK';

    public const string CHECK_UNAVAILABLE = 'SUPPLIER_CHECK_UNAVAILABLE';

    public function __construct(
        private readonly SmileOneService $suppliers,
        private readonly LimbloxService $limblox,
        private readonly RobuxFallbackService $fallback,
        private readonly GameCoreCatalog $gamecore,
    ) {}

    public function mode(): string
    {
        $mode = (string) config('inventory.guard', self::OFF);

        return in_array($mode, [self::LOG, self::ENFORCE], true) ? $mode : self::OFF;
    }

    /**
     * Before the QR of an order is created. LimbLox with a stale pool leaves the question to the live quote in
     * SmileOneService::assertCanDeliver(), which runs right after this.
     *
     * @throws OutOfStockException
     * @throws SupplierCheckUnavailableException
     */
    public function assertCanSellAtCheckout(Package $package): void
    {
        if ($this->mode() === self::OFF) {
            return;
        }

        $this->act($this->decide($package), 'checkout', [
            'package_id' => $package->id,
            'game' => $package->game?->slug,
            'sku' => $package->primary_sku,
        ]);
    }

    /**
     * Before an order is sent to a supplier. An order that was sent or claimed before is never touched: the guard does
     * not know whether the supplier has it, and must not turn that into a stock problem.
     *
     * @throws PermanentSupplierException with the reason OUT_OF_STOCK or CHECK_UNAVAILABLE
     */
    public function assertCanSubmit(Order $order): void
    {
        if ($this->mode() === self::OFF || $order->boundSupplier() !== null || $order->fulfillment_ref !== null) {
            return;
        }

        $decision = $this->decide($order->package);

        if (! $decision['blocked'] && $decision['reason'] === 'live_quote') {
            $decision = $this->askLiveQuote($order, $decision);
        }

        $this->act($decision, 'submission', [
            'order_number' => $order->order_number,
            'package_id' => $order->package->id,
            'sku' => $order->package->primary_sku,
        ]);
    }

    /**
     * The local decision, without any request to a supplier.
     *
     * @return array{blocked: bool, code: string|null, reason: string, supplier: string|null}
     */
    public function decide(Package $package): array
    {
        $supplier = $this->supplierFor($package);

        if ($supplier === null) {
            return $this->allow('not_tracked');
        }
        if (! $package->is_active) {
            return $this->block(self::CHECK_UNAVAILABLE, 'package_inactive', $supplier);
        }
        if ($supplier === LimbloxService::SUPPLIER && $this->fallback->isNeeded($package)) {
            return $this->allow('fallback', GameCoreService::SUPPLIER);
        }

        $mapping = PackageSupplierMapping::with('product')
            ->where('package_id', $package->id)
            ->whereRelation('supplier', 'code', $supplier)
            ->first();

        if ($mapping === null) {
            return $this->block(self::CHECK_UNAVAILABLE, 'mapping_missing', $supplier);
        }
        if ($mapping->state === MappingState::Disabled) {
            return $this->block(self::CHECK_UNAVAILABLE, 'mapping_disabled', $supplier);
        }
        if ($mapping->state !== MappingState::Verified) {
            return $this->block(self::CHECK_UNAVAILABLE, 'mapping_unverified', $supplier);
        }

        $product = $mapping->product;
        $freshMinutes = (int) config("inventory.suppliers.{$supplier}.fresh");
        $isFresh = $product->observed_at !== null && $product->observed_at->gte(now()->subMinutes($freshMinutes));

        if (! $isFresh || $product->stock_status === StockStatus::ApiError) {
            if ($supplier === LimbloxService::SUPPLIER) {
                // Decision D2: the live quote decides while the pool data is not fresh.
                return $this->allow('live_quote', $supplier);
            }

            return $this->block(self::CHECK_UNAVAILABLE, $product->stock_status === StockStatus::ApiError ? 'api_error' : 'stale', $supplier);
        }

        if ($supplier === TopixService::SUPPLIER) {
            return match ($product->stock_status) {
                StockStatus::OutOfStock => $this->block(self::OUT_OF_STOCK, 'not_listed', $supplier),
                StockStatus::Unknown => $this->allow('listed', $supplier),
                default => $this->block(self::CHECK_UNAVAILABLE, 'unexpected_status', $supplier),
            };
        }

        // LimbLox, from the fresh shared pool.
        if ($product->stock_status === StockStatus::OutOfStock) {
            return $this->block(self::OUT_OF_STOCK, 'pool_empty', $supplier);
        }
        if (! in_array($product->stock_status, [StockStatus::InStock, StockStatus::LowStock], true)) {
            return $this->allow('live_quote', $supplier);
        }

        return $mapping->pool_units !== null && $product->canFill($mapping->pool_units)
            ? $this->allow('pool_ok', $supplier)
            : $this->block(self::OUT_OF_STOCK, 'pool_too_small', $supplier);
    }

    /**
     * Decision D2, before an order is sent: the pool data is stale or its check failed, so ask Limblox for a quote for
     * this order and this recipient. Only no_stock is out of stock; a quote that fails to answer is not.
     *
     * @param  array{blocked: bool, code: string|null, reason: string, supplier: string|null}  $decision
     * @return array{blocked: bool, code: string|null, reason: string, supplier: string|null}
     */
    private function askLiveQuote(Order $order, array $decision): array
    {
        $supplier = $decision['supplier'];
        $userId = $order->roblox_user_id;
        $route = RobuxRoute::ofSku($order->package->primary_sku);
        $units = PackageSupplierMapping::where('package_id', $order->package_id)
            ->whereRelation('supplier', 'code', LimbloxService::SUPPLIER)
            ->value('pool_units');

        if ($route === null || $userId === null || $userId <= 0 || $units === null) {
            // Nothing to ask with. The driver refuses this order in its own way.
            return $this->allow('live_quote_skipped', $supplier);
        }

        try {
            $quote = $this->limblox->quote($route, $units, (string) $userId);
        } catch (PermanentSupplierException $e) {
            return $this->block(self::CHECK_UNAVAILABLE, 'live_quote_failed', $supplier);
        } catch (SupplierException) {
            return $this->block(self::CHECK_UNAVAILABLE, 'live_quote_failed', $supplier);
        }

        if (($quote['kind'] ?? null) === 'buyable') {
            return $this->allow('live_quote_buyable', $supplier);
        }
        if (($quote['kind'] ?? null) === 'unavailable') {
            // The answer for a group has no reason: no group has so many Robux.
            return ($quote['reason'] ?? ($route === RobuxRoute::Group ? 'no_stock' : null)) === 'no_stock'
                ? $this->block(self::OUT_OF_STOCK, 'live_quote_no_stock', $supplier)
                : $this->block(self::CHECK_UNAVAILABLE, 'live_quote_failed', $supplier);
        }

        // not_eligible or an unknown kind says nothing about the stock. The driver handles it as before.
        return $this->allow('live_quote_skipped', $supplier);
    }

    /**
     * @param  array{blocked: bool, code: string|null, reason: string, supplier: string|null}  $decision
     * @param  array<string, mixed>  $context
     *
     * @throws OutOfStockException
     * @throws SupplierCheckUnavailableException
     */
    private function act(array $decision, string $stage, array $context): void
    {
        if (! $decision['blocked']) {
            return;
        }

        $enforce = $this->mode() === self::ENFORCE;
        Log::warning('inventory.guard', [
            'stage' => $stage,
            'action' => $enforce ? 'blocked' : 'would_block',
            'code' => $decision['code'],
            'reason' => $decision['reason'],
            'supplier' => $decision['supplier'],
            ...$context,
        ]);

        if (! $enforce) {
            return;
        }

        if ($stage === 'submission') {
            throw new PermanentSupplierException(
                "The stock guard stopped this order before it was sent ({$decision['reason']}).",
                $decision['code'] === self::OUT_OF_STOCK ? PermanentSupplierException::OUT_OF_STOCK : PermanentSupplierException::CHECK_UNAVAILABLE,
            );
        }

        throw $decision['code'] === self::OUT_OF_STOCK ? new OutOfStockException : new SupplierCheckUnavailableException;
    }

    /**
     * Who delivers this package. Only Topix and LimbLox have stock that is watched; gift cards in USD come from our own
     * stock, which RobloxPinDriver checks itself. So it does for the gift cards of GameCore.
     */
    private function supplierFor(Package $package): ?string
    {
        if ($package->isGiftCard()) {
            return TopixCatalog::isGiftCard($package->primary_sku) && ! $this->gamecore->isStarted($package) ? TopixService::SUPPLIER : null;
        }

        $supplier = $this->suppliers->supplierNameFor($package);

        return in_array($supplier, [TopixService::SUPPLIER, LimbloxService::SUPPLIER], true) ? $supplier : null;
    }

    /**
     * @return array{blocked: bool, code: string|null, reason: string, supplier: string|null}
     */
    private function allow(string $reason, ?string $supplier = null): array
    {
        return ['blocked' => false, 'code' => null, 'reason' => $reason, 'supplier' => $supplier];
    }

    /**
     * @return array{blocked: bool, code: string|null, reason: string, supplier: string|null}
     */
    private function block(string $code, string $reason, string $supplier): array
    {
        return ['blocked' => true, 'code' => $code, 'reason' => $reason, 'supplier' => $supplier];
    }
}
