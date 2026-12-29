<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Services\Games\MlbbService;
use App\Services\Payment\BakongService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class CustomerOrderTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    private const string KEY = '0b7c2a54-6f0e-4a53-9d0c-2f1f6f3f9f10';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_an_order_belongs_to_the_customer_only_when_logged_in(): void
    {
        $customer = User::factory()->create();

        $this->order()->assertStatus(201);
        $this->actingAs($customer, 'web')->order(['user_id' => 999])->assertStatus(201);

        $this->assertSame([null, $customer->id], Order::orderBy('id')->pluck('user_id')->all());
    }

    public function test_the_same_key_gives_the_same_order_without_asking_anyone_again(): void
    {
        $first = $this->order(key: self::KEY)->assertStatus(201);
        $this->mock(MlbbService::class)->shouldNotReceive('lookupPlayer');
        $this->mock(BakongService::class)->shouldNotReceive('generateQr');

        $this->order(key: self::KEY)->assertStatus(200)->assertExactJson($first->json());

        $this->assertSame($first->json('public_token'), Order::sole()->public_token);
    }

    public function test_a_key_that_was_used_for_something_else_is_refused(): void
    {
        $this->order(key: self::KEY)->assertStatus(201);
        $otherPackage = Package::where('primary_sku', '!=', 'MLBB-DIA-56')->whereRelation('game', 'slug', 'mlbb')->firstOrFail();

        $refused = [
            $this->order(['player_id' => '987654321'], self::KEY),
            $this->order(['zone_id' => '4321'], self::KEY),
            $this->order(['package_id' => $otherPackage->id], self::KEY),
            $this->order(['payment_method' => 'aba_khqr'], self::KEY),
            $this->actingAs(User::factory()->create(), 'web')->order(key: self::KEY),
        ];

        foreach ($refused as $response) {
            $response->assertStatus(409)->assertExactJson(['error' => [
                'code' => 'IDEMPOTENCY_KEY_REUSED',
                'message' => 'This Idempotency-Key was already used for another order.',
            ]]);
        }
        $this->assertSame(1, Order::count());
    }

    /**
     * @param  array<string, string>  $choice
     */
    #[DataProvider('repeatedChoices')]
    public function test_a_key_belongs_to_the_payment_method_and_not_to_the_gateway(string $stored, string $driver, array $choice, int $status): void
    {
        Http::fake();
        config(['services.bakong.driver' => $driver]);
        $this->createOrder(['payment_method' => $stored, 'idempotency_key' => self::KEY]);

        $this->order($choice, self::KEY)->assertStatus($status);

        $this->assertSame(1, Order::count());
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string, string, array<string, string>, int}>
     */
    public static function repeatedChoices(): array
    {
        return [
            'Bakong KHQR, now with AnajakPay' => ['bakong', 'anajakpay', [], 200],
            'Bakong KHQR, now with Bakong' => ['anajakpay', 'real', ['payment_method' => 'bakong_khqr'], 200],
            'ABA Pay' => ['aba_khqr', 'real', ['payment_method' => 'aba_khqr'], 200],
            'ABA Pay, now a Bakong KHQR' => ['aba_khqr', 'anajakpay', [], 409],
        ];
    }

    public function test_a_guest_cannot_repeat_the_order_of_a_customer(): void
    {
        $this->createOrder(['user_id' => User::factory()->create()->id, 'idempotency_key' => self::KEY]);

        $this->order(key: self::KEY)->assertStatus(409)->assertJsonMissingPath('public_token');
    }

    public function test_the_slower_of_two_parallel_requests_gets_the_order_of_the_faster_one(): void
    {
        // The faster request saves its order after the slower one has looked for the key.
        $winner = null;
        DB::listen(function (QueryExecuted $query) use (&$winner): void {
            if ($winner === null && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'idempotency_key')) {
                $winner = false;
                $winner = $this->createOrder(['idempotency_key' => self::KEY, 'order_number' => 'TKH-20250101-9999']);
            }
        });

        $this->order(key: self::KEY)
            ->assertStatus(200)
            ->assertJsonPath('order_number', 'TKH-20250101-9999')
            ->assertJsonPath('public_token', $winner->public_token);
        $this->assertSame(1, Order::count());
    }

    public function test_only_the_header_counts_and_it_must_be_a_long_key(): void
    {
        foreach (['', 'short', str_repeat('a', 65), 'has spaces in the key'] as $key) {
            $this->order(key: $key)
                ->assertStatus(400)
                ->assertJsonPath('error.code', 'VALIDATION_FAILED')
                ->assertJsonStructure(['error' => ['details' => ['idempotency_key']]]);
        }

        $this->order(['idempotency_key' => self::KEY])->assertStatus(201);
        $this->assertNull(Order::sole()->idempotency_key);
    }

    public function test_a_customer_sees_only_own_orders_without_secrets(): void
    {
        $customer = User::factory()->create();
        $own = ['user_id' => $customer->id, 'delivered_pin' => 'SECRET-PIN', 'failure_reason' => 'supplier_failed'];
        $old = $this->createOrder([...$own, 'created_at' => '2025-01-01 05:00:00']);
        $new = $this->createOrder([
            ...$own,
            'created_at' => '2025-01-02 05:00:00',
            'completed_at' => '2025-01-02 05:01:00',
            'status' => OrderStatus::Completed,
        ]);
        $this->createOrder();
        $this->createOrder(['user_id' => User::factory()->create()->id]);

        $response = $this->actingAs($customer, 'web')->getJson('/api/my/orders?user_id=999&page=1')
            ->assertStatus(200)
            ->assertJsonPath('data.*.order_number', [$new->order_number, $old->order_number])
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 20, 'total' => 2, 'last_page' => 1])
            ->assertJsonPath('data.0', [
                'order_number' => $new->order_number,
                'status' => 'completed',
                'game' => 'mlbb',
                'package_name' => '56 Diamonds',
                'player_id' => '123456789',
                'zone_id' => '1234',
                'player_name' => 'ProGamerKH',
                'amount_usd' => '0.99',
                'amount_khr' => 4000,
                'created_at' => '2025-01-02T05:00:00Z',
                'completed_at' => '2025-01-02T05:01:00Z',
            ]);

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse(Str::contains($response->content(), [$new->public_token, 'public_token', 'SECRET-PIN', 'supplier']));
        $this->getJson('/api/my/orders?page=0')->assertStatus(400);
    }

    public function test_a_guest_has_no_order_list(): void
    {
        $this->getJson('/api/my/orders')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = [], ?string $key = null): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail()->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            ...$overrides,
        ], $key === null ? [] : ['Idempotency-Key' => $key]);
    }
}
