<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Models\Package;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class AdminOrdersTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    private const array PAYMENT = [
        'gateway' => 'bakong',
        'md5_hash' => 'd41d8cd98f00b204e9800998ecf8427e',
        'external_ref' => 'TKH-20250101-0001',
        'amount' => '0.99',
        'currency' => 'USD',
        'status' => 'late_payment',
        'raw_payload' => ['transaction_hash' => 'abc123'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2025-01-01 12:00:00');
        $this->seed(DatabaseSeeder::class);
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_it_lists_orders_in_the_contract_shape(): void
    {
        $order = $this->createOrder([
            'status' => OrderStatus::Completed,
            'supplier_ref' => 'SMLE-XYZ-123',
            'completed_at' => '2025-01-01 12:01:33',
        ]);
        $order->transactions()->create(self::PAYMENT);

        $this->getJson('/api/admin/orders')->assertStatus(200)->assertExactJson([
            'data' => [
                [
                    'id' => $order->id,
                    'order_number' => 'TKH-20250101-0001',
                    'status' => 'completed',
                    'game' => 'mlbb',
                    'package_name' => '56 Diamonds',
                    'delivery_type' => 'api_direct',
                    'player_id' => '123456789',
                    'zone_id' => '1234',
                    'player_name' => 'ProGamerKH',
                    'amount_usd' => '0.99',
                    'amount_khr' => 4000,
                    'cost_usd' => '0.80',
                    'profit_usd' => '0.19',
                    'supplier_ref' => 'SMLE-XYZ-123',
                    'payment_mismatch_flag' => false,
                    'created_at' => '2025-01-01T12:00:00Z',
                    'completed_at' => '2025-01-01T12:01:33Z',
                ],
            ],
            'meta' => ['current_page' => 1, 'per_page' => 20, 'total' => 1, 'last_page' => 1],
        ]);
    }

    public function test_the_profit_keeps_the_cost_at_the_time_of_the_order(): void
    {
        $this->createOrder(['cost_price_snapshot' => null]);
        $this->createOrder();
        Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail()->update(['cost_price' => '1.10']);

        $this->getJson('/api/admin/orders')
            ->assertJsonPath('data.0.cost_usd', '0.80')
            ->assertJsonPath('data.0.profit_usd', '0.19')
            // Without a snapshot, only the current cost of the package is known.
            ->assertJsonPath('data.1.cost_usd', '1.10')
            ->assertJsonPath('data.1.profit_usd', '-0.11');
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('filters')]
    public function test_it_filters_orders(string $query, array $expected): void
    {
        $freeFirePackage = Package::where('primary_sku', 'FF-DIA-100')->firstOrFail();

        // The first and the last second of 1 January in Cambodia, and one second before and after them.
        $this->createOrder(['created_at' => '2024-12-31 16:59:59']);
        $this->createOrder(['created_at' => '2024-12-31 17:00:00', 'status' => OrderStatus::ManualReview]);
        $this->createOrder(['created_at' => '2025-01-01 16:59:59', 'zone_id' => null], $freeFirePackage);
        $this->createOrder(['created_at' => '2025-01-01 17:00:00']);

        $response = $this->getJson("/api/admin/orders?{$query}")->assertStatus(200);

        $this->assertSame($expected, $response->json('data.*.order_number'));
        $response->assertJsonPath('meta.total', count($expected));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function filters(): array
    {
        [$dec31, $jan1, $jan1Late, $jan2] = ['TKH-20250101-0001', 'TKH-20250101-0002', 'TKH-20250101-0003', 'TKH-20250101-0004'];

        return [
            'no filter, newest first' => ['', [$jan2, $jan1Late, $jan1, $dec31]],
            'status' => ['status=manual_review', [$jan1]],
            'game' => ['game=mlbb', [$jan2, $jan1, $dec31]],
            'game without zones' => ['game=freefire', [$jan1Late]],
            'unknown game' => ['game=nothing', []],
            'from includes the first second of the day' => ['from=2025-01-01', [$jan2, $jan1Late, $jan1]],
            'to includes the last second of the day' => ['to=2025-01-01', [$jan1Late, $jan1, $dec31]],
            'one day' => ['from=2025-01-01&to=2025-01-01', [$jan1Late, $jan1]],
            'order number' => ["order_number={$jan1}", [$jan1]],
            'part of an order number' => ['order_number=TKH-20250101', []],
            'combined' => ['status=pending_payment&game=mlbb&from=2025-01-01', [$jan2]],
            'empty values' => ['status=&game=&from=&to=&order_number=', [$jan2, $jan1Late, $jan1, $dec31]],
        ];
    }

    public function test_it_paginates(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->createOrder();
        }

        $response = $this->getJson('/api/admin/orders?page=2&per_page=2')->assertStatus(200);

        $this->assertSame(['TKH-20250101-0003', 'TKH-20250101-0002'], $response->json('data.*.order_number'));
        $response->assertJsonPath('meta', ['current_page' => 2, 'per_page' => 2, 'total' => 5, 'last_page' => 3]);
    }

    #[DataProvider('invalidFilters')]
    public function test_it_rejects_invalid_filters(string $query, string $field): void
    {
        $this->getJson("/api/admin/orders?{$query}")
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => [$field]]]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidFilters(): array
    {
        return [
            'unknown status' => ['status=done', 'status'],
            'other date format' => ['from=01/01/2025', 'from'],
            'to before from' => ['from=2025-01-02&to=2025-01-01', 'to'],
            'too many per page' => ['per_page=101', 'per_page'],
            'page zero' => ['page=0', 'page'],
        ];
    }

    public function test_it_shows_an_order_with_its_payments(): void
    {
        $order = $this->createOrder([
            'status' => OrderStatus::ManualReview,
            'failure_reason' => 'late_payment',
            'expires_at' => '2025-01-01 12:30:00',
            'paid_at' => '2025-01-01 12:40:00',
        ]);
        $transaction = $order->transactions()->create(self::PAYMENT);

        $this->getJson("/api/admin/orders/{$order->id}")->assertStatus(200)->assertExactJson([
            'data' => [
                'id' => $order->id,
                'order_number' => 'TKH-20250101-0001',
                'status' => 'manual_review',
                'failure_reason' => 'late_payment',
                'payment_mismatch_flag' => false,
                'payment_mismatch_notes' => null,
                'game' => 'mlbb',
                'package_name' => '56 Diamonds',
                'delivery_type' => 'api_direct',
                'primary_sku' => 'MLBB-DIA-56',
                'player_id' => '123456789',
                'zone_id' => '1234',
                'player_name' => 'ProGamerKH',
                'amount_usd' => '0.99',
                'amount_khr' => 4000,
                'cost_usd' => '0.80',
                'profit_usd' => '0.19',
                'payment_method' => 'bakong',
                'supplier_ref' => null,
                'created_at' => '2025-01-01T12:00:00Z',
                'expires_at' => '2025-01-01T12:30:00Z',
                'paid_at' => '2025-01-01T12:40:00Z',
                'completed_at' => null,
                'updated_at' => '2025-01-01T12:00:00Z',
                'age_verified' => false,
                'fulfillment_method' => null,
                'fulfillment_supplier' => null,
                'fulfillment_ref' => null,
                'fulfillment_request_ref' => null,
                'gamepass_id' => null,
                'pin' => null,
                'fulfillment_attempts' => [],
                'transactions' => [
                    ['id' => $transaction->id, ...self::PAYMENT, 'created_at' => '2025-01-01T12:00:00Z'],
                ],
            ],
        ]);
    }

    public function test_it_reports_an_unknown_order(): void
    {
        $this->getJson('/api/admin/orders/999')
            ->assertStatus(404)
            ->assertExactJson(['error' => ['code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found']]);
    }
}
