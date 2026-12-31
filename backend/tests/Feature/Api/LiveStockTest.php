<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Enums\StockStatus;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Inventory\LiveStockService;
use App\Services\Orders\FulfillmentService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\TestCase;

class LiveStockTest extends TestCase
{
    use CreatesRobloxOrders, FakesLimblox, FakesTopix, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useLimblox();
        $this->topixPackage('robux_viaid:100', '0.83');
        Http::preventStrayRequests();
        $this->freezeSecond();
    }

    #[DataProvider('pools')]
    public function test_the_status_follows_the_saved_pool(int $quantity, StockStatus $saved, string $status): void
    {
        $this->pool(['quantity' => $quantity, 'stock_status' => $saved]);

        $instant = [
            'available_robux' => $quantity,
            'max_order_robux' => 5000,
            'status' => $status,
            'updated_at' => now()->toIso8601ZuluString(),
            'is_live' => true,
            'also_available' => [],
        ];
        $unknown = ['available_robux' => 0, 'max_order_robux' => null, 'status' => 'out_of_stock', 'updated_at' => null, 'is_live' => false];

        $this->getJson('/api/stock/roblox')->assertStatus(200)->assertExactJson([...$instant, 'routes' => [
            'instant_transfer' => $instant,
            'group_payout' => $unknown,
            'gamepass' => [...$unknown, 'available_robux' => null],
        ]]);
    }

    /**
     * Limblox does not say how many Robux it has for gamepasses, only the largest order.
     */
    public function test_every_route_has_a_stock_of_its_own(): void
    {
        $this->pool(['quantity' => 0, 'stock_status' => StockStatus::OutOfStock]);
        $this->pool(['quantity' => 122280, 'max_per_order' => 50000], 'group_payout');
        $this->pool(['quantity' => null, 'max_per_order' => 14206], 'gamepass');

        $stock = $this->getJson('/api/stock/roblox')->assertStatus(200);

        $stock->assertJsonPath('status', 'out_of_stock')->assertJsonPath('routes.instant_transfer.status', 'out_of_stock');
        $live = ['updated_at' => now()->toIso8601ZuluString(), 'is_live' => true];
        $this->assertSame(['available_robux' => 122280, 'max_order_robux' => 50000, 'status' => 'in_stock', ...$live], $stock->json('routes.group_payout'));
        $this->assertSame(['available_robux' => null, 'max_order_robux' => 14206, 'status' => 'in_stock', ...$live], $stock->json('routes.gamepass'));
        // Everybody can read this answer.
        $this->assertStringNotContainsStringIgnoringCase('limblox', $stock->getContent());
    }

    /**
     * @return array<string, array{int, StockStatus, string}>
     */
    public static function pools(): array
    {
        return [
            'in stock' => [5001, StockStatus::InStock, 'in_stock'],
            'low at the threshold' => [5000, StockStatus::LowStock, 'low_stock'],
            'empty' => [0, StockStatus::OutOfStock, 'out_of_stock'],
            'closed with Robux left' => [9000, StockStatus::OutOfStock, 'out_of_stock'],
        ];
    }

    public function test_without_a_check_the_number_is_not_live(): void
    {
        SupplierProduct::where('is_shared_pool', true)->delete();

        $this->getJson('/api/stock/roblox')->assertStatus(200)->assertJson([
            'available_robux' => 0,
            'max_order_robux' => null,
            'status' => 'out_of_stock',
            'updated_at' => null,
            'is_live' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $pool
     * @param  array<string, string>  $settings
     */
    #[DataProvider('notLive')]
    public function test_a_number_that_must_not_block_a_sale_is_not_live(array $pool, array $settings = [], int $age = 0): void
    {
        $this->pool([...$pool, 'observed_at' => now()->subMinutes($age)]);
        config($settings);

        $this->getJson('/api/stock/roblox')->assertStatus(200)->assertJsonPath('is_live', false);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1?: array<string, string>, 2?: int}>
     */
    public static function notLive(): array
    {
        return [
            'old' => [[], [], 6],
            'failed check' => [['stock_status' => StockStatus::ApiError]],
            'unknown' => [['stock_status' => StockStatus::Unknown]],
            'no quantity' => [['quantity' => null]],
            'Topix sends Robux' => [[], ['services.roblox.supplier_driver' => 'topix']],
            'Topix sends everything' => [[], ['services.roblox.supplier_driver' => '', 'services.supplier.driver' => 'topix']],
        ];
    }

    public function test_the_answer_is_cached_until_limblox_has_delivered(): void
    {
        Bus::fake();
        $this->pool(['quantity' => 9000]);
        $this->getJson('/api/stock/roblox')->assertJsonPath('available_robux', 9000);
        $this->pool(['quantity' => 8000]);
        $this->getJson('/api/stock/roblox')->assertJsonPath('available_robux', 9000);

        $this->deliver('limblox');

        $this->getJson('/api/stock/roblox')->assertJsonPath('available_robux', 8000);
    }

    public function test_a_delivery_by_topix_keeps_the_cache(): void
    {
        Bus::fake();
        $this->pool();
        $this->getJson('/api/stock/roblox')->assertStatus(200);

        $this->deliver('topix');

        $this->assertTrue(Cache::has(LiveStockService::CACHE_KEY));
    }

    public function test_a_cache_that_is_down_does_not_break_a_delivery(): void
    {
        Bus::fake();
        Exceptions::fake();
        Event::listen(ForgettingKey::class, function (ForgettingKey $event): void {
            if ($event->key === LiveStockService::CACHE_KEY) {
                throw new RuntimeException('Redis is down');
            }
        });

        $this->deliver('limblox');

        Exceptions::assertReported(RuntimeException::class);
    }

    private function deliver(string $supplier): void
    {
        $order = $this->createRobloxOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => $supplier,
            'fulfillment_ref' => self::LIMBLOX_ORDER_ID,
        ], 'robux_viaid:100');

        $this->assertTrue($this->app->make(FulfillmentService::class)->completeReported($order));
        $this->assertSame([OrderStatus::Completed, $supplier], [$order->fresh()->status, $order->fresh()->fulfillment_supplier]);
        $this->assertSame(1, $order->fulfillmentAttempts()->count());
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function pool(array $changes = [], string $route = 'instant_transfer'): void
    {
        SupplierProduct::updateOrCreate(
            ['supplier_id' => Supplier::where('code', 'limblox')->sole()->id, 'product_code' => $route],
            ['is_shared_pool' => true, 'quantity' => 9000, 'max_per_order' => 5000, 'stock_status' => StockStatus::InStock, 'observed_at' => now(), ...$changes],
        );
    }
}
