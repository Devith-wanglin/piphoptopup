<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Exceptions\PermanentSupplierException;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use App\Services\Orders\FulfillmentService;
use App\Services\Supplier\RobloxPinDriver;
use App\Support\ServiceMode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class ServiceModeTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    #[DataProvider('unsafeSettings')]
    public function test_mock_mode_does_not_start_with_a_real_service(string $setting, mixed $value): void
    {
        config(['services.mode' => 'mock', $setting => $value]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($setting);
        ServiceMode::enforce();
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function unsafeSettings(): array
    {
        return [
            'AnajakPay' => ['services.bakong.driver', 'anajakpay'],
            'Bakong' => ['services.bakong.driver', 'real'],
            'no payment driver' => ['services.bakong.driver', null],
            'Topix' => ['services.supplier.driver', 'topix'],
            'The Nexus' => ['services.supplier.driver', 'nexus'],
            'wrong case' => ['services.supplier.driver', 'Mock'],
            'Limblox' => ['services.roblox.supplier_driver', 'limblox'],
            'gift cards from the stock' => ['services.roblox.pin_driver', 'stock'],
            'gift cards from FazerCards' => ['services.roblox.pin_supplier', 'fazercards'],
            'MLBB lookup' => ['services.mlbb.lookup_driver', 'topix'],
            'Free Fire lookup' => ['services.freefire.lookup_driver', 'topix'],
            'Roblox lookup' => ['services.roblox.lookup_driver', 'roblox'],
            'orders at Topix without money' => ['services.topix.allow_mock_payments', true],
            'Telegram' => ['services.telegram.driver', 'real'],
        ];
    }

    /**
     * Without the setting, only production may use real drivers.
     */
    #[DataProvider('modes')]
    public function test_only_an_explicit_choice_allows_real_drivers(?string $mode, string $environment, bool $isAllowed): void
    {
        config(['services.mode' => $mode, 'services.supplier.driver' => 'topix']);
        $this->app->detectEnvironment(fn (): string => $environment);

        if (! $isAllowed) {
            $this->expectException(RuntimeException::class);
        }
        ServiceMode::enforce();

        $this->assertFalse(ServiceMode::isMock());
    }

    /**
     * @return array<string, array{string|null, string, bool}>
     */
    public static function modes(): array
    {
        return [
            'live' => ['live', 'local', true],
            'missing' => [null, 'local', false],
            'empty' => ['', 'staging', false],
            'typing error' => ['Live', 'local', false],
            'unknown' => ['test', 'production', false],
            'mock in production' => ['mock', 'production', false],
            'missing in production' => [null, 'production', true],
        ];
    }

    public function test_the_error_does_not_show_a_key_in_the_wrong_line(): void
    {
        config(['services.mode' => 'mock', 'services.supplier.driver' => 'a-secret-key']);

        try {
            ServiceMode::enforce();
            $this->fail('It started.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('a-secret-key', $e->getMessage());
        }
    }

    public function test_mock_mode_sends_no_request(): void
    {
        // Without the protection that TestCase turns on.
        Http::swap(new Factory);
        config(['services.mode' => 'mock']);
        ServiceMode::enforce();

        $this->expectException(StrayRequestException::class);
        Http::get('http://127.0.0.1:9');
    }

    public function test_mock_mode_sells_and_delivers_a_gift_card_in_usd_from_the_stock(): void
    {
        $package = $this->giftCard('RBX-PIN-10');
        $pin = PinCode::factory()->create();
        config(['services.mode' => 'mock']);

        $this->orderGiftCard($package)->assertCreated();

        $order = Order::sole();
        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        app(FulfillmentService::class)->fulfill($order);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame($order->id, $pin->fresh()->order_id);
    }

    public function test_mock_mode_sells_no_gift_card_in_robux(): void
    {
        $package = $this->giftCard('RBX-PIN-800 Robux');
        config(['services.mode' => 'mock']);

        $this->orderGiftCard($package)->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * An order that is in the database already, for example from before the switch to mock mode.
     */
    public function test_mock_mode_delivers_no_gift_card_in_robux_of_an_older_order(): void
    {
        $order = $this->createOrder(
            ['zone_id' => null, 'status' => OrderStatus::Paid, 'paid_at' => now()],
            $this->giftCard('RBX-PIN-800 Robux'),
        );
        config(['services.mode' => 'mock']);

        foreach (['fulfill', 'fulfillFromStock'] as $method) {
            try {
                app(RobloxPinDriver::class)->{$method}($order);
                $this->fail("{$method} delivered it.");
            } catch (PermanentSupplierException $e) {
                $this->assertStringContainsString('mock mode', $e->getMessage());
            }
        }

        $this->assertNull($order->pinCode()->first());
        $this->assertNull($order->fresh()->fulfillment_supplier);
    }

    private function orderGiftCard(Package $package): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'roblox',
            'package_id' => $package->id,
            'player_id' => 'Builder_KH',
            'age_verified' => true,
        ]);
    }

    private function giftCard(string $sku): Package
    {
        $this->seed(DatabaseSeeder::class);
        $card = Package::where('primary_sku', 'RBX-PIN-10')->sole();
        $card->update(['primary_sku' => $sku]);

        return $card;
    }
}
