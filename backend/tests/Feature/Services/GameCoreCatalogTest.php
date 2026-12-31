<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\StockStatus;
use App\Jobs\DeliverAlertNotificationJob;
use App\Models\InventoryAlert;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Suppliers\GameCoreCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\FakesGameCore;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\SyncsStock;
use Tests\TestCase;

/**
 * What we read from the products of GameCore, and the stock check of every minute.
 */
class GameCoreCatalogTest extends TestCase
{
    use FakesGameCore, FakesLimblox, FakesTopix, RefreshDatabase, SyncsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        config(['services.topix.api_key' => null, 'services.limblox.api_key' => null]);
        $this->useGameCore();
    }

    /**
     * The names are from https://gamecore-api.tech/en/supply/roblox and in similar forms. A wrong amount would cost real money.
     */
    #[TestWith(['400 Robux', '400 ROBUX'])]
    #[TestWith(['1.700 Robux (Login)', '1700 ROBUX'])]
    #[TestWith(['22.500 Robux', '22500 ROBUX'])]
    #[TestWith(['2,000 Robux', '2000 ROBUX'])]
    #[TestWith(['30 AUD', '30 AUD'])]
    #[TestWith(['$10', '10 USD'])]
    #[TestWith(['Roblox Gift Card $25', '25 USD'])]
    #[TestWith(['10.50 USD', null])]
    #[TestWith(['1.50 USD', null])]
    #[TestWith(['400 Robux + 50 bonus', null])]
    #[TestWith(['2 x 400 Robux', null])]
    #[TestWith(['Robux 400', null])]
    #[TestWith(['Premium', null])]
    #[TestWith(['', null])]
    public function test_the_amount_in_a_name(string $name, ?string $amount): void
    {
        $this->assertSame($amount, GameCoreCatalog::describe(self::gameCoreCard(['name' => $name]))['amount']);
    }

    /**
     * @param  array<string, mixed>  $product
     */
    #[DataProvider('products')]
    public function test_which_products_we_can_order(array $product, ?string $kind, ?string $field, ?string $problem): void
    {
        $facts = GameCoreCatalog::describe($product);

        $this->assertSame([$kind, $field, $problem], [$facts['kind'], $facts['username_field'], $facts['problem']]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string|null, string|null, string|null}>
     */
    public static function products(): array
    {
        $field = fn (array $changes): array => ['id' => 'username', 'type' => 'text', 'label' => 'x', 'required' => true, ...$changes];
        $schema = fn (array ...$fields): array => self::gameCoreProduct(['deliveryDataSchema' => $fields]);

        return [
            'by username' => [self::gameCoreProduct(), 'top_up', 'username', null],
            'another name of the field' => [$schema($field(['id' => 'roblox_user_name'])), 'top_up', 'roblox_user_name', null],
            'a field that nobody must fill in' => [$schema($field([]), $field(['id' => 'note', 'required' => false])), 'top_up', 'username', null],
            'by user ID' => [$schema($field(['id' => 'userId'])), null, null, 'fields'],
            'two fields' => [$schema($field([]), $field(['id' => 'gamepassUrl'])), null, null, 'fields'],
            'a password' => [$schema($field(['type' => 'password'])), null, null, 'fields'],
            'a field with a strange name' => [$schema($field(['id' => 'a:username'])), null, null, 'fields'],
            'no field' => [$schema(), null, null, 'fields'],
            'with login' => [self::gameCoreProduct(['deliveryType' => 'login_required']), null, null, 'delivery_type'],
            'not classified' => [self::gameCoreProduct(['deliveryType' => null]), null, null, 'delivery_type'],
            'a card' => [self::gameCoreCard(), 'card', null, null],
            'a card with a question' => [self::gameCoreCard(['deliveryDataSchema' => [$field([])]]), null, null, 'fields'],
            'a card without an amount' => [self::gameCoreCard(['name' => 'Premium']), null, null, 'amount'],
            'top-up of something else' => [self::gameCoreProduct(['name' => '10 USD']), null, null, 'fields'],
        ];
    }

    #[TestWith(['robux_viaid:400', 'api_direct', '400 ROBUX'])]
    #[TestWith(['robux_group:400', 'api_direct', null])]
    #[TestWith(['RBX-PIN-10', 'pin_stock', '10 USD'])]
    #[TestWith(['RBX-PIN-1000 Robux', 'pin_stock', '1000 ROBUX'])]
    #[TestWith(['RBX-PIN-30 AUD', 'pin_stock', '30 AUD'])]
    #[TestWith(['RBX-PIN-x', 'pin_stock', null])]
    public function test_the_amount_of_a_package(string $sku, string $type, ?string $amount): void
    {
        $this->assertSame($amount, GameCoreCatalog::amountOf(new Package(['primary_sku' => $sku, 'delivery_type' => $type])));
    }

    public function test_the_command_loads_the_catalog_and_everything_new_is_paused(): void
    {
        $this->fakeGameCore();

        $this->artisan('gamecore:sync-catalog')->expectsOutputToContain('GameCore lists 6 products')->assertExitCode(0);

        $this->assertSame(6, SupplierProduct::whereRelation('supplier', 'code', 'gamecore')->where('is_paused', true)->count());
        $product = $this->product('roblox:170465685');
        $this->assertSame(['400 Robux', '3.3100', StockStatus::InStock], [$product->name, $product->cost_usd, $product->stock_status]);
        $this->assertEquals(['kind' => 'top_up', 'amount' => '400 ROBUX', 'username_field' => 'username', 'regions' => ['global'], 'problem' => null], $product->details);
        // Nobody knows our balance before an admin has entered it.
        $this->assertNull(Supplier::where('code', 'gamecore')->sole()->balance_usd);
        [$request] = $this->requestsToGameCore('/b2b/catalog/games/roblox/products');
        $this->assertSame('en', $request['locale']);
    }

    /**
     * An admin has started a product. Loading the catalog again must not stop it, and must not hide that it is sold out.
     */
    public function test_a_second_load_keeps_the_choice_of_the_admin(): void
    {
        $products = self::gameCoreProducts();
        $this->fakeGameCore(['/b2b/catalog/games/roblox/products' => Http::sequence()
            ->pushResponse(self::gameCoreAnswer($products))
            ->pushResponse(self::gameCoreAnswer([[...$products[0], 'name' => '400 Robux (new)'], $products[2]]))]);
        $package = $this->topixPackage('robux_viaid:400', '3.99');
        $this->startAtGameCore($package, 170465685);

        $this->artisan('gamecore:sync-catalog')->assertExitCode(0);

        $this->assertFalse($this->product('roblox:170465685')->is_paused);
        $this->assertSame('400 Robux (new)', $this->product('roblox:170465685')->name);
        $this->assertSame(StockStatus::OutOfStock, $this->product('roblox:170465681')->stock_status);
    }

    #[TestWith([['services.gamecore.enabled' => false], 'GAMECORE_ENABLED'])]
    #[TestWith([['services.gamecore.api_key' => null], 'GAMECORE_API_KEY'])]
    public function test_the_command_needs_its_settings(array $settings, string $text): void
    {
        config($settings);

        $this->artisan('gamecore:sync-catalog')->expectsOutputToContain($text)->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_the_command_explains_a_catalog_without_roblox(): void
    {
        $this->fakeGameCore(['/b2b/catalog/games/roblox/products' => Http::sequence()
            ->pushResponse(self::gameCoreAnswer([]))
            ->pushResponse(Http::response(['error' => 'Unauthorized', 'message' => 'Invalid or missing API key'], 401))]);

        $this->artisan('gamecore:sync-catalog')->expectsOutputToContain('Enable Roblox')->assertExitCode(1);
        $this->artisan('gamecore:sync-catalog')->expectsOutputToContain('INVALID_KEY')->assertExitCode(1);
        $this->assertDatabaseMissing('suppliers', ['code' => 'gamecore']);
    }

    /**
     * Only a product that is missing from the list is sold out. The price already has the 5 % of GameCore in it.
     */
    public function test_the_stock_check_of_every_minute(): void
    {
        $products = self::gameCoreProducts();
        $this->fakeGameCore(['/b2b/catalog/games/roblox/products' => Http::sequence()
            ->pushResponse(self::gameCoreAnswer($products))
            ->pushResponse(self::gameCoreAnswer([[...$products[0], 'wholesalePrice' => 3.40], $products[2]]))
            ->pushResponse(self::gameCoreAnswer([[...$products[0], 'wholesalePrice' => 0], $products[2]]))
            ->pushResponse(self::gameCoreError('Internal server error', 500))]);
        $package = $this->topixPackage('robux_viaid:400', '3.99');
        $this->startAtGameCore($package, 170465685);
        Bus::fake([DeliverAlertNotificationJob::class]);

        $this->dispatchDue();
        $this->assertSame([StockStatus::InStock, 'listed'], $this->stockOf('roblox:170465685'));
        $this->assertSame('3.4000', $this->product('roblox:170465685')->cost_usd);

        // A price of 0 means that nobody can order it.
        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame([StockStatus::OutOfStock, 'not_listed'], $this->stockOf('roblox:170465685'));
        $this->assertSame(1, InventoryAlert::where('type', 'out_of_stock')->count());

        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame([StockStatus::ApiError, 'server_error'], $this->stockOf('roblox:170465685'));
        $this->assertSame([], $this->app->make(GameCoreCatalog::class)->offers([$package->refresh()]));
    }

    /**
     * An admin can type a wrong link into the form of the package, or change its SKU later.
     */
    public function test_a_link_to_another_amount_does_not_count(): void
    {
        $this->fakeGameCore();
        $package = $this->topixPackage('robux_viaid:400', '9.99');
        $this->startAtGameCore($package, 170465685);
        $this->assertTrue($this->app->make(GameCoreCatalog::class)->isStarted($package));

        // Without syncPackage(), like a change in the database.
        $package->update(['primary_sku' => 'robux_viaid:800']);
        $this->assertFalse($this->app->make(GameCoreCatalog::class)->isStarted($package));

        foreach (['gamecore:170465681', 'gamecore:170452999', 'gamecore:1', 'gamecore:', '1:2', null] as $link) {
            $package->update(['primary_sku' => 'robux_viaid:400', 'backup_sku' => $link]);
            $this->artisan('inventory:map-packages');
            $this->assertFalse($package->supplierMappings()->whereRelation('supplier', 'code', 'gamecore')->exists(), (string) $link);
        }
    }

    /**
     * @return list<Request>
     */
    private function requestsToGameCore(string $path): array
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $path))->pluck(0)->all();
    }
}
