<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AlertType;
use App\Jobs\DeliverAlertNotificationJob;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
use App\Models\Order;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Inventory\SupplierBalanceService;
use App\Services\Suppliers\GameCoreCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakesGameCore;
use Tests\Support\FakesTopix;
use Tests\TestCase;

/**
 * The owner loads the products of Nexus, links them, sets the prices and starts the sale.
 */
class AdminGameCoreTest extends TestCase
{
    use FakesGameCore, FakesTopix, RefreshDatabase;

    private const string URL = '/api/admin/roblox/gamecore';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->seed(DatabaseSeeder::class);
        $this->useGameCore();
        $this->fakeGameCore();
        Bus::fake([DeliverAlertNotificationJob::class]);
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_from_an_empty_page_to_the_sale_of_a_card(): void
    {
        $this->getJson(self::URL)->assertStatus(200)->assertExactJson(['data' => ['is_enabled' => true, 'products' => []]]);

        $loaded = $this->postJson(self::URL.'/sync')->assertStatus(200)->assertJsonCount(5, 'data.products');
        $card = $this->named($loaded, '2000 Robux');
        $this->assertSame(
            ['card', 'roblox:robux-code:2000', '2000 ROBUX', ['US'], null, '20.4800', 'IN_STOCK', false, [], false],
            [$card['kind'], $card['product_id'], $card['amount'], $card['regions'], $card['problem'], $card['cost_usd'], $card['status'], $card['is_started'], $card['packages'], $card['has_package']],
        );
        $this->assertSame([null, 'fields'], [$this->named($loaded, '600 Robux')['kind'], $this->named($loaded, '600 Robux')['problem']]);

        // The new package has the usual markup of 10 %. Until the start, a card in Robux comes from Topix, which does not have this one.
        $linked = $this->named($this->postJson(self::URL."/products/{$card['id']}/link")->assertStatus(200), '2000 Robux');
        $package = Package::where('primary_sku', 'RBX-PIN-2000 Robux')->sole();
        $this->assertSame([['id' => $package->id, 'name' => '2000 Robux Gift Card', 'primary_sku' => 'RBX-PIN-2000 Robux', 'is_active' => true, 'sell_price_usd' => '22.53']], $linked['packages']);
        $this->assertSame(['pin_stock', 'gamecore:roblox:robux-code:2000', '20.48'], [$package->delivery_type, $package->backup_sku, $package->cost_price]);
        $this->assertFalse($linked['is_started']);
        $this->assertNobodyCanOrder($package);

        // 20.48 USD plus 5 %, rounded up.
        $this->postJson(self::URL.'/prices', ['kind' => 'card', 'markup_percent' => '5'])->assertStatus(200)->assertJsonPath('data.updated', 1);
        $this->assertSame('21.51', $package->fresh()->sell_price);

        $started = $this->patchJson(self::URL."/products/{$card['id']}", ['is_paused' => false])->assertStatus(200);
        $this->assertTrue($this->named($started, '2000 Robux')['is_started']);
        $this->assertContains('RBX-PIN-2000 Robux', array_column($this->getJson('/api/packages?game=roblox')->json('packages'), 'sku'));
        $this->order($package)->assertStatus(201);

        $this->patchJson(self::URL."/products/{$card['id']}", ['is_paused' => true])->assertStatus(200);
        Order::query()->delete();
        $this->assertNobodyCanOrder($package);
        $this->assertSame(['gamecore.linked', 'gamecore.priced', 'gamecore.paused', 'gamecore.paused'], AdminAuditLog::where('action', 'like', 'gamecore.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_a_top_up_is_linked_to_the_instant_transfer_of_the_same_amount(): void
    {
        $instant = $this->topixPackage('robux_viaid:400', '3.00');
        $group = $this->topixPackage('robux_group:400', '3.00');
        $loaded = $this->postJson(self::URL.'/sync');
        $top_up = $this->named($loaded, '400 Robux');
        $this->assertTrue($top_up['has_package']);

        $this->postJson(self::URL."/products/{$top_up['id']}/link")->assertStatus(200);

        $this->assertSame(['gamecore:'.self::GAMECORE_TOP_UP, null], [$instant->fresh()->backup_sku, $group->fresh()->backup_sku]);
        // Limblox is the first supplier, so its cost stays, and a price is only raised.
        $this->postJson(self::URL.'/prices', ['kind' => 'top_up', 'markup_percent' => '10'])->assertJsonPath('data.updated', 1);
        $this->assertSame(['0.80', '3.65'], [$instant->fresh()->cost_price, $instant->fresh()->sell_price]);
        $this->postJson(self::URL.'/prices', ['kind' => 'top_up', 'markup_percent' => '0'])->assertJsonPath('data.updated', 0);
        $this->assertSame('3.65', $instant->fresh()->sell_price);

        // There is no Instant Transfer of 80 Robux, so there is nothing to step in for.
        $this->postJson(self::URL.'/products/'.$this->named($loaded, '80 Robux')['id'].'/link')->assertStatus(404)->assertJsonPath('error.code', 'PACKAGE_NOT_FOUND');
    }

    public function test_a_package_changes_to_another_product_only_with_a_new_start(): void
    {
        $this->fakeGameCore();
        $card = $this->topixPackage('RBX-PIN-800 Robux', '10.99');
        $loaded = $this->postJson(self::URL.'/sync');
        $id = $this->named($loaded, '800 Robux')['id'];
        $this->postJson(self::URL."/products/{$id}/link");
        $this->patchJson(self::URL."/products/{$id}", ['is_paused' => false]);
        $this->assertTrue($this->app->make(GameCoreCatalog::class)->isStarted($card->refresh()));

        // Somebody edits the package by hand.
        $this->patchJson("/api/admin/packages/{$card->id}", ['backup_sku' => null])->assertStatus(200);
        $this->patchJson("/api/admin/packages/{$card->id}", ['backup_sku' => 'gamecore:'.self::GAMECORE_CARD])->assertStatus(200);

        $this->assertFalse($this->app->make(GameCoreCatalog::class)->isStarted($card->refresh()));
    }

    public function test_what_an_admin_cannot_do(): void
    {
        $loaded = $this->postJson(self::URL.'/sync');
        $id = $this->named($loaded, '2000 Robux')['id'];

        $this->postJson(self::URL.'/products/'.$this->named($loaded, '600 Robux')['id'].'/link')->assertStatus(404);
        $this->postJson(self::URL.'/products/999999/link')->assertStatus(404);
        // Without a package, there is nothing to sell.
        $this->patchJson(self::URL."/products/{$id}", ['is_paused' => false])->assertStatus(404);
        $this->patchJson(self::URL."/products/{$id}")->assertStatus(400);
        $this->postJson(self::URL.'/prices', ['kind' => 'x', 'markup_percent' => '201'])->assertStatus(400)->assertJsonStructure(['error' => ['details' => ['kind', 'markup_percent']]]);
        // The products of the other suppliers are not on this page.
        $limblox = Supplier::where('code', 'limblox')->sole()->id;
        $this->patchJson(self::URL.'/products/'.SupplierProduct::where('supplier_id', $limblox)->value('id'), ['is_paused' => false])->assertStatus(404);
    }

    public function test_an_error_of_nexus_says_nothing_about_the_products(): void
    {
        Exceptions::fake();
        $this->postJson(self::URL.'/sync')->assertStatus(200);
        Http::swap(new Factory);
        Http::fake([self::GAMECORE_URL.'/*' => self::gameCoreError('SERVER_ERROR', 500)]);

        $this->postJson(self::URL.'/sync')->assertStatus(503)->assertJsonPath('error.code', 'SUPPLIER_CHECK_UNAVAILABLE');
        $this->getJson(self::URL)->assertJsonCount(5, 'data.products');
        config(['services.gamecore.enabled' => false]);
        $this->postJson(self::URL.'/sync')->assertStatus(503);
        $this->getJson(self::URL)->assertJsonPath('data.is_enabled', false);
    }

    /**
     * The balance comes from Nexus, so nobody can type one in.
     */
    public function test_the_balance_and_its_limit(): void
    {
        $this->postJson(self::URL.'/sync');
        $this->app->make(SupplierBalanceService::class)->check('gamecore');

        $this->getJson('/api/admin/suppliers')->assertJsonPath('data.2.balance', [
            'balance_usd' => '50.00', 'checked_at' => now()->toIso8601ZuluString(), 'low_balance_usd' => '5.00', 'is_low' => false,
        ]);
        $this->patchJson('/api/admin/suppliers/gamecore', ['balance_usd' => '12.00'])->assertStatus(400);
        $this->patchJson('/api/admin/suppliers/gamecore', ['low_balance_usd' => '60'])->assertStatus(200)->assertJsonPath('data.is_low', true);
        $this->assertSame([AlertType::LowBalance, '50.00'], [InventoryAlert::sole()->type, InventoryAlert::sole()->context['balance_usd']]);
        $this->getJson('/api/admin/alerts/summary')->assertJsonPath('data.low_balances', [
            ['code' => 'gamecore', 'name' => 'Nexus', 'balance_usd' => '50.00', 'low_balance_usd' => '60.00'],
        ]);
    }

    public function test_the_other_admin_pages_know_gamecore(): void
    {
        $this->postJson(self::URL.'/sync');
        $this->postJson(self::URL.'/products/'.$this->named($this->getJson(self::URL), '2000 Robux')['id'].'/link');

        $this->getJson('/api/admin/suppliers')->assertStatus(200)->assertJsonPath('data.2.name', 'Nexus');
        $this->getJson('/api/admin/inventory/mappings?supplier=gamecore')->assertStatus(200)->assertJsonPath('data.0.product_code', 'roblox:robux-code:2000');
        $this->getJson('/api/admin/inventory/summary')->assertStatus(200)->assertJsonPath('data.suppliers.2.code', 'gamecore');
        $this->getJson('/api/admin/inventory/items?supplier=gamecore')->assertStatus(200)->assertJsonPath('data.0.status', 'IN_STOCK');
        $this->getJson('/api/admin/inventory/trends?range=24h')->assertStatus(200);
        $this->postJson('/api/admin/suppliers/gamecore/refresh')->assertStatus(202);
    }

    /**
     * @return array<string, mixed>
     */
    private function named(TestResponse $answer, string $name): array
    {
        return collect($answer->json('data.products'))->where('name', $name)->sortBy(fn (array $product): int => $product['kind'] === 'top_up' ? 0 : 1)->firstOrFail();
    }

    /**
     * Nobody can pay for a card that no supplier delivers.
     */
    private function assertNobodyCanOrder(Package $card): void
    {
        Exceptions::fake();
        $this->order($card)->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
        $this->assertDatabaseCount('orders', 0);
    }

    private function order(Package $card): TestResponse
    {
        return $this->postJson('/api/orders', ['game' => 'roblox', 'package_id' => $card->id, 'player_id' => 'Builder_KH', 'age_verified' => true]);
    }
}
