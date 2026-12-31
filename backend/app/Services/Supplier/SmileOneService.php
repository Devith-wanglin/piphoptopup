<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Enums\RobuxRoute;
use App\Exceptions\AccountNotEligibleException;
use App\Exceptions\DeliveryUnavailableException;
use App\Exceptions\OutOfStockException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Exceptions\SupplierException;
use App\Interfaces\RecipientCheckInterface;
use App\Interfaces\SupplierInterface;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Services\Suppliers\GameCoreSupplierDriver;
use App\Services\Suppliers\LimbloxSupplierDriver;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixSupplierDriver;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers top-ups with the supplier in SUPPLIER_DRIVER. Smile.one was the first one, which explains the name.
 */
class SmileOneService implements SupplierInterface
{
    /**
     * @var array<string, class-string<SupplierInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockSmileOneDriver::class,
        'smileone' => SmileOneSupplierDriver::class,
        'nexus' => TheNexusSupplierDriver::class,
        'topix' => TopixSupplierDriver::class,
        'limblox' => LimbloxSupplierDriver::class,
        // Only instead of Limblox, see RobuxFallbackService.
        'gamecore' => GameCoreSupplierDriver::class,
    ];

    /**
     * The games that the real drivers can deliver.
     */
    private const array GAMES = [
        'smileone' => ['mlbb' => true],
        'nexus' => ['mlbb' => true],
        'topix' => TopixCatalog::GAMES,
        'limblox' => [Game::ROBLOX => true],
        'gamecore' => [Game::ROBLOX => true],
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @throws DeliveryUnavailableException
     */
    public function assertCanDeliver(Package $package, ?string $robloxUserId = null): void
    {
        $this->mapDeliveryErrors(function () use ($package, $robloxUserId): void {
            $this->assertDriverCanDeliver($package, $this->driverFor($package), $robloxUserId);
        });
    }

    /**
     * Revalidation of one chosen supplier before a manual routing sends the order. No request goes to a supplier here.
     *
     * @throws DeliveryUnavailableException
     */
    public function assertSupplierCanDeliver(Package $package, string $supplier, ?string $robloxUserId = null): void
    {
        $this->mapDeliveryErrors(function () use ($package, $supplier, $robloxUserId): void {
            $this->assertDriverCanDeliver($package, $this->driverForSupplier($package, $supplier), $robloxUserId);
        });
    }

    /**
     * @param  Closure(): void  $check
     *
     * @throws DeliveryUnavailableException
     */
    private function mapDeliveryErrors(Closure $check): void
    {
        try {
            $check();
        } catch (AccountNotEligibleException $e) {
            // The customer must read that this account cannot receive the package, not only that delivery failed.
            throw $e;
        } catch (OutOfStockException|SupplierCheckUnavailableException $e) {
            // The supplier confirmed that it has none, or nobody can tell right now.
            throw $e;
        } catch (PermanentSupplierException $e) {
            report($e);

            if ($e->reason === PermanentSupplierException::OUT_OF_STOCK) {
                throw new OutOfStockException($e);
            }

            throw new DeliveryUnavailableException($e);
        } catch (Throwable $e) {
            report($e);

            throw new DeliveryUnavailableException($e);
        }
    }

    private function assertDriverCanDeliver(Package $package, SupplierInterface $driver, ?string $robloxUserId): void
    {
        $driver->assertCanDeliver($package);

        // A driver that can check one recipient, such as Limblox, does it with the user ID of the order.
        if ($robloxUserId !== null && $driver instanceof RecipientCheckInterface) {
            $driver->assertRecipientEligible($package, $robloxUserId);
        }
    }

    /**
     * @throws SupplierException
     */
    public function fulfill(Order $order): array
    {
        $driver = $this->driverFor($order->package);
        $name = $this->supplierNameFor($order->package);

        $bound = $order->boundSupplier();

        // The supplier in the settings was changed after this order was sent. The old supplier may still deliver it.
        if ($bound !== null && $bound !== $name) {
            throw new PermanentSupplierException("UNKNOWN: this order was already sent to {$bound}.");
        }

        $result = $driver->fulfill($order);

        Log::info('supplier.fulfill', [
            'driver' => $name,
            'order_number' => $order->order_number,
            'result' => $result,
        ]);

        return $result;
    }

    /**
     * Send an order to the supplier that an admin approved. Same safety as fulfill(): the order never moves to another
     * supplier, and the supplier driver claims the order before any request.
     *
     * @throws SupplierException
     */
    public function fulfillWithSupplier(Order $order, string $supplier): array
    {
        $driver = $this->driverForSupplier($order->package, $supplier);

        $bound = $order->boundSupplier();

        if ($bound !== null && $bound !== $supplier) {
            throw new PermanentSupplierException("UNKNOWN: this order was already sent to {$bound}.");
        }

        $result = $driver->fulfill($order);

        Log::info('supplier.fulfill', [
            'driver' => $supplier,
            'order_number' => $order->order_number,
            'result' => $result,
        ]);

        return $result;
    }

    /**
     * Who delivers a package: ROBLOX_SUPPLIER_DRIVER for Robux by any route when it is set, SUPPLIER_DRIVER for everything else.
     * Both fulfill() and driverFor() use it, so the name saved with an order and its driver always agree. The fallback
     * is read here and not in the config file, because tests change the global supplier at run time.
     */
    public function supplierNameFor(Package $package): string
    {
        if ($package->game?->slug === Game::ROBLOX && RobuxRoute::ofSku($package->primary_sku) !== null) {
            $roblox = (string) config('services.roblox.supplier_driver');

            if ($roblox !== '') {
                return $roblox;
            }
        }

        return (string) config('services.supplier.driver');
    }

    /**
     * @throws PermanentSupplierException
     */
    private function driverFor(Package $package): SupplierInterface
    {
        return $this->driverForSupplier($package, $this->supplierNameFor($package));
    }

    /**
     * @throws PermanentSupplierException
     */
    private function driverForSupplier(Package $package, string $driver): SupplierInterface
    {

        // The mock delivers nothing, so in production paid orders would be completed without any top-up.
        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('supplier.mock_driver_in_production');

            throw new PermanentSupplierException('The mock supplier driver must not run in production.');
        }

        $class = self::DRIVERS[$driver]
            ?? throw new PermanentSupplierException("Supplier driver [{$driver}] is not implemented.");

        $game = $package->game?->slug;

        if ($driver !== 'mock' && ! isset(self::GAMES[$driver][$game])) {
            throw new PermanentSupplierException("Supplier driver [{$driver}] cannot deliver {$game}.");
        }

        return $this->container->make($class);
    }
}
