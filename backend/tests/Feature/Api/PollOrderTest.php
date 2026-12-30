<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Package;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PollOrderTest extends TestCase
{
    use RefreshDatabase;

    private const string TOKEN = '3f0f8a52-6d0c-4b52-9b5e-0c6a3f3f2a11';

    private const string URL = '/api/orders/t/'.self::TOKEN;

    private const array EXPIRED_RESPONSE = [
        'data' => [
            'order_number' => 'TKH-20250101-0001',
            'status' => 'failed',
            'failure_reason' => 'payment_expired',
            'note' => 'Payment was not received in time. Please create a new order.',
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
    }

    public function test_a_pending_order_includes_the_payment_block(): void
    {
        $this->createOrder();

        $this->getJson(self::URL)
            ->assertStatus(200)
            ->assertExactJson([
                'data' => [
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
                    ],
                    'supplier_ref' => null,
                    'delivered_pin' => null,
                    'created_at' => '2025-01-01T12:00:00Z',
                    'paid_at' => null,
                    'completed_at' => null,
                ],
            ]);
    }

    public function test_an_unknown_order_returns_404(): void
    {
        $this->get('/api/orders/t/00000000-0000-4000-8000-000000000000')
            ->assertStatus(404)
            ->assertExactJson(['error' => ['code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found']]);
    }

    public function test_an_expired_pending_order_fails_once_and_stays_failed(): void
    {
        $order = $this->createOrder();

        $this->travelTo('2025-01-01 12:30:00');
        $this->getJson(self::URL)->assertJsonPath('data.status', 'pending_payment');

        $this->travelTo('2025-01-01 12:30:01');
        $this->getJson(self::URL)->assertStatus(200)->assertExactJson(self::EXPIRED_RESPONSE);
        $failed = $order->fresh();
        $this->assertSame(OrderStatus::Failed, $failed->status);
        $this->assertSame('payment_expired', $failed->failure_reason);

        $this->travel(1)->hours();
        $this->getJson(self::URL)->assertStatus(200)->assertExactJson(self::EXPIRED_RESPONSE);
        $this->assertTrue($failed->updated_at->equalTo($order->fresh()->updated_at));
    }

    #[DataProvider('openStatuses')]
    public function test_a_paid_order_never_expires_and_has_no_payment_block(OrderStatus $status): void
    {
        $order = $this->createOrder(['status' => $status, 'paid_at' => '2025-01-01 12:01:30']);
        $this->travel(2)->hours();

        $this->getJson(self::URL)
            ->assertStatus(200)
            ->assertJsonPath('data.status', $status->value)
            ->assertJsonPath('data.paid_at', '2025-01-01T12:01:30Z')
            ->assertJsonMissingPath('data.payment')
            ->assertJsonMissingPath('data.cost_price_snapshot');
        $this->assertSame($status, $order->fresh()->status);
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function openStatuses(): array
    {
        return [
            'paid' => [OrderStatus::Paid],
            'processing' => [OrderStatus::Processing],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('closedOrders')]
    public function test_a_closed_order_returns_the_short_contract_shape(array $attributes, array $expected): void
    {
        $this->createOrder($attributes);

        $this->getJson(self::URL)
            ->assertStatus(200)
            ->assertExactJson(['data' => ['order_number' => 'TKH-20250101-0001', ...$expected]]);
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function closedOrders(): array
    {
        return [
            'completed' => [
                [
                    'status' => OrderStatus::Completed,
                    'supplier_ref' => 'SMLE-XYZ-123',
                    'paid_at' => '2025-01-01 12:01:30',
                    'completed_at' => '2025-01-01 12:01:33',
                ],
                [
                    'status' => 'completed',
                    'supplier_ref' => 'SMLE-XYZ-123',
                    'paid_at' => '2025-01-01T12:01:30Z',
                    'completed_at' => '2025-01-01T12:01:33Z',
                ],
            ],
            'manual review' => [
                ['status' => OrderStatus::ManualReview, 'paid_at' => '2025-01-01 12:01:30'],
                [
                    'status' => 'manual_review',
                    'paid_at' => '2025-01-01T12:01:30Z',
                    'note' => 'We are processing your order manually. Please wait.',
                ],
            ],
            'failed for another reason' => [
                ['status' => OrderStatus::Failed, 'failure_reason' => 'supplier_rejected'],
                [
                    'status' => 'failed',
                    'failure_reason' => 'supplier_rejected',
                    'note' => 'This order could not be completed. Please contact support.',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(array $overrides = []): Order
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail();

        return Order::forceCreate([
            'public_token' => self::TOKEN,
            'order_number' => 'TKH-20250101-0001',
            'game_id' => $package->game_id,
            'package_id' => $package->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            'player_name' => 'Player6789',
            'amount_usd' => '0.99',
            'amount_khr' => 4000,
            'cost_price_snapshot' => '0.80',
            'payment_method' => 'bakong',
            'qr_string' => 'MOCK-KHQR|TKH-20250101-0001|4000|KHR',
            'expires_at' => now()->addMinutes(30),
            'status' => OrderStatus::PendingPayment,
            ...$overrides,
        ]);
    }
}
