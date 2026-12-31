<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\MappingState;
use App\Enums\StockStatus;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Models\PinCode;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Inventory\StockSyncService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesAnajakPay;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesRoblox;
use Tests\Support\FakesTopix;
use Tests\Support\GuardsStock;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * What customers can pay for: the inventory guard before the QR is created. INVENTORY_GUARD=off does nothing.
 */
class SellabilityGuardTest extends TestCase
{
    use FakesAnajakPay, FakesLimblox, FakesRoblox, FakesTopix, GuardsStock, RefreshDatabase, RunsDeliveries;

    private const string OUT_OF_STOCK = '{"error":{"code":"OUT_OF_STOCK","message":"This package is currently out of stock. Please choose another package."}}';

    private const string CHECK_UNAVAILABLE = '{"error":{"code":"SUPPLIER_CHECK_UNAVAILABLE","message":"We cannot verify availability right now. Please try again shortly."}}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        config(['inventory.guard' => 'enforce']);
    }

    public function test_the_guard_is_off_by_default(): void
    {
        config(['inventory.guard' => 'enforce!']);
        $this->useTopix();
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::OutOfStock, 'not_listed');

        $this->order($package)->assertStatus(201);
    }

    public function test_a_listed_product_of_topix_can_be_bought_from_a_fresh_price_list(): void
    {
        $this->useTopix();
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::Unknown, 'listed', ['cost_usd' => '0.8000']);

        $this->order($package)->assertStatus(201);

        $this->assertSame(1, Order::count());
    }

    public function test_a_topix_product_missing_from_the_price_list_is_out_of_stock_and_no_qr_is_created(): void
    {
        $this->useTopix();
        $this->fakeTopix();
        $this->useAnajakPay();
        $this->fakeAnajakPay();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::OutOfStock, 'not_listed');

        $response = $this->order($package)->assertStatus(409)->assertExactJson(json_decode(self::OUT_OF_STOCK, true));

        $this->assertDatabaseCount('orders', 0);
        $this->assertTrue(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/qr-api'))->isEmpty());
        // The customer never learns who the supplier is.
        $this->assertStringNotContainsStringIgnoringCase('topix', $response->getContent());
        $this->assertStringNotContainsStringIgnoringCase('limblox', $response->getContent());
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('unverifiableTopix')]
    public function test_topix_that_cannot_be_verified_is_not_sold(array $changes, string $reason): void
    {
        $this->useTopix();
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        if (array_key_exists('observed_minutes_ago', $changes)) {
            $changes['observed_at'] = $changes['observed_minutes_ago'] === null ? null : now()->subMinutes($changes['observed_minutes_ago']);
            unset($changes['observed_minutes_ago']);
        }
        $this->setStock('mlbb:55', StockStatus::Unknown, 'listed', $changes);
        $guards = new \ArrayObject;
        $this->listenToGuard($guards);

        $response = $this->order($package)->assertStatus(503)->assertExactJson(json_decode(self::CHECK_UNAVAILABLE, true));

        $this->assertDatabaseCount('orders', 0);
        $this->assertStringNotContainsStringIgnoringCase('topix', $response->getContent());
        $this->assertStringNotContainsStringIgnoringCase('limblox', $response->getContent());
        $this->assertSame([[
            'stage' => 'checkout', 'action' => 'blocked', 'code' => 'SUPPLIER_CHECK_UNAVAILABLE', 'reason' => $reason, 'supplier' => 'topix',
            'package_id' => $package->id, 'game' => 'mlbb', 'sku' => 'mlbb:55',
        ]], $guards->getArrayCopy());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function unverifiableTopix(): array
    {
        return [
            'a list older than 90 minutes' => [['observed_minutes_ago' => 91], 'stale'],
            'a failed check' => [['stock_status' => StockStatus::ApiError, 'stock_reason' => 'timeout'], 'api_error'],
            'a failed check that is old too' => [['stock_status' => StockStatus::ApiError, 'stock_reason' => 'timeout', 'observed_minutes_ago' => 1440], 'api_error'],
            'never checked' => [['observed_at' => null], 'stale'],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string}>
     */
    #[DataProvider('unverifiedMappings')]
    public function test_a_mapping_that_is_not_verified_blocks_but_is_never_out_of_stock(array $changes, int $status, string $code): void
    {
        $this->useTopix();
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::Unknown, 'listed');
        if (($changes['supplier'] ?? 'topix') === 'none') {
            PackageSupplierMapping::query()->delete();
        } else {
            PackageSupplierMapping::query()->update($changes);
        }
        $guards = new \ArrayObject;
        $this->listenToGuard($guards);

        $this->order($package)
            ->assertStatus($status)
            ->assertExactJson(json_decode($code === 'OUT_OF_STOCK' ? self::OUT_OF_STOCK : self::CHECK_UNAVAILABLE, true));

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame('checkout', $guards[0]['stage']);
        $this->assertSame('blocked', $guards[0]['action']);
        $this->assertContains($guards[0]['reason'], ['mapping_unverified', 'mapping_disabled', 'mapping_missing']);
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string}>
     */
    public static function unverifiedMappings(): array
    {
        return [
            'unverified' => [['state' => MappingState::Unverified], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'disabled' => [['state' => MappingState::Disabled], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'missing' => [['supplier' => 'none'], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
        ];
    }

    public function test_log_only_mode_writes_what_it_would_block_and_still_sells(): void
    {
        $this->useTopix();
        $this->fakeTopix();
        config(['inventory.guard' => 'log']);
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::OutOfStock, 'not_listed');
        $guards = new \ArrayObject;
        $this->listenToGuard($guards);

        $this->order($package)->assertStatus(201);

        $this->assertSame(1, Order::count());
        $this->assertSame([[
            'stage' => 'checkout', 'action' => 'would_block', 'code' => 'OUT_OF_STOCK', 'reason' => 'not_listed', 'supplier' => 'topix',
            'package_id' => $package->id, 'game' => 'mlbb', 'sku' => 'mlbb:55',
        ]], $guards->getArrayCopy());
    }

    /**
     * @param  array<string, mixed>  $stock
     */
    #[DataProvider('limbloxPools')]
    public function test_a_fresh_pool_of_limblox_allows_or_blocks_by_its_own_numbers(array $stock, int $status, ?string $code): void
    {
        $this->useTopix();
        $this->useLimblox(['api_key' => self::LIMBLOX_SANDBOX_KEY]);
        $this->fakeRoblox();
        $this->fakeLimblox();
        $package = $this->topixPackage('robux_viaid:100', '0.83');
        $this->verifyMapping($package, 'limblox');
        $this->setStock('instant_transfer', ...$stock);

        $response = $this->order($package, 'roblox');

        $response->assertStatus($status);
        if ($code === 'OUT_OF_STOCK') {
            $response->assertExactJson(json_decode(self::OUT_OF_STOCK, true));
            $this->assertStringNotContainsStringIgnoringCase('limblox', $response->getContent());
        }
        $this->assertSame($status === 201 ? 1 : 0, Order::count());
        $this->assertSame($status === 201 ? 1 : 0, count($this->requestsTo('/instant/quote')));
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string|null}>
     */
    public static function limbloxPools(): array
    {
        $enough = ['quantity' => 14500, 'max_per_order' => 5000];

        return [
            'in stock' => [[StockStatus::InStock, 'shared_pool', $enough], 201, null],
            'low stock but enough for this package' => [[StockStatus::LowStock, 'shared_pool', ['quantity' => 5000, 'max_per_order' => 5000]], 201, null],
            'low stock below this package' => [[StockStatus::LowStock, 'shared_pool', ['quantity' => 99, 'max_per_order' => 5000]], 409, 'OUT_OF_STOCK'],
            'the largest order is smaller than this package' => [[StockStatus::InStock, 'shared_pool', ['quantity' => 14500, 'max_per_order' => 50]], 409, 'OUT_OF_STOCK'],
            'empty pool' => [[StockStatus::OutOfStock, 'shared_pool', ['quantity' => 0, 'max_per_order' => 0]], 409, 'OUT_OF_STOCK'],
            'no quantity known, which is no evidence of stock' => [[StockStatus::InStock, 'shared_pool', ['quantity' => null, 'max_per_order' => 5000]], 409, 'OUT_OF_STOCK'],
        ];
    }

    /**
     * On 30 December 2026, limblox.com/live showed 146,938 Robux, but none for Instant Transfer. Roblox does not pay the others
     * to a new customer, so they must never open the sale.
     */
    public function test_robux_are_sold_from_the_instant_pool_only_and_again_as_soon_as_it_is_filled(): void
    {
        $this->useTopix();
        $this->useLimblox(['api_key' => self::LIMBLOX_SANDBOX_KEY]);
        $this->fakeRoblox();
        $this->fakeLimblox([
            '/instant/stock' => Http::sequence([
                Factory::response($this->limbloxStock(['asOf' => now()->toIso8601ZuluString(), 'totalAvailableRobux' => 0, 'maxSingleOrderRobux' => 0, 'lowestRateUsdPer1k' => null, 'levels' => []])),
                Factory::response($this->limbloxStock(['asOf' => now()->addMinute()->toIso8601ZuluString()])),
            ]),
            '/instant/quote' => Factory::response($this->limbloxQuote('buyable', ['robux' => 10, 'priceUsd' => '0.06'])),
        ]);
        $package = $this->topixPackage('robux_viaid:10', '0.09');
        $this->verifyMapping($package, 'limblox');
        $check = fn (): array => $this->app->make(StockSyncService::class)->refresh('limblox', User::where('role', 'admin')->value('id'));

        $check();
        $this->assertSame(122426, SupplierProduct::where('product_code', 'group_payout')->sole()->quantity);
        $this->order($package, 'roblox')->assertStatus(409)->assertExactJson(json_decode(self::OUT_OF_STOCK, true));
        $this->assertSame(0, Order::count());

        $this->travel(1)->minutes();
        $check();
        $this->assertNotEmpty($this->order($package, 'roblox')->assertStatus(201)->json('payment.qr_string'));
        $this->assertSame('0.09', Order::sole()->amount_usd);
    }

    /**
     * Decision D2: a stale or failed pool is decided by the live quote, as before.
     *
     * @param  array<string, mixed>  $stockChanges
     */
    #[DataProvider('limbloxLiveQuotes')]
    public function test_a_stale_or_failed_pool_leaves_the_decision_to_the_live_quote(array $stockChanges, ?array $quoteChanges, int $status, string $code): void
    {
        $this->useTopix();
        $this->useLimblox(['api_key' => self::LIMBLOX_SANDBOX_KEY]);
        $this->fakeRoblox();
        $this->fakeLimblox($quoteChanges === null ? [] : ['/instant/quote' => $quoteChanges['answer']]);
        $package = $this->topixPackage('robux_viaid:100', '0.83');
        $this->verifyMapping($package, 'limblox');
        if (array_key_exists('observed_minutes_ago', $stockChanges[2])) {
            $stockChanges[2]['observed_at'] = now()->subMinutes($stockChanges[2]['observed_minutes_ago']);
            unset($stockChanges[2]['observed_minutes_ago']);
        }
        $this->setStock('instant_transfer', $stockChanges[0], $stockChanges[1], $stockChanges[2]);

        $response = $this->order($package, 'roblox')->assertStatus($status);
        if ($status !== 201) {
            $response->assertJsonPath('error.code', $code);
        }

        $this->assertCount(1, $this->requestsTo('/instant/quote'));
        $this->assertSame($status === 201 ? 1 : 0, Order::count());
    }

    /**
     * @return array<string, array{array{0: StockStatus, 1: string|null, 2: array<string, mixed>}, array{answer: mixed}|null, int, string}>
     */
    public static function limbloxLiveQuotes(): array
    {
        $stale = [StockStatus::InStock, 'shared_pool', ['quantity' => 14500, 'max_per_order' => 5000, 'observed_minutes_ago' => 6]];
        $failed = [StockStatus::ApiError, 'timeout', ['quantity' => 14500, 'max_per_order' => 5000]];
        $noStock = ['answer' => Factory::response(['kind' => 'unavailable', 'reason' => 'no_stock'])];

        return [
            'stale data, quote says buyable' => [$stale, null, 201, ''],
            'failed check, quote says buyable' => [$failed, null, 201, ''],
            'stale data, quote has no stock' => [$stale, $noStock, 409, 'OUT_OF_STOCK'],
            'failed check, quote has no stock' => [$failed, $noStock, 409, 'OUT_OF_STOCK'],
            'stale data, quote fails' => [$stale, ['answer' => Factory::failedConnection()], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'stale data, quote says amount above maximum' => [
                $stale, ['answer' => Factory::response(['kind' => 'unavailable', 'reason' => 'above_maximum'])], 503, 'SUPPLIER_CHECK_UNAVAILABLE',
            ],
        ];
    }

    public function test_a_supplier_that_has_no_stock_tracking_is_left_alone(): void
    {
        // The mock supplier delivers the seeded package. The local environment of the tests runs with it.
        $this->travelTo('2026-12-28 12:00:00');

        $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', 'MLBB-DIA-56')->sole()->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
        ])->assertStatus(201);
    }

    public function test_a_gift_card_from_our_own_stock_is_checked_by_the_pin_stock_and_not_by_a_mapping(): void
    {
        $this->useTopix();
        $this->fakeTopix();
        config(['services.roblox.pin_driver' => 'stock']);
        $package = Package::where('primary_sku', 'RBX-PIN-10')->sole();
        PinCode::factory()->create(['value_usd' => 10]);

        $this->order($package, 'roblox')->assertStatus(201);
    }

    private function order(Package $package, string $kind = 'mlbb')
    {
        $payload = $kind === 'roblox'
            ? ['game' => 'roblox', 'package_id' => $package->id, 'player_id' => 'Builder_KH', 'age_verified' => true]
            : ['game' => 'mlbb', 'package_id' => $package->id, 'player_id' => '123456789', 'zone_id' => '1234'];

        return $this->postJson('/api/orders', $payload);
    }

    /**
     * @param  \ArrayObject<int, array<string, mixed>>  $guards
     */
    private function listenToGuard(\ArrayObject $guards): void
    {
        Event::listen(MessageLogged::class, function (MessageLogged $log) use ($guards): void {
            if ($log->message === 'inventory.guard') {
                $guards[] = $log->context;
            }
        });
    }
}
