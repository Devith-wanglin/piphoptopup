<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\TestCase;

class RobloxOrderTest extends TestCase
{
    use CreatesRobloxOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.roblox.pin_driver' => 'stock',
            'services.bakong.driver' => 'mock',
            'services.bakong.mock_paid' => true,
            'services.bakong.exchange_rate' => 4000,
        ]);
        Queue::fake([NotifyAdminJob::class]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
    }

    public function test_a_customer_buys_a_gift_card_and_reads_the_pin(): void
    {
        PinCode::factory()->create(['code' => 'ABCD-1234-5678']);

        $created = $this->postJson('/api/orders', $this->payload())
            ->assertStatus(201)
            ->assertJson([
                'game' => 'roblox',
                'package_name' => '$10 Gift Card',
                'player_id' => 'Builder_KH',
                'zone_id' => null,
                'player_name' => 'Builder_KH',
                'amount_usd' => '10.79',
            ]);
        $number = $created->json('order_number');
        $pinRequest = ['public_token' => $created->json('public_token')];
        $this->assertTrue(Order::sole()->age_verified);
        // Not before the payment
        $this->postJson("/api/orders/{$number}/pin", $pinRequest)->assertStatus(404);

        $this->artisan('payments:poll-pending')->assertSuccessful();

        $status = $this->getJson("/api/orders/{$number}")->assertStatus(200)->assertJsonPath('data.status', 'completed');
        $this->assertStringNotContainsString('5678', $status->getContent());
        $this->assertStringNotContainsString('public_token', $status->getContent());
        // Anyone can guess the order number, but nobody the token.
        $this->getJson("/api/orders/t/{$pinRequest['public_token']}")
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.delivered_pin', 'ABCD-1234-5678');
        $this->postJson("/api/orders/{$number}/pin", $pinRequest)
            ->assertStatus(200)
            ->assertExactJson(['data' => ['order_number' => $number, 'code' => 'ABCD-1234-5678', 'value_usd' => '10.00']]);
    }

    public function test_the_pin_needs_the_token_of_the_same_order(): void
    {
        PinCode::factory()->count(2)->create();
        $first = $this->postJson('/api/orders', $this->payload())->json();
        $second = $this->postJson('/api/orders', $this->payload())->json();
        $this->artisan('payments:poll-pending')->assertSuccessful();
        $notFound = ['error' => ['code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found']];

        $this->assertNotSame($first['public_token'], $second['public_token']);
        foreach ([$second['public_token'], 'guess', $first['order_number']] as $token) {
            $this->postJson("/api/orders/{$first['order_number']}/pin", ['public_token' => $token])
                ->assertStatus(404)
                ->assertExactJson($notFound);
        }
        $this->postJson('/api/orders/TKH-20250101-9999/pin', ['public_token' => $first['public_token']])
            ->assertStatus(404)
            ->assertExactJson($notFound);
        $this->postJson("/api/orders/{$first['order_number']}/pin")->assertStatus(400);
    }

    public function test_reading_a_pin_is_rate_limited(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/orders/TKH-20250101-0001/pin', ['public_token' => 'guess'])->assertStatus(404);
        }

        $this->postJson('/api/orders/TKH-20250101-0001/pin', ['public_token' => 'guess'])->assertStatus(429);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidOrders')]
    public function test_it_rejects_wrong_input_without_saving(array $overrides, string $field): void
    {
        PinCode::factory()->create();

        $this->postJson('/api/orders', [...$this->payload(), ...$overrides])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => [$field]]]);

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidOrders(): array
    {
        return [
            'age not confirmed' => [['age_verified' => false], 'age_verified'],
            'age missing' => [['age_verified' => null], 'age_verified'],
            'username too short' => [['player_id' => 'ab'], 'player_id'],
            'username too long' => [['player_id' => 'abcdefghijklmnopqrstu'], 'player_id'],
            'username with a space' => [['player_id' => 'Builder KH'], 'player_id'],
            'username with two underscores' => [['player_id' => 'a_b_c'], 'player_id'],
            'underscore at the end' => [['player_id' => 'Builder_'], 'player_id'],
        ];
    }

    public function test_other_games_do_not_ask_for_the_age(): void
    {
        config(['services.mlbb.lookup_driver' => 'mock']);

        $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail()->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
        ])->assertStatus(201);

        $this->assertFalse(Order::sole()->age_verified);
    }

    public function test_nobody_can_pay_for_a_gift_card_that_is_out_of_stock(): void
    {
        PinCode::factory()->create(['value_usd' => 25]);

        $this->postJson('/api/orders', $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PIN_OUT_OF_STOCK');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_production_answers_503_with_the_mock_driver(): void
    {
        config(['services.roblox.pin_driver' => 'mock']);
        PinCode::factory()->create();
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->postJson('/api/orders', $this->payload())
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_the_last_pin_goes_to_the_first_customer_who_pays(): void
    {
        PinCode::factory()->create();
        $this->postJson('/api/orders', $this->payload())->assertStatus(201);
        $this->postJson('/api/orders', $this->payload())->assertStatus(201);

        $this->artisan('payments:poll-pending')->assertSuccessful();

        $this->assertSame(
            [OrderStatus::Completed, OrderStatus::ManualReview],
            Order::orderBy('id')->get()->map(fn (Order $order): OrderStatus => $order->status)->all(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'game' => 'roblox',
            'package_id' => Package::where('primary_sku', 'RBX-PIN-10')->firstOrFail()->id,
            'player_id' => 'Builder_KH',
            'age_verified' => true,
        ];
    }
}
