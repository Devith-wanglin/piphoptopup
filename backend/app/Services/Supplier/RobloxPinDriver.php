<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Enums\AdminAlert;
use App\Exceptions\DeliveryUnavailableException;
use App\Exceptions\OutOfStockException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\PinOutOfStockException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Exceptions\SupplierException;
use App\Interfaces\PinSupplierInterface;
use App\Interfaces\SupplierInterface;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use App\Services\Payment\BakongService;
use App\Services\Roblox\PinStockService;
use App\Services\Roblox\Suppliers\FazerCardsPinSupplier;
use App\Services\Roblox\Suppliers\GameCorePinSupplier;
use App\Services\Roblox\Suppliers\TopixPinSupplier;
use App\Services\Suppliers\GameCoreCatalog;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\TopixCatalog;
use App\Support\ServiceMode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers a Roblox gift card code. A card that an admin has linked to GameCore and started there is bought from GameCore, see
 * GameCoreCatalog. Every other card in Robux (`RBX-PIN-1000 Robux`) is bought from Topix, and a card in USD (`RBX-PIN-10`) comes
 * from our own stock. A code of our own stock is always sold first.
 *
 * `stock` and `mock` both read the table pin_codes. `mock` says that it holds the invented codes of the local seeder. So
 * production refuses it, and every other server that takes real payments, until someone has added real codes and set
 * `stock`.
 *
 * With ROBLOX_PIN_SUPPLIER=fazercards, a code that our own stock does not have is bought for the order. The mock never
 * buys one, because its orders are not paid with real money.
 */
class RobloxPinDriver implements SupplierInterface
{
    public const string UNSUPPORTED_VALUE = 'unsupported_value';

    private const array DRIVERS = ['stock', 'mock'];

    /**
     * Where missing PINs are bought. `stock` means nowhere: an admin adds every code by hand.
     *
     * @var array<string, class-string<PinSupplierInterface>|null>
     */
    private const array PIN_SUPPLIERS = [
        'stock' => null,
        'fazercards' => FazerCardsPinSupplier::class,
    ];

    public function __construct(
        private readonly PinStockService $pins,
        private readonly GameCoreCatalog $gamecore,
        private readonly Container $container,
    ) {}

    /**
     * Checked before the customer pays. Another customer can still take the last PIN before the payment arrives.
     *
     * @throws DeliveryUnavailableException
     * @throws PinOutOfStockException
     */
    public function assertCanDeliver(Package $package): void
    {
        try {
            $value = $this->valueOf($package);
            $supplier = $this->pinSupplier($package);
            $supplier?->assertConfigured();

            if ($value === null || $this->pins->countAvailable($value) === 0) {
                ($supplier ?? throw $this->outOfStock($value))->assertCanBuy($package);
            }
        } catch (OutOfStockException|SupplierCheckUnavailableException|PinOutOfStockException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($e instanceof PermanentSupplierException && $e->reason === PermanentSupplierException::OUT_OF_STOCK) {
                throw new PinOutOfStockException;
            }
            report($e);

            throw new DeliveryUnavailableException($e);
        }
    }

    /**
     * Reserves the PIN, or buys one. FulfillmentService marks it as used together with the order.
     *
     * @throws SupplierException
     */
    public function fulfill(Order $order): array
    {
        $value = $this->valueOf($order->package, $order);
        // A purchase that was started must be finished, even when someone has refilled our stock since.
        $pin = $order->fulfillment_supplier === null
            ? $this->pins->reserve($value, $order)
            : $order->pinCode()->first();

        if ($pin !== null) {
            return $this->delivered($order, $pin);
        }

        $supplier = $this->pinSupplier($order->package, $order) ?? throw $this->outOfStock($value);
        $purchase = $supplier->buyPin($order);
        $pin = $this->pins->addBought($value, $purchase['code'], $order);

        return [...$this->delivered($order, $pin), 'cost_usd' => $purchase['cost_usd']];
    }

    /**
     * For an admin who completes an order by hand. This runs inside a database transaction, so it never buys a PIN.
     *
     * @throws PermanentSupplierException
     */
    public function fulfillFromStock(Order $order): array
    {
        $value = $this->valueOf($order->package, $order);

        return $this->delivered($order, $this->pins->reserve($value, $order) ?? throw $this->outOfStock($value));
    }

