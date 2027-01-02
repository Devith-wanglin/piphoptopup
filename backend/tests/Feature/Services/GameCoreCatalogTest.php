<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Enums\StockStatus;
use App\Enums\SupplierHealth;
use App\Jobs\CheckSupplierBalanceJob;
use App\Jobs\DeliverAlertNotificationJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\InventoryAlert;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Alerts\AlertMessage;
use App\Services\Alerts\SupplierHealthEvaluator;
use App\Services\Inventory\SupplierBalanceService;
use App\Services\Suppliers\GameCoreCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesGameCore;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\Support\SyncsStock;
use Tests\TestCase;

/**
 * What we read from the products of Nexus, and the stock check of every minute.
 */
class GameCoreCatalogTest extends TestCase
{
    use CreatesRobloxOrders, FakesGameCore, FakesLimblox, FakesTopix, RefreshDatabase, RunsDeliveries, SyncsStock;

    private const string TOP_UPS = 'roblox:robux-username';

    private const string CARDS = 'roblox:robux-code';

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
     * From the list of Nexus to the order: a package only ever buys the product with its own amount. A wrong ID would cost real money.
     */
    #[DataProvider('gameCoreIds')]
    public function test_every_package_buys_exactly_its_product(string $id, string $sku, int $robux): void
    {
        config(['services.roblox.pin_driver' => 'stock', 'services.limblox.api_key' => self::LIMBLOX_SANDBOX_KEY]);
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class, CheckSupplierBalanceJob::class]);
        $isCard = str_starts_with($id, self::CARDS);
        $ids = array_filter(array_keys(self::gameCoreIds()), fn (string $other): bool => str_starts_with($other, self::CARDS) === $isCard);
        $make = $isCard ? self::gameCoreCard(...) : self::gameCoreProduct(...);
        $products = array_map(fn (string $other): array => $make(['id' => $other, 'name' => 'The same name']), array_values($ids));
        $this->fakeGameCore([
            $isCard ? self::CARDS : self::TOP_UPS => Factory::response($products),
            self::gameCoreApi($id)."/products/{$id}" => Factory::response($make(['id' => $id])),
            self::GAMECORE_ORDERS_PATH.'/'.self::GAMECORE_ORDER => Factory::response(self::gameCoreOrder(changes: ['product' => $id, 'cdKeys' => $isCard ? [['code' => 'CODE-1']] : null])),
        ]);
        $package = $this->topixPackage($sku, '99.00');
        $product = $this->startAtGameCore($package, $id);
        $this->setLimbloxPool(0);

        $this->assertSame([$isCard ? 'card' : 'top_up', "{$robux} ROBUX", null], [$product->details['kind'], $product->details['amount'], $product->details['problem']]);
        $this->assertSame("gamecore:{$id}", GameCoreCatalog::linkTo($id));
        $this->assertSame($id, GameCoreCatalog::linkOf($package));
        $this->assertSame("{$robux} ROBUX", GameCoreCatalog::amountOf($package));
        $order = $this->createRobloxOrder(['roblox_user_id' => 156], $sku);
        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        [$request] = $this->gameCoreOrders();
        $this->assertSame([$id, 1, $isCard ? [] : ['playerId' => 'Builder_KH']], [$request['product'], $request['amount'], (array) $request['deliveryData']]);
        $this->assertLessThanOrEqual(100, strlen($order->fulfillment_request_ref));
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
        $field = fn (array $changes = []): array => ['type' => 'text', 'id' => 'username', 'label' => 'x', 'required' => true, ...$changes];
        $form = fn (array ...$fields): array => self::gameCoreProduct(['deliveryData' => $fields]);
        $amount = fn (array $rule): array => self::gameCoreCard(['amountType' => $rule]);

        return [
            'by username' => [self::gameCoreProduct(), 'top_up', 'playerId', null],
            'another name of the field' => [$form($field(['id' => 'roblox_user_name'])), 'top_up', 'roblox_user_name', null],
            'only the label says it' => [$form($field(['id' => 'account', 'label' => 'Roblox username'])), 'top_up', 'account', null],
            'a field that nobody must fill in' => [$form($field(), $field(['id' => 'note', 'required' => false])), 'top_up', 'username', null],
            'by player ID' => [$form($field(['id' => 'player_id', 'label' => 'Player ID'])), null, null, 'fields'],
            'two fields' => [$form($field(), $field(['id' => 'place_universe_id'])), null, null, 'fields'],
            'a password' => [$form($field(['type' => 'secret'])), null, null, 'fields'],
            'a list to choose from' => [$form($field(['type' => 'select', 'options' => []])), null, null, 'fields'],
            'a field with a strange name' => [$form($field(['id' => 'a:username'])), null, null, 'fields'],
            'no field' => [$form(), null, null, 'fields'],
            'an account instead of Robux' => [self::gameCoreProduct(['type' => 'account']), null, null, 'delivery_type'],
            'a code in the list of the top-ups' => [self::gameCoreProduct(['type' => 'gift_card']), null, null, 'delivery_type'],
            'a card' => [self::gameCoreCard(), 'card', null, null],
            'a key' => [self::gameCoreCard(['type' => 'cdkey']), 'card', null, null],
            'a top-up in the list of the cards' => [self::gameCoreCard(['type' => 'topup']), null, null, 'delivery_type'],
            'a card with a question' => [self::gameCoreCard(['deliveryData' => [$field()]]), null, null, 'fields'],
            'one or more' => [$amount(['type' => 'multiple', 'min' => 1, 'max' => 10, 'step' => 1]), 'card', null, null],
            'any number' => [$amount(['type' => 'multiple']), 'card', null, null],
            'at least two' => [$amount(['type' => 'multiple', 'min' => 2]), null, null, 'amount'],
            'less than one' => [$amount(['type' => 'multiple', 'min' => 0.01, 'max' => 0.5, 'step' => 0.01]), null, null, 'amount'],
            'no amount in the ID' => [self::gameCoreCard(['id' => self::CARDS.':premium']), null, null, 'amount'],
            'an amount with more text' => [self::gameCoreCard(['id' => self::CARDS.':800-bonus']), null, null, 'amount'],
        ];
    }

    /**
     * The name can be in another form or wrong. Only the ID counts.
     */
    public function test_the_amount_comes_from_the_id_and_not_from_the_name(): void
    {
        $this->assertSame('800 ROBUX', GameCoreCatalog::describe(self::gameCoreCard(['name' => 'Roblox Gift Card 10 USD']))['amount']);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @param  list<string>  $regions
     */
    #[TestWith([['region' => ['regions' => [], 'countries' => [], 'excludedCountries' => [], 'global' => true]], ['global']])]
    #[TestWith([['region' => ['regions' => ['NA'], 'countries' => ['US', 'CA'], 'excludedCountries' => [], 'global' => false]], ['US', 'CA']])]
    #[TestWith([['region' => ['regions' => ['EU'], 'countries' => [], 'excludedCountries' => ['BY'], 'global' => false]], ['EU']])]
    #[TestWith([['developer' => 'Roblox'], []])]
    #[TestWith([null, []])]
    public function test_where_a_card_works(?array $metadata, array $regions): void
    {
        $this->assertSame($regions, GameCoreCatalog::describe(self::gameCoreCard(['metadata' => $metadata]))['regions']);
    }

    #[TestWith(['robux_viaid:400', 'api_direct', '400 ROBUX'])]
    #[TestWith(['robux_group:400', 'api_direct', null])]
    #[TestWith(['RBX-PIN-10', 'pin_stock', null])]
    #[TestWith(['RBX-PIN-1000 Robux', 'pin_stock', '1000 ROBUX'])]
    #[TestWith(['RBX-PIN-30 AUD', 'pin_stock', null])]
    #[TestWith(['RBX-PIN-x', 'pin_stock', null])]
    public function test_the_amount_of_a_package(string $sku, string $type, ?string $amount): void
    {
        $this->assertSame($amount, GameCoreCatalog::amountOf(new Package(['primary_sku' => $sku, 'delivery_type' => $type])));
    }

    public function test_the_command_loads_the_catalog_and_everything_new_is_paused(): void
    {
        $this->fakeGameCore();

        $this->artisan('gamecore:sync-catalog')->expectsOutputToContain('Nexus lists 5 products')->assertExitCode(0);

        $this->assertSame(5, SupplierProduct::whereRelation('supplier', 'code', 'gamecore')->where('is_paused', true)->count());
        $product = $this->product(self::GAMECORE_TOP_UP);
        $this->assertSame(['400 Robux', '3.3100', StockStatus::InStock], [$product->name, $product->cost_usd, $product->stock_status]);
        $this->assertEquals(['kind' => 'top_up', 'amount' => '400 ROBUX', 'username_field' => 'playerId', 'regions' => [], 'problem' => null], $product->details);
        $this->assertSame('Nexus', Supplier::where('code', 'gamecore')->sole()->name);
        // Each category through the version that has it.
        $requests = [...$this->requestsTo('/api/v1/products'), ...$this->requestsTo('/api/v3/products')];
        $this->assertSame([self::TOP_UPS, self::CARDS], array_map(fn (Request $request): string => $request['categoryId'], $requests));
        foreach ($requests as $request) {
            $this->assertSame(['metadata', ['Shop '.self::GAMECORE_TOKEN]], [$request['include'], $request->header('Authorization')]);
        }
    }

    /**
     * An admin has started a product. Loading the catalog again must not stop it, and must not hide that it is sold out.
     */
    public function test_a_second_load_keeps_the_choice_of_the_admin(): void
    {
        $products = self::gameCoreLists()[self::TOP_UPS];
        $this->fakeGameCore([self::TOP_UPS => Http::sequence()
            ->pushResponse(Factory::response($products))
            ->pushResponse(Factory::response([[...$products[0], 'name' => '400 Robux (new)']]))]);
        $this->startAtGameCore($this->topixPackage('robux_viaid:400', '3.99'), self::GAMECORE_TOP_UP);

        $this->artisan('gamecore:sync-catalog')->assertExitCode(0);

        $this->assertFalse($this->product(self::GAMECORE_TOP_UP)->is_paused);
        $this->assertSame('400 Robux (new)', $this->product(self::GAMECORE_TOP_UP)->name);
        $this->assertSame(StockStatus::OutOfStock, $this->product('roblox:robux-username:80')->stock_status);
        $this->assertSame(StockStatus::InStock, $this->product(self::GAMECORE_CARD)->stock_status);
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
        $this->fakeGameCore([
            self::TOP_UPS => Http::sequence()->pushResponse(Factory::response([]))->whenEmpty(self::gameCoreError('UNAUTHORIZED', 401)),
            self::CARDS => Factory::response([]),
        ]);

        $this->artisan('gamecore:sync-catalog')->expectsOutputToContain('lists no Robux by username and no gift cards')->assertExitCode(1);
        $this->artisan('gamecore:sync-catalog')->expectsOutputToContain('INVALID_KEY')->assertExitCode(1);
        $this->assertDatabaseMissing('suppliers', ['code' => 'gamecore']);
    }

    /**
     * Only a product that is missing from the list, or that has trouble, is sold out.
     */
    public function test_the_stock_check_of_every_minute(): void
    {
        $products = self::gameCoreLists()[self::TOP_UPS];
        $this->fakeGameCore([self::TOP_UPS => Http::sequence()
            ->pushResponse(Factory::response($products))
            ->pushResponse(Factory::response([[...$products[0], 'price' => 3.40], $products[1]]))
            ->pushResponse(Factory::response([[...$products[0], 'status' => 'degraded'], $products[1]]))
            ->pushResponse(Factory::response($products))
            ->pushResponse(Factory::response([$products[1]]))
            ->pushResponse(self::gameCoreError('SERVER_ERROR', 500))]);
        $package = $this->topixPackage('robux_viaid:400', '3.99');
        $this->startAtGameCore($package, self::GAMECORE_TOP_UP);
        Bus::fake([DeliverAlertNotificationJob::class]);
        $offers = fn (): int => count($this->app->make(GameCoreCatalog::class)->offers([$package->refresh()]));

        $this->dispatchDue();
        $this->assertSame([StockStatus::InStock, 'listed'], $this->stockOf(self::GAMECORE_TOP_UP));
        $this->assertSame(['3.4000', 1], [$this->product(self::GAMECORE_TOP_UP)->cost_usd, $offers()]);

        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame([[StockStatus::OutOfStock, 'not_listed'], 0], [$this->stockOf(self::GAMECORE_TOP_UP), $offers()]);
        $this->assertSame(1, InventoryAlert::where('type', 'out_of_stock')->count());

        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame([StockStatus::InStock, 1], [$this->stockOf(self::GAMECORE_TOP_UP)[0], $offers()]);

        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame([StockStatus::OutOfStock, 'not_listed'], $this->stockOf(self::GAMECORE_TOP_UP));

        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame([[StockStatus::ApiError, 'server_error'], 0], [$this->stockOf(self::GAMECORE_TOP_UP), $offers()]);
    }

    /**
     * The cards and the top-ups are two questions. A problem with one of them says nothing about the other.
     */
    public function test_both_lists_are_checked_every_minute_on_their_own(): void
    {
        $this->fakeGameCore([self::CARDS => Http::sequence()
            // For the two calls of startAtGameCore().
            ->pushResponse(Factory::response(self::gameCoreLists()[self::CARDS]))
            ->pushResponse(Factory::response(self::gameCoreLists()[self::CARDS]))
            ->whenEmpty(self::gameCoreError('SERVER_ERROR', 500))]);
        $this->startAtGameCore($this->topixPackage('robux_viaid:400', '3.99'), self::GAMECORE_TOP_UP);
        $this->startAtGameCore($this->topixPackage('RBX-PIN-800 Robux', '10.99'), self::GAMECORE_CARD);
        Bus::fake([DeliverAlertNotificationJob::class]);
        $sent = count($this->requestsTo('/products'));

        for ($minute = 0; $minute < 5; $minute++) {
            $this->travel(1)->minutes();
            $this->dispatchDue();
        }

        $this->assertGreaterThanOrEqual(7, count($this->requestsTo('/products')) - $sent);
        $this->assertSame(StockStatus::InStock, $this->stockOf(self::GAMECORE_TOP_UP)[0]);
        $this->assertSame(StockStatus::ApiError, $this->stockOf(self::GAMECORE_CARD)[0]);
        $this->assertSame(SupplierHealth::Degraded, $this->app->make(SupplierHealthEvaluator::class)->evaluate('gamecore'));
    }

    /**
     * An admin can type a wrong link into the form of the package, or change its SKU later.
     */
    public function test_a_link_to_another_amount_does_not_count(): void
    {
        $this->fakeGameCore();
        $package = $this->topixPackage('robux_viaid:400', '9.99');
        $this->startAtGameCore($package, self::GAMECORE_TOP_UP);
        $this->assertTrue($this->app->make(GameCoreCatalog::class)->isStarted($package));

        // Without syncPackage(), like a change in the database.
        $package->update(['primary_sku' => 'robux_viaid:800']);
        $this->assertFalse($this->app->make(GameCoreCatalog::class)->isStarted($package));

        $links = [
            'gamecore:roblox:robux-username:80', 'gamecore:'.self::GAMECORE_CARD, 'gamecore:roblox:robux-username:401', 'gamecore:roblox:robux-username:0400',
            'gamecore:roblox:robux:400', 'gamecore:roblox:robux-login:400', self::GAMECORE_TOP_UP, 'gamecore:400', 'gamecore:', '1:2', null,
        ];
        foreach ($links as $link) {
            $package->update(['primary_sku' => 'robux_viaid:400', 'backup_sku' => $link]);
            $this->artisan('inventory:map-packages');
            $this->assertFalse($package->supplierMappings()->whereRelation('supplier', 'code', 'gamecore')->exists(), (string) $link);
        }
    }

    /**
     * Nexus tells us the balance, so the usual check of every five minutes watches it.
     */
    public function test_the_balance_is_asked_and_watched(): void
    {
        $this->fakeGameCore(['/api/v2/shops/my/balance' => Http::sequence()
            ->pushResponse(Factory::response(['balance' => 4.25]))
            ->pushResponse(Factory::response(['balance' => null]))
            ->pushResponse(Factory::response(['balance' => 10]))]);
        $this->artisan('gamecore:sync-catalog')->assertExitCode(0);
        Bus::fake([DeliverAlertNotificationJob::class]);
        $check = fn () => $this->app->make(SupplierBalanceService::class)->check('gamecore');
        $balance = fn (): ?string => Supplier::where('code', 'gamecore')->value('balance_usd');

        $check();
        $this->assertSame('4.2500', $balance());
        $this->assertSame(['low_balance'], InventoryAlert::pluck('type')->map->value->all());
        // The admin looks for an account at Nexus, and knows nothing of our name for it.
        $this->assertStringContainsString('<code>Nexus</code>', AlertMessage::text(InventoryAlert::sole()));
        $this->assertStringNotContainsStringIgnoringCase('gamecore', AlertMessage::text(InventoryAlert::sole()));
        // An answer without a number keeps the old one.
        $check();
        $this->assertSame('4.2500', $balance());
        $check();
        $this->assertSame('10.0000', $balance());
        $this->assertCount(3, $this->requestsTo('/api/v2/shops/my/balance'));
    }
}
