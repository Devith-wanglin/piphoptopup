<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Exceptions\DeliveryUnavailableException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Interfaces\SupplierInterface;
use App\Models\Order;
use App\Models\Package;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixSupplierDriver;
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
    ];

    /**
     * The games that the real drivers can deliver.
     */
    private const array GAMES = [
        'smileone' => ['mlbb' => true],
        'nexus' => ['mlbb' => true],
        'topix' => TopixCatalog::GAMES,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @throws DeliveryUnavailableException
     */
    public function assertCanDeliver(Package $package): void
    {
        try {
            $this->driverFor($package)->assertCanDeliver($package);
        } catch (Throwable $e) {
            report($e);

            throw new DeliveryUnavailableException($e);
        }
    }

    /**
     * @throws SupplierException
     */
    public function fulfill(Order $order): array
    {
        $driver = $this->driverFor($order->package);
        $name = config('services.supplier.driver');

        // SUPPLIER_DRIVER was changed after this order was sent. The old supplier may still deliver it.
        if ($order->fulfillment_supplier !== null && $order->fulfillment_supplier !== $name) {
            throw new PermanentSupplierException("UNKNOWN: this order was already sent to {$order->fulfillment_supplier}.");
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
     * @throws PermanentSupplierException
     */
    private function driverFor(Package $package): SupplierInterface
    {
        $driver = (string) config('services.supplier.driver');

        // The mock delivers nothing, so in production paid orders would be completed without any top-up.
        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('supplier.mock_driver_in_production');

            throw new PermanentSupplierException('The mock supplier driver must not run in production.');
        }

        $class = self::DRIVERS[$driver]
            ?? throw new PermanentSupplierException("Supplier driver [{$driver}] is not implemented.");

        if ($driver !== 'mock' && ! isset(self::GAMES[$driver][$package->game->slug])) {
            throw new PermanentSupplierException("Supplier driver [{$driver}] cannot deliver {$package->game->slug}.");
        }

        return $this->container->make($class);
    }
}
