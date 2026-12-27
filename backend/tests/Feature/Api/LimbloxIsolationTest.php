<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesRoblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Robux Send on Limblox must not change Mobile Legends, Free Fire or the Roblox gift cards. This is the regression test
 * of Docs/integrations/limblox/08-testing-and-regression-plan.md, section 3.
 */
class LimbloxIsolationTest extends TestCase
{
    use CreatesRobloxOrders, FakesLimblox, FakesRoblox, FakesTopix, RefreshDatabase, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox(['api_key' => self::LIMBLOX_SANDBOX_KEY]);
        config(['services.bakong.mock_paid' => true, 'services.roblox.pin_driver' => 'stock']);
    }

    public function test_mobile_legends_and_free_fire_stay_on_topix_while_robux_goes_to_limblox(): void
    {
        $this->fakeRoblox();
        $this->fakeTopix(['/track_order' => $this->tracked('successful')]);
        $this->fakeLimblox();

        $mlbb = $this->topixPackage('mlbb:55', '0.99');
        $freeFire = $this->topixPackage('freefire_sg:100', '1.10');
        $robux = $this->topixPackage('robux_viaid:100', '0.83');

        $this->postJson('/api/orders', ['game' => 'mlbb', 'package_id' => $mlbb->id, 'player_id' => '123456789', 'zone_id' => '1234'])->assertStatus(201);
        $this->postJson('/api/orders', ['game' => 'freefire', 'package_id' => $freeFire->id, 'player_id' => '1234567890'])->assertStatus(201);
        $this->postJson('/api/orders', ['game' => 'roblox', 'package_id' => $robux->id, 'player_id' => 'builder_kh', 'age_verified' => true])->assertStatus(201);

        $orders = Order::with('game')->orderBy('id')->get()->keyBy(fn (Order $order): string => $order->game->slug);
        $this->assertNull($orders['mlbb']->roblox_user_id);
        $this->assertNull($orders['freefire']->roblox_user_id);
        $this->assertSame(156, $orders['roblox']->roblox_user_id);

        $this->artisan('payments:poll-pending')->assertSuccessful();

        // Mobile Legends and Free Fire get the same request to Topix as without Limblox.
        $topix = collect($this->requestsTo('/topix_reseller_topup_api'))->keyBy(fn (Request $request): string => $request->data()['game']);
        $this->assertSame(['freefire_sg', 'mlbb'], $topix->keys()->sort()->values()->all());
        $mlbbData = $topix['mlbb']->data();
        $this->assertSame(
            ['game' => 'mlbb', 'userid' => '123456789', 'serverid' => '1234', 'denom' => '55'],
            array_diff_key($mlbbData, ['reference' => 0, 'api_key' => 0]),
        );
        $this->assertSame("TOPUKH-{$orders['mlbb']->idempotencyKey()}", $mlbbData['reference']);
        $this->assertSame('test-key', $mlbbData['api_key']);
        $freeFireData = $topix['freefire_sg']->data();
        $this->assertSame(
            ['game' => 'freefire_sg', 'userid' => '1234567890', 'denom' => '100'],
            array_diff_key($freeFireData, ['reference' => 0, 'api_key' => 0]),
        );
        $this->assertSame("TOPUKH-{$orders['freefire']->idempotencyKey()}", $freeFireData['reference']);

        $this->assertSame(
            ['topix', 'topix', 'limblox'],
            [$orders['mlbb']->fresh()->fulfillment_supplier, $orders['freefire']->fresh()->fulfillment_supplier, $orders['roblox']->fresh()->fulfillment_supplier],
        );

        // Only Robux Send reaches Limblox.
        $smartOrders = $this->requestsTo('/orders/smart');
        $this->assertCount(1, $smartOrders);
        $this->assertSame([
            'robloxUserId' => '156',
            'robux' => 100,
            'maxRatePer1k' => 8.3,
            'allowedRoutes' => ['instant'],
            'externalId' => $orders['roblox']->order_number,
        ], $smartOrders[0]->data());

        // Topix still settles its own orders.
        $this->sendTopixWebhook(['order_reference' => $orders['mlbb']->fresh()->fulfillment_request_ref, 'order_status' => 'successful'])
            ->assertStatus(200);
        $this->assertSame(OrderStatus::Completed, $orders['mlbb']->fresh()->status);
    }

    public function test_a_gift_card_in_usd_still_comes_from_our_stock(): void
    {
        PinCode::factory()->create();
        $this->fakeLimblox();

        $this->postJson('/api/orders', [
            'game' => 'roblox',
            'package_id' => Package::where('primary_sku', 'RBX-PIN-10')->sole()->id,
            'player_id' => 'Builder_KH',
            'age_verified' => true,
        ])->assertStatus(201);
        $this->artisan('payments:poll-pending')->assertSuccessful();

        $order = Order::sole();
        $this->assertSame([OrderStatus::Completed, 'stock'], [$order->status, $order->fulfillment_supplier]);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
        $this->assertSame([], $this->requestsTo('/balance'));
    }

    public function test_a_wrong_global_setting_limblox_refuses_the_other_games(): void
    {
        Exceptions::fake();
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55', '0.99');
        config(['services.supplier.driver' => 'limblox']);

        $this->postJson('/api/orders', ['game' => 'mlbb', 'package_id' => $package->id, 'player_id' => '123456789', 'zone_id' => '1234'])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame([], $this->requestsTo('/topix_reseller_topup_api'));
        $this->assertSame([], $this->requestsTo('/orders/smart'));
        $this->assertSame('Supplier driver [limblox] cannot deliver mlbb.', Exceptions::reported()[0]->getMessage());
    }

    public function test_the_mock_driver_of_robux_is_recorded_with_its_own_name(): void
    {
        config(['services.roblox.supplier_driver' => 'mock']);
        $this->topixPackage('robux_viaid:100', '0.83');
        $order = $this->createRobloxOrder(['roblox_user_id' => 156], 'robux_viaid:100');

        $this->assertSame(0, $this->deliver($order));

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame('mock', $order->fulfillment_supplier);
        $this->assertSame("MOCK-SMLE-{$order->order_number}", $order->fulfillment_ref);
    }
}
