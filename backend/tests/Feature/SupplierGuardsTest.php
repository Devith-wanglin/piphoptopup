<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\RunsDeliveries;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

/**
 * Nobody may pay for an order that the suppliers in .env cannot deliver. The tests run as in production, with complete
 * settings, and then take one of them away.
 */
class SupplierGuardsTest extends TestCase
{
    use CreatesRobloxOrders, RefreshDatabase, RunsDeliveries, RunsLiveCode;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.bakong.driver' => 'real',
            'services.bakong.token' => 'test-token',
            'services.bakong.account_id' => 'shop_kh@devb',
            'services.bakong.merchant_name' => 'TopUp Shop',
            'services.bakong.merchant_city' => 'Phnom Penh',
            'services.mlbb.lookup_driver' => 'smileone',
            'services.supplier.driver' => 'smileone',
            'services.roblox.pin_driver' => 'stock',
            'services.roblox.pin_supplier' => 'fazercards',
            'services.smileone' => [
                'base_url' => 'https://smile-one.test/br',
                'uid' => '100',
                'email' => 'shop@example.com',
                'api_key' => 'test-key',
            ],
            'services.nexus.api_key' => 'test-key',
            'services.fazercards.api_key' => 'test-key',
            'services.topix.api_key' => 'test-key',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://smile-one.test/br/smilecoin/api/getrole' => Http::response(['status' => 200, 'username' => 'ProGamerKH'])]);
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
        $this->seed(DatabaseSeeder::class);
        Package::where('primary_sku', 'MLBB-DIA-56')->update(['primary_sku' => '13']);
        PinCode::factory()->create();
        $this->app->detectEnvironment(fn (): string => 'production');
    }

    public function test_production_sells_with_complete_settings(): void
    {
        $this->order('mlbb')->assertStatus(201)->assertJsonPath('player_name', 'ProGamerKH');
        $this->order('roblox')->assertStatus(201);

        Bus::assertNothingDispatched();
    }

    public function test_production_refuses_the_mock_supplier_before_the_customer_pays(): void
    {
        config(['services.supplier.driver' => 'mock']);
        $logs = $this->recordLogs();

        $this->order('mlbb')->assertStatus(503)->assertExactJson(['error' => [
            'code' => 'DELIVERY_UNAVAILABLE',
            'message' => 'Unable to deliver this package right now. Please try again later.',
        ]]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertStringContainsString('supplier.mock_driver_in_production', implode("\n", (array) $logs));
    }

    #[DataProvider('missingSettings')]
    public function test_a_missing_setting_is_503_and_one_alert_per_hour(string $game, string $driver, string $setting, string $envName): void
    {
        config(['services.supplier.driver' => $driver]);
        // The player is still in the cache, so the order gets as far as the check of the supplier.
        $this->order('mlbb');
        Order::query()->delete();
        $supplier = strtok($setting, '.');
        config(["services.{$setting}" => '']);

        foreach (range(1, 3) as $try) {
            $this->order($game)->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertAlerts(1, $supplier, "{$envName} not set");

        $this->travel(59)->minutes();
        $this->order($game)->assertStatus(503);
        $this->assertAlerts(1, $supplier, "{$envName} not set");

        $this->travel(2)->minutes();
        $this->order($game)->assertStatus(503);
        $this->assertAlerts(2, $supplier, "{$envName} not set");
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function missingSettings(): array
    {
        return [
            'The Nexus' => ['mlbb', 'nexus', 'nexus.api_key', 'NEXUS_API_KEY'],
            'Topix' => ['mlbb', 'topix', 'topix.api_key', 'TOPIX_API_KEY'],
            'Smile.one key' => ['mlbb', 'smileone', 'smileone.api_key', 'SMILE_ONE_API_KEY'],
            'Smile.one address' => ['mlbb', 'smileone', 'smileone.base_url', 'SMILE_ONE_BASE_URL'],
            'Smile.one uid' => ['mlbb', 'smileone', 'smileone.uid', 'SMILE_ONE_UID'],
            'Smile.one email' => ['mlbb', 'smileone', 'smileone.email', 'SMILE_ONE_EMAIL'],
            // Also while our own stock still has a PIN.
            'FazerCards' => ['roblox', 'smileone', 'fazercards.api_key', 'FAZERCARDS_API_KEY'],
        ];
    }

    public function test_a_lookup_without_a_key_is_503_and_shares_the_alert_with_the_orders(): void
    {
        config(['services.smileone.api_key' => null, 'services.smileone.uid' => null]);

        $this->postJson('/api/mlbb/lookup', ['user_id' => '123456789', 'zone_id' => '1234'])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
        $this->order('mlbb')->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        Http::assertNothingSent();
        $this->assertAlerts(1, 'smileone', 'SMILE_ONE_UID, SMILE_ONE_API_KEY not set');
    }

    public function test_every_supplier_has_its_own_alert(): void
    {
        config(['services.smileone.api_key' => null, 'services.fazercards.api_key' => null]);

        $this->order('mlbb')->assertStatus(503);
        $this->order('roblox')->assertStatus(503);

        $this->assertAlerts(1, 'smileone', 'SMILE_ONE_API_KEY not set');
        $this->assertAlerts(1, 'fazercards', 'FAZERCARDS_API_KEY not set');
    }

    /**
     * @param  array<string, string>  $settings
     */
    #[DataProvider('unknownSuppliers')]
    public function test_an_unknown_supplier_is_503(string $game, array $settings): void
    {
        config($settings);

        $this->order($game)->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function unknownSuppliers(): array
    {
        return [
            'SUPPLIER_DRIVER' => ['mlbb', ['services.supplier.driver' => 'moogold']],
            'ROBLOX_PIN_SUPPLIER' => ['roblox', ['services.roblox.pin_supplier' => 'moogold']],
        ];
    }

    #[DataProvider('realDrivers')]
    public function test_a_real_supplier_does_not_sell_free_fire(string $driver): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');
        config(['services.supplier.driver' => $driver, 'services.freefire.lookup_driver' => 'mock']);
        Exceptions::fake();

        $this->order('freefire')->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame("Supplier driver [{$driver}] cannot deliver freefire.", Exceptions::reported()[0]->getMessage());
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function realDrivers(): array
    {
        return ['smileone' => ['smileone'], 'nexus' => ['nexus']];
    }

    /**
     * The old supplier may still deliver an order that it has, so the new one must not get it too.
     */
    #[DataProvider('changedSuppliers')]
    public function test_an_order_is_not_sent_to_a_second_supplier(string $game, string $supplier, array $settings): void
    {
        $started = [
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => $supplier,
            'fulfillment_ref' => 'REF-1',
        ];
        $order = $game === 'roblox'
            ? $this->createRobloxOrder($started)
            : $this->createOrder($started, Package::where('primary_sku', '13')->firstOrFail());
        config($settings);

        $this->deliver($order);

        Http::assertNothingSent();
        $this->assertManualReview($order, 'delivery_unclear', $supplier, 'REF-1');
        $this->assertDatabaseHas('pin_codes', ['status' => 'available']);
    }

    /**
     * @return array<string, array{string, string, array<string, string>}>
     */
    public static function changedSuppliers(): array
    {
        return [
            'nexus to smileone' => ['mlbb', 'nexus', ['services.supplier.driver' => 'smileone']],
            'smileone to nexus' => ['mlbb', 'smileone', ['services.supplier.driver' => 'nexus']],
            'topix to nexus' => ['mlbb', 'topix', ['services.supplier.driver' => 'nexus']],
            'fazercards to stock' => ['roblox', 'fazercards', ['services.roblox.pin_supplier' => 'stock']],
        ];
    }

    private function order(string $game): TestResponse
    {
        [$sku, $player] = match ($game) {
            'mlbb' => ['13', ['player_id' => '123456789', 'zone_id' => '1234']],
            'freefire' => ['FF-DIA-100', ['player_id' => '1234567890']],
            'roblox' => ['RBX-PIN-10', ['player_id' => 'Builder_KH', 'age_verified' => true]],
        };

        return $this->postJson('/api/orders', [
            'game' => $game,
            'package_id' => Package::where('primary_sku', $sku)->firstOrFail()->id,
            ...$player,
        ]);
    }

    private function assertAlerts(int $times, string $supplier, string $problem): void
    {
        $alerts = Bus::dispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::SupplierAccessDenied
            && $job->details === ['supplier' => $supplier, 'problem' => $problem]);

        $this->assertCount($times, $alerts);
    }
}
