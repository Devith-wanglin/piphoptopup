<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Inventory\SupplierBalanceService;
use App\Services\Suppliers\GameCoreService;
use App\Support\ServiceMode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakesGameCore;
use Tests\Support\FakesTopix;
use Tests\TestCase;

/**
 * SERVICE_MODE=mock: everything runs like with the real Nexus, but no request leaves the computer.
 */
class MockGameCoreTest extends TestCase
{
    use FakesGameCore, FakesTopix, RefreshDatabase;

    private const string REAL_TOKEN = '170:a-real-token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        // Without the protection that TestCase turns on, and with a real token that must not be used.
        Http::swap(new Factory);
        config(['services.mode' => 'mock', 'services.gamecore.api_key' => self::REAL_TOKEN, 'services.bakong.mock_paid' => true]);
        ServiceMode::enforce();
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_the_fallback_from_limblox_to_nexus_and_back(): void
    {
        $package = $this->topixPackage('robux_viaid:400', '3.99');
        $this->artisan('gamecore:mock-fallback')->expectsOutputToContain('LimbLox has 0 Robux now.')->assertExitCode(0);
        $this->start('roblox:robux-username:400');

        $this->getJson('/api/stock/roblox')->assertJsonPath('available_robux', 0)->assertJsonPath('also_available', [400]);
        $order = $this->buy($package->id);

        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->assertTrue(ctype_digit($order->supplier_ref), $order->supplier_ref);

        $this->travelTo(now()->addDay()->startOfDay());
        $this->artisan('gamecore:mock-fallback off')->assertExitCode(0);
        $this->assertSame('mock', $this->buy($package->id)->fulfillment_supplier);
        Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://gamecore.mock/') || str_contains(json_encode($request->headers()), self::REAL_TOKEN));
    }

    public function test_a_gift_card_with_an_invented_code(): void
    {
        $this->artisan('gamecore:sync-catalog')->assertExitCode(0);
        $package = $this->start('roblox:robux-code:800')['packages'][0];

        $order = $this->buy($package['id']);

        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'completed');
        $this->assertStringStartsWith('TEST-', $this->getJson("/api/orders/t/{$order->public_token}")->json('data.delivered_pin'));
    }

    /**
     * The mock has every product that the owner saw at Nexus, with the same ID, so that all of them can be tried. The other two cannot
     * be sold.
     */
    public function test_the_mock_has_every_product_of_the_account(): void
    {
        $this->artisan('gamecore:sync-catalog')->assertExitCode(0);

        $products = SupplierProduct::whereRelation('supplier', 'code', 'gamecore')->get();
        $canSell = $products->filter(fn (SupplierProduct $product): bool => $product->details['problem'] === null);
        $this->assertEqualsCanonicalizing(array_keys(self::gameCoreIds()), $canSell->pluck('product_code')->all());
        $this->assertCount(31, $products);
        foreach ($canSell as $product) {
            $this->assertSame(self::gameCoreIds()[$product->product_code][2].' ROBUX', $product->details['amount']);
            $this->assertGreaterThan(0, (float) $product->cost_usd);
        }
    }

    public function test_the_mock_knows_our_balance_and_repeats_nothing(): void
    {
        $this->artisan('gamecore:sync-catalog')->assertExitCode(0);
        app(SupplierBalanceService::class)->check('gamecore');
        $this->assertSame('50.0000', Supplier::where('code', 'gamecore')->value('balance_usd'));

        $send = fn (): array => Http::withHeader('Authorization', 'Shop '.config('services.gamecore.api_key'))->post('https://gamecore.mock/api/v3/orders', [
            'product' => self::GAMECORE_CARD, 'deliveryData' => [], 'externalId' => 'TKH-1-abc', 'amount' => 1, 'maxTotalPrice' => 99,
        ])->json();
        $this->assertNull(app(GameCoreService::class)->orderByExternalId('TKH-1-abc'));
        $order = $send();
        $this->assertSame($order['id'], $send()['id']);
        $this->assertSame(['id' => (string) $order['id'], 'product' => self::GAMECORE_CARD], app(GameCoreService::class)->orderByExternalId('TKH-1-abc'));
    }

    public function test_the_command_never_touches_a_live_shop(): void
    {
        config(['services.mode' => 'live']);

        $this->artisan('gamecore:mock-fallback')->assertExitCode(1);
        $this->assertSame(0, SupplierProduct::whereNotNull('name')->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function start(string $productId): array
    {
        $find = fn (array $data): array => collect($data['products'])->where('product_id', $productId)->sole();
        $id = $find($this->getJson('/api/admin/roblox/gamecore')->json('data'))['id'];
        $this->postJson("/api/admin/roblox/gamecore/products/{$id}/link")->assertStatus(200);

        return $find($this->patchJson("/api/admin/roblox/gamecore/products/{$id}", ['is_paused' => false])->assertStatus(200)->json('data'));
    }

    /**
     * The mock of the payment says at once that the order is paid, and the queue of the tests delivers it.
     */
    private function buy(int $packageId): Order
    {
        $token = $this->postJson('/api/orders', [
            'game' => 'roblox', 'package_id' => $packageId, 'player_id' => 'Builder_KH', 'age_verified' => true,
        ])->assertStatus(201)->json('public_token');
        $this->artisan('payments:poll-pending');

        return Order::where('public_token', $token)->sole();
    }
}