    /**
     * @return array{success: true, supplier_ref: string}
     */
    private function delivered(Order $order, PinCode $pin): array
    {
        $reference = "PIN-{$pin->id}";

        Log::info('supplier.fulfill', [
            'driver' => 'roblox_pin',
            'order_number' => $order->order_number,
            'pin' => $pin->maskedCode(),
            'supplier_ref' => $reference,
        ]);

        if ($pin->value_usd !== null && ! $this->isFromGameCore($order->package, $order)) {
            $this->warnAboutLowStock((int) $pin->value_usd);
        }

        return ['success' => true, 'supplier_ref' => $reference];
    }

    /**
     * @return int|null the value in USD, or null for a card that our own stock cannot have
     *
     * @throws PermanentSupplierException
     */
    private function valueOf(Package $package, ?Order $order = null): ?int
    {
        $isFromGameCore = $this->isFromGameCore($package, $order);

        if (TopixCatalog::isGiftCard($package->primary_sku)) {
            // They always come from the real Topix, whatever SUPPLIER_DRIVER says. So mock mode does not sell them.
            if (ServiceMode::isMock() && ! $isFromGameCore) {
                throw new PermanentSupplierException('Gift cards in Robux are blocked in mock mode (SERVICE_MODE).');
            }

            return null;
        }

        $driver = (string) config('services.roblox.pin_driver');

        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('roblox.pin.mock_driver_in_production');

            throw new PermanentSupplierException('The mock PIN driver must not run in production.');
        }
        if ($driver === 'mock' && config('services.bakong.driver') !== 'mock') {
            throw new PermanentSupplierException(
                'The codes of the mock PIN driver are invented, but customers pay with real money. Set ROBLOX_PIN_DRIVER=stock.',
            );
        }
        if ($driver !== 'mock' && $order !== null && BakongService::isPaidInPayWaySandbox($order)) {
            throw new PermanentSupplierException('The codes in our stock are real, but this order was paid in the sandbox of PayWay.');
        }
        if (! in_array($driver, self::DRIVERS, true)) {
            throw new PermanentSupplierException("PIN driver [{$driver}] is not implemented.");
        }

        return $this->pins->valueOf($package) ?? ($isFromGameCore ? null : throw new PermanentSupplierException(
            "UNSUPPORTED_VALUE: the SKU {$package->primary_sku} has no gift card value, such as RBX-PIN-10.",
            self::UNSUPPORTED_VALUE,
        ));
    }

    /**
     * An order stays with the supplier that has got it, also when an admin has changed or stopped the link since.
     */
    private function isFromGameCore(Package $package, ?Order $order = null): bool
    {
        $bound = $order?->boundSupplier();

        return $bound === null ? $this->gamecore->isStarted($package) : $bound === GameCoreService::SUPPLIER;
    }

    /**
     * Returns null when missing PINs are not bought.
     *
     * @throws PermanentSupplierException
     */
    private function pinSupplier(Package $package, ?Order $order = null): ?PinSupplierInterface
    {
        if ($this->isFromGameCore($package, $order)) {
            return $this->container->make(GameCorePinSupplier::class);
        }
        if (TopixCatalog::isGiftCard($package->primary_sku)) {
            return $this->container->make(TopixPinSupplier::class);
        }

        $supplier = (string) config('services.roblox.pin_supplier');

        if (! array_key_exists($supplier, self::PIN_SUPPLIERS)) {
            throw new PermanentSupplierException("PIN supplier [{$supplier}] is not implemented.");
        }

        $class = self::PIN_SUPPLIERS[$supplier];

        return $class === null || config('services.roblox.pin_driver') === 'mock' ? null : $this->container->make($class);
    }

    private function outOfStock(?int $value): PermanentSupplierException
    {
        return new PermanentSupplierException(
            $value === null ? 'OUT_OF_STOCK: our stock has no such cards.' : "OUT_OF_STOCK: there is no \${$value} PIN.",
            PermanentSupplierException::OUT_OF_STOCK,
        );
    }

    /**
     * At most one alert per value and day. A shop that buys missing PINs does not need a stock.
     */
    private function warnAboutLowStock(int $value): void
    {
        if (config('services.roblox.pin_supplier') !== 'stock') {
            return;
        }

        $available = $this->pins->countAvailable($value);

        if ($available < PinStockService::LOW_STOCK_THRESHOLD && Cache::add("roblox.pin.low_stock.{$value}", true, now()->addDay())) {
            NotifyAdminJob::dispatch(AdminAlert::LowPinStock, [
                'value' => "\${$value}",
                'available' => (string) $available,
            ])->afterCommit();
        }
    }
}
