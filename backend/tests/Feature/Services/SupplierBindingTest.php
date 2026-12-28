<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Exceptions\PermanentSupplierException;
use App\Models\Order;
use App\Services\Suppliers\TopixSupplierDriver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * An order stays with the supplier that has got it first, also when the settings change between two tries.
 */
class SupplierBindingTest extends TestCase
{
    use CreatesRobloxOrders, FakesLimblox, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string LIMBLOX_KEY_OF_THE_ORDER = '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7e';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        $this->topixPackage('robux_viaid:100', '0.83');
        $this->fakeTopix(['/topix_reseller_topup_api' => Http::response(['status' => 'error', 'code' => '400', 'message' => 'Invalid player'], 400)]);
        $this->fakeLimblox();
    }

    /**
     * Topix refuses the order, the worker stops before the order goes to an admin, and then the setting changes.
     */
    #[DataProvider('otherSuppliers')]
    public function test_an_order_that_topix_has_refused_never_goes_to_another_supplier(string $driver): void
    {
        config(['services.roblox.supplier_driver' => 'topix']);
        $order = $this->order(['status' => OrderStatus::Processing]);

        try {
            $this->app->make(TopixSupplierDriver::class)->fulfill($order);
            $this->fail('Topix has not refused the order.');
        } catch (PermanentSupplierException) {
            // The worker stops here.
        }
        $reference = $order->fresh()->fulfillment_request_ref;
        $this->assertStringStartsWith('TOPUKH-', $reference);

        config(['services.roblox.supplier_driver' => $driver]);
        $this->deliver($order);

        $this->assertSame([], $this->requestsTo('/orders/smart'));
        $this->assertCount(1, $this->requestsTo('/topix_reseller_topup_api'));
        $this->assertManualReview($order, 'supplier_failed');
        $this->assertSame(['topix', $reference], [$order->boundSupplier(), $order->fulfillment_request_ref]);
        $this->assertStringContainsString('already sent to topix', $order->fulfillmentAttempts()->sole()->error_message);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherSuppliers(): array
    {
        return ['limblox' => ['limblox'], 'mock' => ['mock']];
    }

    /**
     * The worker has stopped before the refusal was saved.
     */
    public function test_an_order_that_topix_may_have_never_goes_to_limblox(): void
    {
        $order = $this->order(['status' => OrderStatus::Processing, 'fulfillment_supplier' => 'topix', 'fulfillment_request_ref' => 'TOPUKH-1']);

        $this->deliver($order);

        $this->assertSame([], $this->requestsTo('/orders/smart'));
        $this->assertManualReview($order, 'delivery_unclear', 'topix');
        $this->assertSame('TOPUKH-1', $order->fulfillment_request_ref);
    }

    public function test_an_order_that_limblox_has_refused_never_goes_to_topix(): void
    {
        config(['services.roblox.supplier_driver' => 'topix']);
        $order = $this->order(['status' => OrderStatus::Processing, 'fulfillment_request_ref' => self::LIMBLOX_KEY_OF_THE_ORDER]);

        $this->deliver($order);

        $this->assertSame([], $this->requestsTo('/topix_reseller_topup_api'));
        $this->assertManualReview($order, 'supplier_failed');
        $this->assertSame(['limblox', self::LIMBLOX_KEY_OF_THE_ORDER], [$order->boundSupplier(), $order->fulfillment_request_ref]);
    }

    /**
     * Topix has refused the order at first and delivers it after the setting was changed.
     */
    public function test_a_late_delivery_is_saved_with_the_supplier_that_made_it(): void
    {
        $order = $this->order(['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed', 'fulfillment_request_ref' => 'TOPUKH-1']);

        $this->sendTopixWebhook(['order_reference' => 'TOPUKH-1', 'order_status' => 'successful'])->assertStatus(200);

        $this->assertSame([OrderStatus::Completed, 'topix'], [$order->fresh()->status, $order->fresh()->fulfillment_supplier]);
    }

    public function test_an_order_that_nobody_has_got_goes_to_the_supplier_in_the_settings(): void
    {
        $order = $this->order();
        $this->assertNull($order->boundSupplier());

        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, 'limblox'], [$order->status, $order->boundSupplier()]);
        $this->assertCount(1, $this->requestsTo('/orders/smart'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function order(array $attributes = []): Order
    {
        // Both suppliers can sell this package.
        return $this->createRobloxOrder(['payment_method' => 'anajakpay', 'roblox_user_id' => 156, ...$attributes], 'robux_viaid:100')
            ->load(['game', 'package']);
    }
}
