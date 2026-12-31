<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\MappingState;
use App\Enums\StockStatus;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Inventory\StockSyncService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * The owner starts and stops each route of Robux, and sets the prices of all of its packages at once.
 */
class RobuxRoutesTest extends TestCase
{
    use FakesLimblox, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string URL = '/api/admin/roblox/routes';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        Sanctum::actingAs($this->admin = User::where('role', 'admin')->firstOrFail());
    }

    public function test_it_lists_every_route_with_its_stock_and_its_packages(): void
    {
        $this->freezeSecond();
        $this->fakeLimblox();
        $this->topixPackage('robux_viaid:100');
        $this->topixPackage('robux_viaid:500')->update(['is_active' => false]);
        $this->app->make(StockSyncService::class)->refresh('limblox', $this->admin->id);

        $routes = $this->getJson(self::URL)->assertStatus(200)->json('data');

        $this->assertSame([
            ['instant_transfer', 'Instant Transfer', false, 10, ['total' => 2, 'active' => 1], 14500, 5000, '5.8000'],
            // The owner starts the new routes after the prices are set.
            ['group_payout', 'Group Payout', true, 100, ['total' => 0, 'active' => 0], 122426, 50000, '8.0000'],
            ['gamepass', 'Gamepass', true, 25, ['total' => 0, 'active' => 0], null, 14206, '8.5700'],
        ], array_map(fn (array $route): array => [
            $route['route'], $route['name'], $route['is_paused'], $route['min_robux'], $route['packages'],
            $route['quantity'], $route['max_per_order'], $route['cost_usd'],
        ], $routes));
    }

    #[TestWith(['group_payout'])]
    #[TestWith(['gamepass'])]
    public function test_a_route_is_started_and_stopped_alone(string $route): void
    {
        $this->topixPackage($route === 'gamepass' ? 'robux_gamepass:100' : 'robux_group:100');
        $onSale = fn (): array => $this->getJson('/api/games')->json('games.2.robux_send.routes');
        $this->assertSame([], $onSale());

        $changed = $this->patchJson(self::URL."/{$route}", ['is_paused' => false])->assertStatus(200)->json('data');
        $this->assertSame([$route], array_column(array_filter($changed, fn (array $pool): bool => ! $pool['is_paused'] && $pool['route'] !== 'instant_transfer'), 'route'));
        $this->assertSame([$route], $onSale());

        $this->patchJson(self::URL."/{$route}", ['is_paused' => true])->assertStatus(200);
        $this->assertSame([], $onSale());
        $this->assertSame(
            [[['is_paused' => true], ['is_paused' => false]], [['is_paused' => false], ['is_paused' => true]]],
            AdminAuditLog::where('action', 'robux_route.paused')->orderBy('id')->get()->map(fn (AdminAuditLog $log): array => array_values($log->changes))->all(),
        );
    }

    public function test_instant_transfer_keeps_its_old_switch(): void
    {
        $roblox = $this->topixPackage('robux_viaid:100')->game;

        $this->patchJson(self::URL.'/instant_transfer', ['is_paused' => true])->assertStatus(200)->assertJsonPath('data.0.is_paused', true);
        $this->assertTrue($roblox->fresh()->robux_paused);
        $this->patchJson(self::URL.'/instant_transfer', ['is_paused' => false])->assertStatus(200)->assertJsonPath('data.0.is_paused', false);
        $this->assertFalse($roblox->fresh()->robux_paused);
    }

    public function test_a_start_switches_the_packages_on_only_when_all_of_them_are_off(): void
    {
        [$small, $large] = [$this->topixPackage('robux_gamepass:100'), $this->topixPackage('robux_gamepass:500')];
        $other = $this->topixPackage('robux_group:100');
        Package::query()->update(['is_active' => false]);

        $this->patchJson(self::URL.'/gamepass', ['is_paused' => false])->assertStatus(200);
        $this->assertSame([true, true, false], [$small->fresh()->is_active, $large->fresh()->is_active, $other->fresh()->is_active]);

        $large->update(['is_active' => false]);
        $this->patchJson(self::URL.'/gamepass', ['is_paused' => false])->assertStatus(200);
        $this->assertFalse($large->fresh()->is_active);
    }

    /**
     * A new route gets the amounts that customers already know, as far as the route allows them.
     */
    public function test_the_first_prices_create_the_packages_of_a_route(): void
    {
        $this->fakeLimblox();
        array_map($this->topixPackage(...), ['robux_viaid:10', 'robux_viaid:50', 'robux_viaid:100', 'robux_viaid:1000']);

        $this->postJson(self::URL.'/gamepass/prices', ['markup_percent' => '10'])->assertStatus(200)
            ->assertJsonPath('data.created', 3)
            ->assertJsonPath('data.updated', 0)
            ->assertJsonPath('data.without_price', [])
            ->assertJsonPath('data.routes.2.packages', ['total' => 3, 'active' => 3]);

        // 10 is less than a gamepass can send. The price is rounded up to cents.
        $this->assertSame([
            ['50 Robux (Gamepass)', '0.43', '0.48', 'api_direct'],
            ['100 Robux (Gamepass)', '0.86', '0.95', 'api_direct'],
            ['1000 Robux (Gamepass)', '8.57', '9.43', 'api_direct'],
        ], $this->prices('robux_gamepass:'));
        // The guard sells only a verified mapping.
        $mappings = PackageSupplierMapping::whereRelation('product', 'product_code', 'gamepass')->orderBy('pool_units')->get();
        $this->assertSame([50, 100, 1000], $mappings->pluck('pool_units')->all());
        $this->assertSame([MappingState::Verified], $mappings->pluck('state')->unique()->all());
        $this->assertSame([$this->admin->id], $mappings->pluck('verified_by')->unique()->all());
        // Nothing is on sale yet.
        $this->assertTrue(SupplierProduct::where('product_code', 'gamepass')->sole()->is_paused);
        $this->assertSame('10', AdminAuditLog::where('action', 'robux_route.prices_set')->sole()->changes['after']['markup_percent']);
    }

    public function test_new_prices_change_only_the_packages_of_this_route(): void
    {
        $this->fakeLimblox();
        $instant = $this->topixPackage('robux_viaid:100', '0.99');
        $off = $this->topixPackage('robux_group:100', '0.10');
        $off->update(['is_active' => false]);
        $tooLarge = $this->topixPackage('robux_group:60000', '700.00');

        $this->postJson(self::URL.'/group_payout/prices', ['markup_percent' => '12.5'])->assertStatus(200)
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.updated', 1)
            // Nobody can send so many now, so the old price stays.
            ->assertJsonPath('data.without_price', [60000]);

        $this->assertSame(['0.80', '0.90', false], [$off->fresh()->cost_price, $off->fresh()->sell_price, $off->fresh()->is_active]);
        $this->assertSame(['700.00', '0.99'], [$tooLarge->fresh()->sell_price, $instant->fresh()->sell_price]);
    }

    public function test_nothing_changes_while_limblox_has_no_stock_or_no_answer(): void
    {
        Exceptions::fake();
        $package = $this->topixPackage('robux_viaid:100', '0.99');
        $this->fakeLimblox(['/instant/stock' => Http::sequence([
            Factory::response($this->limbloxStock(['totalAvailableRobux' => 0, 'maxSingleOrderRobux' => 0, 'lowestRateUsdPer1k' => null, 'levels' => []])),
            Factory::response('', 500),
        ])]);

        $this->postJson(self::URL.'/instant_transfer/prices', ['markup_percent' => '10'])->assertStatus(200)
            ->assertJsonPath('data.updated', 0)->assertJsonPath('data.without_price', [100]);
        $this->postJson(self::URL.'/instant_transfer/prices', ['markup_percent' => '10'])->assertStatus(503)
            ->assertJsonPath('error.code', 'SUPPLIER_CHECK_UNAVAILABLE');

        $this->assertSame('0.99', $package->fresh()->sell_price);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[TestWith([[]])]
    #[TestWith([['markup_percent' => '-1']])]
    #[TestWith([['markup_percent' => '200.01']])]
    #[TestWith([['markup_percent' => '1.234']])]
    #[TestWith([['markup_percent' => 'ten']])]
    public function test_the_markup_must_be_a_percentage(array $body): void
    {
        $this->fakeLimblox();

        $this->postJson(self::URL.'/gamepass/prices', $body)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $this->assertSame([], $this->requestsTo('/gamepass/quote'));
    }

    public function test_it_rejects_an_unknown_route_and_an_unclear_switch(): void
    {
        $this->patchJson(self::URL.'/free', ['is_paused' => false])->assertStatus(404);
        $this->patchJson(self::URL.'/gamepass', ['is_paused' => 'maybe'])->assertStatus(400);
        $this->assertTrue(SupplierProduct::where('product_code', 'gamepass')->sole()->is_paused);
    }

    /**
     * Otherwise the owner would get a message about a stock that nobody buys from.
     */
    public function test_a_stopped_route_sends_no_stock_alert(): void
    {
        config(['services.topix.api_key' => null]);
        $this->fakeLimblox(['/gamepass/quote' => Factory::response(['kind' => 'unavailable', 'reason' => 'no_stock', 'maxRobux' => null])]);
        $pool = SupplierProduct::where('product_code', 'gamepass')->sole();
        $sync = fn () => $this->app->make(StockSyncService::class)->dispatchDue();

        $sync();
        $this->assertSame(StockStatus::OutOfStock, $pool->fresh()->stock_status);
        $this->assertSame(0, InventoryAlert::where('supplier_product_id', $pool->id)->count());

        $pool->update(['is_paused' => false, 'stock_status' => StockStatus::InStock]);
        $this->travel(1)->minutes();
        $sync();
        $alert = InventoryAlert::where('supplier_product_id', $pool->id)->sole();
        $this->assertSame(['out_of_stock', 'OPEN'], [$alert->type->value, $alert->status->value]);

        $pool->update(['is_paused' => true]);
        $this->travel(1)->minutes();
        $sync();
        $this->assertSame('RESOLVED', $alert->fresh()->status->value);
    }

    /**
     * @return list<array{string, string, string, string}>
     */
    private function prices(string $prefix): array
    {
        return Package::where('primary_sku', 'like', "{$prefix}%")->orderBy('id')->get()
            ->map(fn (Package $package): array => [$package->name, $package->cost_price, $package->sell_price, $package->delivery_type])->all();
    }
}
