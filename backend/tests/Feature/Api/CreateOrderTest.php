<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Services\Games\MlbbService;
use App\Services\Payment\MockBakongDriver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CreateOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mlbb.lookup_driver' => 'mock',
            'services.bakong.driver' => 'mock',
            'services.bakong.exchange_rate' => 4000,
        ]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
    }

    public function test_it_creates_an_order_in_the_contract_shape(): void
    {
        $response = $this->postJson('/api/orders', $this->payload());
        $order = Order::sole();

        $response->assertStatus(201)
            ->assertExactJson([
                'public_token' => $order->public_token,
                'order_number' => 'TKH-20250101-0001',
                'status' => 'pending_payment',
                'game' => 'mlbb',
                'package_name' => '56 Diamonds',
                'delivery_type' => 'api_direct',
                'player_id' => '123456789',
                'zone_id' => '1234',
                'player_name' => 'Player6789',
                'amount_usd' => '0.99',
                'amount_khr' => 4000,
                'payment' => [
                    'method' => 'bakong',
                    'qr_string' => 'MOCK-KHQR|TKH-20250101-0001|4000|KHR',
                    'qr_image_url' => null,
                    'deeplink_url' => null,
                    'expires_at' => '2025-01-01T12:30:00Z',
                    'reference' => 'TKH-20250101-0001',
                ],
                'created_at' => '2025-01-01T12:00:00Z',
            ]);
        $this->assertSame('0.80', $order->cost_price_snapshot);
        $this->assertSame('MOCK-KHQR|TKH-20250101-0001|4000|KHR', $order->qr_string);
        $this->assertSame('2025-01-01T12:30:00Z', $order->expires_at->toIso8601ZuluString());
        $this->assertNull($order->user_id);
    }

    public function test_the_snapshot_keeps_the_cost_at_order_time(): void
    {
        $this->postJson('/api/orders', $this->payload())->assertStatus(201);

        Package::where('primary_sku', 'MLBB-DIA-56')->update(['cost_price' => '0.90']);

        $this->assertSame('0.80', Order::sole()->cost_price_snapshot);
    }

    public function test_it_ignores_a_player_name_sent_by_the_client(): void
    {
        $this->postJson('/api/orders', $this->payload(['player_name' => 'Spoofed', 'amount_usd' => '0.01']))
            ->assertStatus(201)
            ->assertJsonPath('player_name', 'Player6789')
            ->assertJsonPath('amount_usd', '0.99');
    }

    public function test_it_numbers_orders_of_the_same_day_in_sequence(): void
    {
        $this->postJson('/api/orders', $this->payload())->assertJsonPath('order_number', 'TKH-20250101-0001');
        $this->postJson('/api/orders', $this->payload())->assertJsonPath('order_number', 'TKH-20250101-0002');
    }

    public function test_the_numbers_start_again_at_midnight_in_cambodia(): void
    {
        $this->travelTo(Carbon::parse('2025-01-01 23:59:59', 'Asia/Phnom_Penh'));
        $this->postJson('/api/orders', $this->payload())
            ->assertJsonPath('order_number', 'TKH-20250101-0001')
            ->assertJsonPath('created_at', '2025-01-01T16:59:59Z');

        $this->travelTo(Carbon::parse('2025-01-02 00:00:00', 'Asia/Phnom_Penh'));
        $this->postJson('/api/orders', $this->payload())
            ->assertJsonPath('order_number', 'TKH-20250102-0001')
            ->assertJsonPath('created_at', '2025-01-01T17:00:00Z');
    }

    public function test_it_rejects_an_unknown_player_without_saving(): void
    {
        $this->post('/api/orders', $this->payload(['player_id' => '000000000']))
            ->assertStatus(422)
            ->assertExactJson([
                'error' => ['code' => 'INVALID_PLAYER', 'message' => 'Player ID or Zone ID not found'],
            ]);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_it_returns_404_for_a_package_that_cannot_be_bought(): void
    {
        $inactive = Package::where('primary_sku', 'MLBB-DIA-11')->firstOrFail();
        $inactive->update(['is_active' => false]);
        $otherGame = Game::create(['slug' => 'other-game', 'name' => 'Other Game', 'input_type' => 'uid']);
        $foreign = $otherGame->packages()->create([
            'name' => 'Other',
            'primary_sku' => 'OTHER-1',
            'cost_price' => '1.00',
            'sell_price' => '2.00',
        ]);

        foreach ([999999, $inactive->id, $foreign->id] as $packageId) {
            $this->post('/api/orders', $this->payload(['package_id' => $packageId]))
                ->assertStatus(404)
                ->assertExactJson([
                    'error' => ['code' => 'PACKAGE_NOT_FOUND', 'message' => 'Package is not available'],
                ]);
        }

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidFields')]
    public function test_it_returns_400_when_validation_fails(array $overrides, string $field): void
    {
        $this->post('/api/orders', array_filter($this->payload($overrides), fn (mixed $value): bool => $value !== null))
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['code', 'message', 'details' => [$field]]]);

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidFields(): array
    {
        return [
            'missing game' => [['game' => null], 'game'],
            'game that is not sold yet' => [['game' => 'pubg'], 'game'],
            'missing package' => [['package_id' => null], 'package_id'],
            'package not a number' => [['package_id' => 'abc'], 'package_id'],
            'missing player' => [['player_id' => null], 'player_id'],
            'player too short' => [['player_id' => '12345'], 'player_id'],
            'player not digits' => [['player_id' => '12345678a'], 'player_id'],
            'missing zone' => [['zone_id' => null], 'zone_id'],
            'zone too long' => [['zone_id' => '123456'], 'zone_id'],
            'empty payment method' => [['payment_method' => ''], 'payment_method'],
            'gateway instead of a payment method' => [['payment_method' => 'anajakpay'], 'payment_method'],
        ];
    }

    /**
     * @param  array<string, string>  $choice
     */
    #[DataProvider('paymentMethods')]
    public function test_every_payment_method_is_paid_and_delivered_in_mock_mode(array $choice, string $stored): void
    {
        config(['services.bakong.mock_paid' => true, 'services.supplier.driver' => 'mock']);
        Http::fake();

        $this->postJson('/api/orders', $this->payload($choice))
            ->assertStatus(201)
            ->assertJsonPath('payment.method', $stored)
            ->assertJsonPath('payment.qr_string', 'MOCK-KHQR|TKH-20250101-0001|4000|KHR');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');

        $this->assertSame(OrderStatus::Completed, Order::sole()->status);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function paymentMethods(): array
    {
        return [
            'no choice' => [[], 'bakong'],
            'Bakong KHQR' => [['payment_method' => 'bakong_khqr'], 'bakong'],
            'ABA Pay' => [['payment_method' => 'aba_khqr'], 'aba_khqr'],
        ];
    }

    public function test_it_returns_503_without_saving_when_the_qr_fails(): void
    {
        $this->mock(MockBakongDriver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('generateQr')->once()->andThrow(new RuntimeException('timeout'));
        });

        $this->post('/api/orders', $this->payload())
            ->assertStatus(503)
            ->assertExactJson([
                'error' => [
                    'code' => 'PAYMENT_UNAVAILABLE',
                    'message' => 'Unable to generate a payment QR right now. Please try again.',
                ],
            ]);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_it_returns_503_without_saving_when_production_uses_the_mock_lookup(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->post('/api/orders', $this->payload())
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_it_returns_503_without_saving_when_production_uses_the_mock_bakong(): void
    {
        $this->mock(MlbbService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('lookupPlayer')->once()->andReturn([
                'valid' => true,
                'ign' => 'Player6789',
                'user_id' => '123456789',
                'zone_id' => '1234',
                'region' => 'KH',
            ]);
        });
        $payload = $this->payload();
        $this->app->detectEnvironment(fn (): string => 'production');
        Log::spy();

        $this->post('/api/orders', $payload)
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'PAYMENT_UNAVAILABLE');

        Log::shouldHaveReceived('critical')->with('bakong.mock_driver_in_production')->once();
        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail()->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            ...$overrides,
        ];
    }
}
