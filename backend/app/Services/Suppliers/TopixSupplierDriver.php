<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\AdminAlert;
use App\Enums\TopixOrderStatus;
use App\Exceptions\DeliveryReportedLaterException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Exceptions\SupplierException;
use App\Interfaces\SupplierInterface;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Payment\BakongService;
use App\Services\Supplier\SupplierClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Top-ups for Mobile Legends, Free Fire and Roblox (Robux) from Topix. See TopixCatalog for the SKUs.
 *
 * Topix accepts an order at once and reports the result later. TopixOrderService reads that report.
 *
 * TopixPinSupplier orders gift cards with the same checks and the same protection against a second order.
 */
class TopixSupplierDriver implements SupplierInterface
{
    public function __construct(
        private readonly SupplierClient $client,
        private readonly TopixService $topix,
        private readonly TopixCatalog $catalog,
    ) {}

    public function assertCanDeliver(Package $package): void
    {
        $this->assertReady();
        ['game' => $game, 'denom' => $denom] = $this->catalog->productOf($package);

        $known = $package->game->input_type === 'uid_zone' ? ['userid', 'serverid'] : ['userid'];

        try {
            $unknown = array_diff($this->catalog->fieldsOf($game), $known);
            $price = $this->catalog->priceOf($game, $denom);
        } catch (PermanentSupplierException $e) {
            throw $e;
        } catch (SupplierException $e) {
            // The price list or its fields could not be read: nobody can tell whether Topix has the product now.
            report($e);

            throw new SupplierCheckUnavailableException($e);
        }

        if ($unknown !== []) {
            throw new PermanentSupplierException(
                "UNKNOWN: Topix needs player details for {$game} that we do not ask for (".implode(', ', $unknown).').',
            );
        }
        if ($price === null) {
            throw new PermanentSupplierException("UNKNOWN: Topix does not offer {$package->primary_sku}.");
        }

        if ($price > (float) $package->sell_price) {
            throw new PermanentSupplierException(
                "UNKNOWN: Topix asks {$price} USD for {$package->primary_sku}, and we sell it for {$package->sell_price} USD.",
            );
        }
        $this->assertBalance($price);
    }

    public function fulfill(Order $order): array
    {
        // With this reference, Topix already has the order, and only the report is missing.
        if ($order->fulfillment_ref === null && $this->submit($order) === TopixOrderStatus::Successful->value) {
            return ['success' => true, 'supplier_ref' => $order->fulfillment_ref];
        }

        throw new DeliveryReportedLaterException("Topix has the order as {$order->fulfillment_ref} and reports the result later.");
    }

    /**
     * An order must never be delivered twice, so Topix gets it only once. Its reference is saved before the request. When
     * the answer is not clear, the order goes to an admin at once, and the webhook can still settle it.
     *
     * @return string the status of the order at Topix
     *
     * @throws SupplierException
     */
    public function submit(Order $order): string
    {
        $this->assertReady($order);
        $product = $this->catalog->productOf($order->package);
        $this->client->claim(TopixService::SUPPLIER, $order, [
            'fulfillment_request_ref' => config('services.topix.prefix').'-'.$order->idempotencyKey(),
        ]);

        // Another worker got the order accepted in the meantime, so only the report is missing.
        if ($order->fulfillment_ref !== null) {
            return TopixOrderStatus::Pending->value;
        }

        try {
            $answer = $this->topix->submitTopup(
                $product['game'],
                $order->player_id,
                $order->zone_id,
                $product['denom'],
                $order->fulfillment_request_ref,
            );
        } catch (PermanentSupplierException $e) {
            // Topix has refused the order, so nobody has it.
            $this->client->releaseClaim(TopixService::SUPPLIER, $order);

            throw $e;
        } catch (SupplierException $e) {
            $this->client->keepClaim(TopixService::SUPPLIER, $order);

            // Permanent, so that the job ends here instead of trying again.
            throw new PermanentSupplierException($e->getMessage(), previous: $e);
        }

        $this->client->saveAccepted(TopixService::SUPPLIER, $order, $answer['order_id']);
        Log::info('topix.order.accepted', ['order_number' => $order->order_number, ...$answer]);

        return $answer['order_status'];
    }

    /**
     * @throws PermanentSupplierException
     */
    private function assertReady(?Order $order = null): void
    {
        $this->client->assertConfigured(TopixService::SUPPLIER);

        // The mock reports orders as paid that nobody has paid, and Topix would take real money for each of them. An order with
        // a QR of AnajakPay is never checked by the mock.
        if (config('services.bakong.driver') === 'mock'
            && $order?->payment_method !== BakongService::ANAJAKPAY
            && ! config('services.topix.allow_mock_payments')) {
            throw new PermanentSupplierException(
                'Topix takes real money, but BAKONG_DRIVER is mock. Set TOPIX_ALLOW_MOCK_PAYMENTS=true to order anyway.',
            );
        }
    }

    /**
     * At most one alert per hour, because every customer runs into the same problem.
     *
     * @throws SupplierException
     */
    private function assertBalance(float $price): void
    {
        $balance = $this->catalog->balance();

        if ($balance >= $price) {
            return;
        }
        if (Cache::add('topix.low_balance', true, now()->addHour())) {
            NotifyAdminJob::dispatch(AdminAlert::LowSupplierBalance, [
                'supplier' => TopixService::SUPPLIER,
                'balance' => "{$balance} USD",
                'needed' => "{$price} USD",
            ]);
        }

        throw new PermanentSupplierException("UNKNOWN: our balance at Topix is {$balance} USD, but {$price} USD are needed.");
    }
}
