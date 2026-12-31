<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AlertType;
use App\Jobs\DeliverAlertNotificationJob;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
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
 * The owner loads the products of GameCore, links them, sets the prices and starts the sale.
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

        $loaded = $this->postJson(self::URL.'/sync')->assertStatus(200)->assertJsonCount(6, 'data.products');
        $card = $this->named($loaded, '30 AUD');
        $this->assertSame(
            ['card', '30 AUD', ['AU'], null, '20.4800', 'IN_STOCK', false, [], false],
            [$card['kind'], $card['amount'], $card['regions'], $card['problem'], $card['cost_usd'], $card['status'], $card['is_started'], $card['packages'], $card['has_package']],
        );
        $this->assertSame([null, 'delivery_type'], [$this->named($loaded, '400 Robux (Login)')['kind'], $this->named($loaded, '400 Robux (Login)')['problem']]);

        // The new package has the usual markup of 10 %, and customers do not see it yet.
        $linked = $this->named($this->postJson(self::URL."/products/{$card['id']}/link")->assertStatus(200), '30 AUD');
        $package = Package::where('primary_sku', 'RBX-PIN-30 AUD')->sole();
        $this->assertSame([['id' => $package->id, 'name' => '30 AUD Gift Card', 'primary_sku' => 'RBX-PIN-30 AUD', 'is_active' => true, 'sell_price_usd' => '22.53']], $linked['packages']);
        $this->assertSame(['pin_stock', 'gamecore:170452955', '20.48'], [$package->delivery_type, $package->backup_sku, $package->cost_price]);
        $this->assertFalse($linked['is_started']);
        $this->assertNotContains('RBX-PIN-30 AUD', $this->shopSkus());

        // 20.48 USD plus 5 %, rounded up. Nothing is added for the 5 % of GameCore, because they are in its price.
        $this->postJson(self::URL.'/prices', ['kind' => 'card', 'markup_percent' => '5'])->assertStatus(200)->assertJsonPath('data.updated', 1);
        $this->assertSame('21.51', $package->fresh()->sell_price);

        $started = $this->patchJson(self::URL."/products/{$card['id']}", ['is_paused' => false])->assertStatus(200);
        $this->assertTrue($this->named($started, '30 AUD')['is_started']);
        $this->assertContains('RBX-PIN-30 AUD', $this->shopSkus());

        $this->patchJson(self::URL."/products/{$card['id']}", ['is_paused' => true])->assertStatus(200);
        $this->assertNotContains('RBX-PIN-30 AUD', $this->shopSkus());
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

        $this->assertSame(['gamecore:170465685', null], [$instant->fresh()->backup_sku, $group->fresh()->backup_sku]);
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
        $card = Package::where('primary_sku', 'RBX-PIN-10')->sole();
        $loaded = $this->postJson(self::URL.'/sync');
        $id = $this->named($loaded, '10 USD')['id'];
        $this->postJson(self::URL."/products/{$id}/link");
        $this->patchJson(self::URL."/products/{$id}", ['is_paused' => false]);
        $this->assertTrue($this->app->make(GameCoreCatalog::class)->isStarted($card->refresh()));

        // Somebody edits the package by hand.
        $this->patchJson("/api/admin/packages/{$card->id}", ['backup_sku' => null])->assertStatus(200);
        $this->patchJson("/api/admin/packages/{$card->id}", ['backup_sku' => 'gamecore:170452111'])->assertStatus(200);

        $this->assertFalse($this->app->make(GameCoreCatalog::class)->isStarted($card->refresh()));
    }

    public function test_what_an_admin_cannot_do(): void
    {
        $loaded = $this->postJson(self::URL.'/sync');
        $id = $this->named($loaded, '30 AUD')['id'];

        $this->postJson(self::URL.'/products/'.$this->named($loaded, '400 Robux (Login)')['id'].'/link')->assertStatus(404);
        $this->postJson(self::URL.'/products/999999/link')->assertStatus(404);
        // Without a package, there is nothing to sell.
        $this->patchJson(self::URL."/products/{$id}", ['is_paused' => false])->assertStatus(404);
        $this->patchJson(self::URL."/products/{$id}")->assertStatus(400);
        $this->postJson(self::URL.'/prices', ['kind' => 'x', 'markup_percent' => '201'])->assertStatus(400)->assertJsonStructure(['error' => ['details' => ['kind', 'markup_percent']]]);
        // The products of the other suppliers are not on this page.
        $limblox = Supplier::where('code', 'limblox')->sole()->id;
        $this->patchJson(self::URL.'/products/'.SupplierProduct::where('supplier_id', $limblox)->value('id'), ['is_paused' => false])->assertStatus(404);
    }

    public function test_an_error_of_gamecore_says_nothing_about_the_products(): void
    {
        Exceptions::fake();
        $this->postJson(self::URL.'/sync')->assertStatus(200);
        Http::swap(new Factory);
        Http::fake([self::GAMECORE_URL.'/*' => self::gameCoreError('Internal server error', 500)]);

        $this->postJson(self::URL.'/sync')->assertStatus(503)->assertJsonPath('error.code', 'SUPPLIER_CHECK_UNAVAILABLE');
        $this->getJson(self::URL)->assertJsonCount(6, 'data.products');
        config(['services.gamecore.enabled' => false]);
        $this->postJson(self::URL.'/sync')->assertStatus(503);
        $this->getJson(self::URL)->assertJsonPath('data.is_enabled', false);
    }

    /**
     * GameCore has no endpoint for the balance, so the admin enters it, and the usual alerts watch it.
     */
    public function test_the_owner_enters_the_balance_and_gets_the_usual_alerts(): void
    {
        $this->postJson(self::URL.'/sync');
        $this->getJson('/api/admin/suppliers')->assertJsonPath('data.2.balance', [
            'balance_usd' => null, 'checked_at' => null, 'low_balance_usd' => '5.00', 'is_low' => false, 'is_counted' => true,
        ]);

        $this->patchJson('/api/admin/suppliers/gamecore', ['balance_usd' => '12.00'])->assertStatus(200)->assertJsonPath('data.balance_usd', '12.00');
        $this->assertSame(0, InventoryAlert::count());

        // An order was paid with this money. The check of every five minutes finds it, without a request.
        $balances = $this->app->make(SupplierBalanceService::class);
        $balances->spend('gamecore', self::GAMECORE_ORDER, 9.97);
        $sent = Http::recorded()->count();
        $balances->check('gamecore');
        $alert = InventoryAlert::sole();
        $this->assertSame([AlertType::LowBalance, '2.03'], [$alert->type, $alert->context['balance_usd']]);
        $this->assertSame($sent, Http::recorded()->count());
        $this->getJson('/api/admin/alerts/summary')->assertJsonPath('data.low_balances', [
            ['code' => 'gamecore', 'name' => 'GameCore', 'balance_usd' => '2.03', 'low_balance_usd' => '5.00'],
        ]);

        $this->patchJson('/api/admin/suppliers/gamecore', ['balance_usd' => '50', 'low_balance_usd' => '10'])->assertStatus(200)
            ->assertJsonPath('data.balance_usd', '50.00')->assertJsonPath('data.low_balance_usd', '10.00');
        $this->assertSame(AlertType::BalanceRestored, InventoryAlert::latest('id')->first()->type);

        // Topix and Limblox tell us the balance themselves.
        $this->patchJson('/api/admin/suppliers/limblox', ['balance_usd' => '50'])->assertStatus(400)->assertJsonStructure(['error' => ['details' => ['balance_usd']]]);
        $this->patchJson('/api/admin/suppliers/gamecore')->assertStatus(400);
    }

    public function test_the_other_admin_pages_know_gamecore(): void
    {
        $this->postJson(self::URL.'/sync');
        $this->postJson(self::URL.'/products/'.$this->named($this->getJson(self::URL), '30 AUD')['id'].'/link');

        $this->getJson('/api/admin/suppliers')->assertStatus(200)->assertJsonPath('data.2.name', 'GameCore');
        $this->getJson('/api/admin/inventory/mappings?supplier=gamecore')->assertStatus(200)->assertJsonPath('data.0.product_code', 'roblox:170452955');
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
     * @return list<string>
     */
    private function shopSkus(): array
    {
        return array_column($this->getJson('/api/packages?game=roblox')->json('packages'), 'sku');
    }
}
