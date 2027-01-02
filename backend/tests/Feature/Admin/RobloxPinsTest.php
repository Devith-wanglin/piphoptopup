<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Enums\PinCodeStatus;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\PinCode;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PinCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class RobloxPinsTest extends TestCase
{
    use CreatesRobloxOrders, RefreshDatabase, RunsLiveCode;

    private const string URL = '/api/admin/roblox/pins';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.roblox.pin_driver' => 'stock']);
        Queue::fake([NotifyAdminJob::class]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_it_lists_masked_codes_and_the_stock(): void
    {
        $order = $this->createRobloxOrder();
        PinCode::factory()->count(5)->create(['value_usd' => 5]);
        $used = PinCode::factory()->create([
            'code' => 'ABCD-1234-5678',
            'status' => PinCodeStatus::Used,
            'order_id' => $order->id,
            'used_at' => now(),
        ]);

        $response = $this->getJson(self::URL)
            ->assertStatus(200)
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('data.0', [
                'id' => $used->id,
                'masked_code' => '****5678',
                'value_usd' => '10.00',
                'status' => 'used',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'used_at' => '2025-01-01T12:00:00Z',
                'created_at' => '2025-01-01T12:00:00Z',
            ])
            ->assertJsonPath('stock', [
                ['value_usd' => 5, 'available' => 5, 'is_low' => false],
                ['value_usd' => 10, 'available' => 0, 'is_low' => true],
                ['value_usd' => 25, 'available' => 0, 'is_low' => true],
            ])
            ->assertJsonPath('meta.total', 6);

        $this->assertStringNotContainsString('1234', $response->getContent());
    }

    public function test_it_filters_the_list(): void
    {
        PinCode::factory()->create(['value_usd' => 5]);
        PinCode::factory()->create(['status' => PinCodeStatus::Void]);
        PinCode::factory()->create();

        $this->getJson(self::URL.'?status=available&value_usd=10')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'?status=sold')->assertStatus(400);
    }

    public function test_it_adds_codes_and_skips_the_ones_it_knows(): void
    {
        PinCode::factory()->create(['code' => 'ABCD-1234-5678', 'value_usd' => 25, 'status' => PinCodeStatus::Used]);

        $this->postJson(self::URL, [
            'value_usd' => 10,
            'codes' => ['AAAA-1111-2222', 'abcd12345678', 'BBBB-1111-2222', 'AAAA-1111-2222'],
        ])
            ->assertStatus(201)
            ->assertExactJson(['data' => ['added' => 2, 'skipped' => 2]]);

        $added = PinCode::where('status', PinCodeStatus::Available)->orderBy('id')->get();
        $this->assertSame(['AAAA-1111-2222', 'BBBB-1111-2222'], $added->pluck('code')->all());
        $this->assertSame(['10.00', '10.00'], $added->pluck('value_usd')->all());
        $this->assertStringNotContainsString('AAAA', DB::table('pin_codes')->get()->toJson());
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('invalidBodies')]
    public function test_it_adds_nothing_when_something_is_wrong(array $body, string $field): void
    {
        $response = $this->postJson(self::URL, ['value_usd' => 10, 'codes' => ['AAAA-1111-2222'], ...$body])->assertStatus(400);

        $this->assertArrayHasKey($field, $response->json('error.details'));
        $this->assertDatabaseCount('pin_codes', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidBodies(): array
    {
        return [
            'value without a package' => [['value_usd' => 7], 'value_usd'],
            'no codes' => [['codes' => []], 'codes'],
            'text instead of a list' => [['codes' => 'AAAA-1111-2222'], 'codes'],
            'one wrong code' => [['codes' => ['AAAA-1111-2222', 'short']], 'codes.1'],
            'code with a space' => [['codes' => ['AAAA 1111 2222']], 'codes.0'],
            'too many codes' => [['codes' => array_fill(0, 501, 'AAAA-1111-2222')], 'codes'],
        ];
    }

    public function test_the_message_names_the_line_and_not_the_code(): void
    {
        $this->postJson(self::URL, ['value_usd' => 10, 'codes' => ['AAAA-1111-2222', 'my secret']])
            ->assertStatus(400)
            ->assertJsonFragment(['codes.1' => ['Code 2 is not valid. A code has 8 to 40 letters, digits or dashes.']]);
    }

    public function test_the_order_page_shows_the_delivery(): void
    {
        $order = $this->createRobloxOrder(['status' => OrderStatus::ManualReview]);
        $pin = PinCode::factory()->create(['code' => 'ABCD-1234-5678']);

        $this->settle($order, 'completed')->assertStatus(200);

        $response = $this->getJson("/api/admin/orders/{$order->id}")
            ->assertStatus(200)
            ->assertJson(['data' => [
                'age_verified' => true,
                'fulfillment_method' => 'pin_stock',
                'fulfillment_supplier' => 'stock',
                'fulfillment_ref' => "PIN-{$pin->id}",
                'pin' => ['id' => $pin->id, 'masked_code' => '****5678', 'status' => 'used'],
                'fulfillment_attempts' => [[
                    'method' => 'pin_stock',
                    'status' => 'success',
                    'error_message' => null,
                    'cost_usd' => '10.00',
                    'supplier_ref' => "PIN-{$pin->id}",
                    'created_at' => '2025-01-01T12:00:00Z',
                ]],
            ]]);
        $this->assertStringNotContainsString('1234', $response->getContent());
    }

    public function test_an_order_cannot_be_completed_by_hand_without_a_pin(): void
    {
        $order = $this->createRobloxOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'out_of_stock']);

        $this->settle($order, 'completed')->assertStatus(422)->assertJsonPath('error.code', 'PIN_OUT_OF_STOCK');

        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
    }

    public function test_a_failed_order_gives_its_reserved_pin_back(): void
    {
        $order = $this->createRobloxOrder(['status' => OrderStatus::ManualReview]);
        $pin = PinCode::factory()->reservedFor($order)->create();

        $this->settle($order, 'failed')->assertStatus(200);

        $this->assertSame(PinCodeStatus::Available, $pin->fresh()->status);
        $this->assertNull($pin->fresh()->order_id);
    }

    public function test_a_new_roblox_package_is_delivered_from_the_stock(): void
    {
        $this->postJson('/api/admin/packages', [
            'game_id' => $this->createRobloxOrder()->game_id,
            'name' => '$50 Gift Card',
            'primary_sku' => 'RBX-PIN-50',
            'cost_price' => '50',
            'sell_price_usd' => '52.99',
        ])->assertStatus(201)->assertJsonPath('data.delivery_type', 'pin_stock');

        $this->postJson(self::URL, ['value_usd' => 50, 'codes' => ['AAAA-1111-2222']])->assertStatus(201);
    }

    public function test_the_sku_decides_whether_a_roblox_package_is_a_gift_card(): void
    {
        $id = $this->postJson('/api/admin/packages', [
            'game_id' => $this->createRobloxOrder()->game_id,
            'name' => '100 Robux',
            'primary_sku' => 'robux_viaid:100',
            'cost_price' => '1.00',
            'sell_price_usd' => '1.20',
        ])->assertStatus(201)->assertJsonPath('data.delivery_type', 'api_direct')->json('data.id');

        $this->patchJson("/api/admin/packages/{$id}", ['primary_sku' => 'RBX-PIN-50'])->assertJsonPath('data.delivery_type', 'pin_stock');
        $this->patchJson("/api/admin/packages/{$id}", ['primary_sku' => 'robux_viaid:200'])->assertJsonPath('data.delivery_type', 'api_direct');
        $this->patchJson("/api/admin/packages/{$id}", ['name' => '200 Robux'])->assertJsonPath('data.delivery_type', 'api_direct');
    }

    public function test_robux_that_were_sent_by_hand_take_no_pin_from_the_stock(): void
    {
        $order = $this->createRobloxOrder(['status' => OrderStatus::ManualReview]);
        $order->package->update(['primary_sku' => 'robux_viaid:100', 'delivery_type' => 'api_direct']);
        $pin = PinCode::factory()->create();

        $this->settle($order, 'completed')->assertStatus(200);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame(PinCodeStatus::Available, $pin->fresh()->status);
    }

    public function test_the_test_codes_only_exist_in_local_development(): void
    {
        foreach (['production', 'staging', 'testing'] as $environment) {
            $this->app->detectEnvironment(fn (): string => $environment);
            $this->app->make(PinCodeSeeder::class)->run();
        }
        $this->assertDatabaseCount('pin_codes', 0);

        $this->app->detectEnvironment(fn (): string => 'local');
        $this->app->make(PinCodeSeeder::class)->run();
        $this->app->make(PinCodeSeeder::class)->run();
        $this->assertDatabaseCount('pin_codes', 60);
        $this->assertSame(20, PinCode::where('value_usd', 25)->count());
    }

    private function settle(Order $order, string $status): TestResponse
    {
        return $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => $status]);
    }
}
