<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Enums\AdminAlert;
use App\Exceptions\DeliveryUnavailableException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\PinOutOfStockException;
use App\Interfaces\SupplierInterface;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Roblox\PinStockService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Delivers a Roblox gift card code from our own stock.
 *
 * `stock` and `mock` both read the table pin_codes. `mock` says that it holds the invented codes of the local seeder,
 * so production refuses it until someone has added real codes and set `stock`.
 */
class RobloxPinDriver implements SupplierInterface
{
    public const string OUT_OF_STOCK = 'out_of_stock';

    public const string UNSUPPORTED_VALUE = 'unsupported_value';

    private const array DRIVERS = ['stock', 'mock'];

    public function __construct(private readonly PinStockService $pins) {}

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
        } catch (PermanentSupplierException $e) {
            report($e);

            throw new DeliveryUnavailableException($e);
        }

        if ($this->pins->countAvailable($value) === 0) {
            throw new PinOutOfStockException;
        }
    }

    /**
     * Reserves the PIN. FulfillmentService marks it as used together with the order.
     *
     * @throws PermanentSupplierException
     */
    public function fulfill(Order $order): array
    {
        $value = $this->valueOf($order->package);
        $pin = $this->pins->reserve($value, $order)
            ?? throw new PermanentSupplierException("OUT_OF_STOCK: there is no \${$value} PIN.", self::OUT_OF_STOCK);
        $reference = "PIN-{$pin->id}";

        Log::info('supplier.fulfill', [
            'driver' => 'roblox_pin',
            'order_number' => $order->order_number,
            'pin' => $pin->maskedCode(),
            'supplier_ref' => $reference,
        ]);
        $this->warnAboutLowStock($value);

        return ['success' => true, 'supplier_ref' => $reference];
    }

    /**
     * @throws PermanentSupplierException
     */
    private function valueOf(Package $package): int
    {
        $driver = (string) config('services.roblox.pin_driver');

        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('roblox.pin.mock_driver_in_production');

            throw new PermanentSupplierException('The mock PIN driver must not run in production.');
        }
        if (! in_array($driver, self::DRIVERS, true)) {
            throw new PermanentSupplierException("PIN driver [{$driver}] is not implemented.");
        }

        return $this->pins->valueOf($package) ?? throw new PermanentSupplierException(
            "UNSUPPORTED_VALUE: the SKU {$package->primary_sku} has no gift card value, such as RBX-PIN-10.",
            self::UNSUPPORTED_VALUE,
        );
    }

    /**
     * At most one alert per value and day.
     */
    private function warnAboutLowStock(int $value): void
    {
        $available = $this->pins->countAvailable($value);

        if ($available < PinStockService::LOW_STOCK_THRESHOLD && Cache::add("roblox.pin.low_stock.{$value}", true, now()->addDay())) {
            NotifyAdminJob::dispatch(AdminAlert::LowPinStock, [
                'value' => "\${$value}",
                'available' => (string) $available,
            ])->afterCommit();
        }
    }
}
