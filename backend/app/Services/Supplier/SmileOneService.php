<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Interfaces\SupplierInterface;
use App\Models\Order;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;

class SmileOneService implements SupplierInterface
{
    /**
     * @var array<string, class-string<SupplierInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockSmileOneDriver::class,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @throws SupplierException
     */
    public function fulfill(Order $order): array
    {
        $driver = (string) config('services.supplier.driver');

        // The mock delivers nothing, so in production paid orders would be completed without any top-up.
        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('supplier.fulfill.mock_driver_in_production', ['order_number' => $order->order_number]);

            throw new PermanentSupplierException('The mock supplier driver must not run in production.');
        }

        $class = self::DRIVERS[$driver]
            ?? throw new PermanentSupplierException("Supplier driver [{$driver}] is not implemented.");

        $result = $this->container->make($class)->fulfill($order);

        Log::info('supplier.fulfill', [
            'driver' => $driver,
            'order_number' => $order->order_number,
            'result' => $result,
        ]);

        return $result;
    }
}
