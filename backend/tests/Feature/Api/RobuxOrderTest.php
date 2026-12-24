<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Robux go to the account of the player, and gift cards are codes. Both are packages of the game Roblox.
 */
class RobuxOrderTest extends TestCase
{
    use FakesTopix, RefreshDatabase, RunsDeliveries;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        config(['services.roblox.pin_driver' => 'stock', 'services.bakong.mock_paid' => true]);
        $this->package = $this->topixPackage('robux_viaid:100');
    }

    public function test_a_customer_pays_and_gets_robux(): void
    {
        $this->fakeTopix();

        $created = $this->order($this->package)
            ->assertStatus(201)
            ->assertJson(['game' => 'roblox', 'delivery_type' => 'api_direct', 'player_id' => 'Builder_KH', 'player_name' => 'ProGamerKH']);
        $order = Order::sole();
        $this->assertTrue($order->age_verified);
        // The mock payment confirms the order, and the delivery runs at once in the tests.
        $this->artisan('payments:poll-pending')->assertSuccessful();

        $statusUrl = "/api/orders/t/{$created->json('public_token')}";
        $this->getJson($statusUrl)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.delivery_type', 'api_direct');

        $this->sendTopixWebhook(['order_reference' => $order->fresh()->fulfillment_request_ref, 'order_status' => 'successful'])
            ->assertStatus(200);

        $this->getJson($statusUrl)->assertJsonPath('data.status', 'completed')->assertJsonPath('data.supplier_ref', 'TPX-1');
        // There is no code to show.
        $this->postJson("/api/orders/{$order->order_number}/pin", ['public_token' => $order->public_token])->assertStatus(404);
    }

    public function test_nobody_can_send_robux_to_an_account_that_does_not_exist(): void
    {
        $this->fakeTopix(['/checkid' => Http::response(['code' => '404', 'message' => 'User ID not found'], 404)]);

        $this->order($this->package)->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PLAYER');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_gift_card_still_comes_from_the_stock_and_needs_no_lookup(): void
    {
        PinCode::factory()->create();

        $this->order(Package::where('primary_sku', 'RBX-PIN-10')->sole())
            ->assertStatus(201)
            ->assertJson(['delivery_type' => 'pin_stock', 'player_name' => 'Builder_KH']);
        $this->artisan('payments:poll-pending')->assertSuccessful();

        $this->assertSame([OrderStatus::Completed, 'stock'], [Order::sole()->status, Order::sole()->fulfillment_supplier]);
        Http::assertNothingSent();
    }

    public function test_the_price_list_says_how_long_a_delivery_takes(): void
    {
        $this->topixPackage('mlbb:55');

        $times = fn (string $game): array => array_column(
            $this->getJson("/api/packages?game={$game}")->json('packages'),
            'delivery_time',
            'sku',
        );

        $this->assertSame(['1-5 seconds', 'Up to 7 days'], [$times('roblox')['RBX-PIN-10'], $times('roblox')['robux_viaid:100']]);
        $this->assertSame(['1-5 seconds', '1-3 minutes'], [$times('mlbb')['MLBB-DIA-56'], $times('mlbb')['mlbb:55']]);
    }

    public function test_the_mock_lookup_is_for_development_only(): void
    {
        $this->fakeTopix();
        config(['services.roblox.lookup_driver' => 'mock']);
        $this->order($this->package)->assertStatus(201)->assertJsonPath('player_name', 'Builder_KH');
        $this->order($this->package, '000Builder')->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PLAYER');

        $this->app->detectEnvironment(fn (): string => 'production');

        $this->order($this->package)->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
    }

    private function order(Package $package, string $username = 'Builder_KH'): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'roblox',
            'package_id' => $package->id,
            'player_id' => $username,
            'age_verified' => true,
        ]);
    }
}
