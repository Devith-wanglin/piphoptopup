<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Support\ServiceMode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakesTopix;
use Tests\TestCase;

/**
 * SERVICE_MODE=mock: everything runs like with the real GameCore, but no request leaves the computer.
 */
class MockGameCoreTest extends TestCase
{
    use FakesTopix, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        // Without the protection that TestCase turns on, and with a real key that must not be used.
        Http::swap(new Factory);
        config(['services.mode' => 'mock', 'services.gamecore.api_key' => 'gc_live_real', 'services.bakong.mock_paid' => true]);
        ServiceMode::enforce();
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_the_fallback_from_limblox_to_gamecore_and_back(): void
    {
        $package = $this->topixPackage('robux_viaid:400', '3.99');
        $this->artisan('gamecore:mock-fallback')->expectsOutputToContain('LimbLox has 0 Robux now.')->assertExitCode(0);
        $this->start('400 Robux', 'top_up');

        $this->getJson('/api/stock/roblox')->assertJsonPath('available_robux', 0)->assertJsonPath('also_available', [400]);
        $order = $this->buy($package->id);

        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->assertStringStartsWith('mock-', $order->supplier_ref);

        $this->travelTo(now()->addDay()->startOfDay());
        $this->artisan('gamecore:mock-fallback off')->assertExitCode(0);
        $this->assertSame('mock', $this->buy($package->id)->fulfillment_supplier);
        Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://gamecore.mock/') || $request->header('X-Api-Key') === ['gc_live_real']);
    }

    public function test_a_gift_card_with_an_invented_code(): void
    {
        $this->artisan('gamecore:sync-catalog')->assertExitCode(0);
        $package = $this->start('800 Robux', 'card')['packages'][0];

        $order = $this->buy($package['id']);

        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'completed');
        $this->assertStringStartsWith('TEST-', $this->getJson("/api/orders/t/{$order->public_token}")->json('data.delivered_pin'));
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
    private function start(string $name, string $kind): array
    {
        $find = fn (array $data): array => collect($data['products'])->where('name', $name)->where('kind', $kind)->sole();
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
