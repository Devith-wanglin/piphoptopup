<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\Package;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Free Fire uses the order flow of MLBB. These tests cover what differs, and one payment on each way to delivery.
 */
class FreeFireOrderTest extends TestCase
{
    use RefreshDatabase;

    private const string ORDER_URL = '/api/orders/TKH-20250101-0001';

    private const array SUMMARY = [
        'order_number' => 'TKH-20250101-0001',
        'status' => 'pending_payment',
        'game' => 'freefire',
        'package_name' => '100 Diamonds',
        'delivery_type' => 'api_direct',
        'player_id' => '1234567890',
        'zone_id' => null,
        'player_name' => 'FFPlayer7890',
        'amount_usd' => '1.09',
        'amount_khr' => 4400,
    ];

    private const array PAYMENT = [
        'method' => 'bakong',
        'qr_string' => 'MOCK-KHQR|TKH-20250101-0001|4400|KHR',
        'qr_image_url' => null,
        'expires_at' => '2025-01-01T12:30:00Z',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.freefire.lookup_driver' => 'mock',
            'services.bakong.driver' => 'mock',
            'services.bakong.mock_paid' => true,
            'services.bakong.webhook_secret' => 'test-webhook-secret',
            'services.bakong.exchange_rate' => 4000,
            'services.supplier.driver' => 'mock',
        ]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
    }

    public function test_it_creates_an_order_without_a_zone(): void
    {
        $response = $this->postJson('/api/orders', $this->payload());

        $response->assertStatus(201)
            ->assertExactJson([
                'public_token' => Order::sole()->public_token,
                ...self::SUMMARY,
                'payment' => [...self::PAYMENT, 'reference' => 'TKH-20250101-0001'],
                'created_at' => '2025-01-01T12:00:00Z',
            ]);

        $order = Order::sole();
        $this->assertSame('freefire', $order->game->slug);
        $this->assertSame('0.90', $order->cost_price_snapshot);
        $this->assertSame('2025-01-01T12:30:00Z', $order->expires_at->toIso8601ZuluString());
    }

    public function test_it_ignores_a_zone_and_a_nickname_sent_by_the_client(): void
    {
        $this->postJson('/api/orders', $this->payload(['zone_id' => 'abc', 'nickname' => 'Spoofed', 'player_name' => 'Spoofed']))
            ->assertStatus(201)
            ->assertJsonPath('zone_id', null)
            ->assertJsonPath('player_name', 'FFPlayer7890');

        $this->assertNull(Order::sole()->zone_id);
    }

    public function test_it_rejects_an_unknown_player_without_saving(): void
    {
        $this->post('/api/orders', $this->payload(['player_id' => '0001234567']))
            ->assertStatus(422)
            ->assertExactJson([
                'error' => ['code' => 'INVALID_PLAYER', 'message' => 'Player UID not found'],
            ]);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_it_returns_404_for_a_package_of_another_game(): void
    {
        $mlbbPackage = Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail();

        $this->post('/api/orders', $this->payload(['package_id' => $mlbbPackage->id]))
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PACKAGE_NOT_FOUND');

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

    public function test_a_pending_order_can_be_polled(): void
    {
        $this->postJson('/api/orders', $this->payload())->assertStatus(201);

        $this->getJson(self::ORDER_URL)
            ->assertStatus(200)
            ->assertExactJson([
                'data' => [
                    ...self::SUMMARY,
                    'payment' => self::PAYMENT,
                    'supplier_ref' => null,
                    'delivered_pin' => null,
                    'created_at' => '2025-01-01T12:00:00Z',
                    'paid_at' => null,
                    'completed_at' => null,
                ],
            ]);
    }

    public function test_an_order_paid_through_the_webhook_is_delivered(): void
    {
        $this->postJson('/api/orders', $this->payload())->assertStatus(201);
        $this->travel(90)->seconds();

        $this->postJson('/webhook/bakong', [
            'external_ref' => 'TKH-20250101-0001',
            'amount' => 4400,
            'currency' => 'KHR',
            'transaction_hash' => 'first-payment',
            'timestamp' => '2025-01-01T12:01:30Z',
            'md5_hash' => md5('TKH-20250101-0001|4400.00|KHR|test-webhook-secret'),
        ])->assertStatus(200);

        $this->assertDelivered();
    }

    public function test_an_order_paid_and_found_by_polling_is_delivered(): void
    {
        $this->postJson('/api/orders', $this->payload())->assertStatus(201);
        $this->travel(90)->seconds();

        $this->artisan('payments:poll-pending')
            ->expectsOutput('Checked: 1, confirmed: 1, errors: 0')
            ->assertSuccessful();

        $this->assertDelivered();
    }

    private function assertDelivered(): void
    {
        $this->getJson(self::ORDER_URL)
            ->assertStatus(200)
            ->assertExactJson([
                'data' => [
                    'order_number' => 'TKH-20250101-0001',
                    'status' => 'completed',
                    'supplier_ref' => 'MOCK-SMLE-TKH-20250101-0001',
                    'paid_at' => '2025-01-01T12:01:30Z',
                    'completed_at' => '2025-01-01T12:01:30Z',
                ],
            ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'game' => 'freefire',
            'package_id' => Package::where('primary_sku', 'FF-DIA-100')->firstOrFail()->id,
            'player_id' => '1234567890',
            ...$overrides,
        ];
    }
}
