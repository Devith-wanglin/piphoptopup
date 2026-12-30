<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\CapabilityStatus;
use App\Enums\MappingState;
use App\Models\AdminAuditLog;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Inventory\SupplierMappingService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TopixPackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesTopix;
use Tests\TestCase;

class SupplierMappingsTest extends TestCase
{
    use FakesTopix, RefreshDatabase;

    private const string URL = '/api/admin/inventory/mappings';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        Sanctum::actingAs($this->admin = User::where('role', 'admin')->firstOrFail());
    }

    /**
     * @param  array<string, array{string, bool, int|null}>  $expected  by supplier
     */
    #[DataProvider('skus')]
    public function test_the_sku_names_the_products(string $sku, array $expected): void
    {
        $package = $this->topixPackage($sku);
        $this->map($package);

        $this->assertSame($expected, $this->productsOf($package));
        $this->assertSame([], array_diff($package->supplierMappings()->pluck('state')->map->value->all(), ['unverified']));
    }

    /**
     * @return array<string, array{string, array<string, array{string, bool, int|null}>}>
     */
    public static function skus(): array
    {
        return [
            'Mobile Legends' => ['mlbb:86', ['topix' => ['mlbb:86', false, null]]],
            'a name instead of a number' => ['mlbb:Weekly Elite Pack', ['topix' => ['mlbb:Weekly Elite Pack', false, null]]],
            'Free Fire' => ['freefire_sg:100', ['topix' => ['freefire_sg:100', false, null]]],
            'gift card in Robux' => ['RBX-PIN-1000 Robux', ['topix' => ['roblox:1000 Robux', false, null]]],
            'Robux Send' => ['robux_viaid:500', ['topix' => ['robux_viaid:500', false, null], 'limblox' => ['instant_transfer', true, 500]]],
        ];
    }

    /**
     * The seeded packages are placeholders and gift cards from our own stock.
     */
    public function test_a_sku_that_no_supplier_knows_gets_no_mapping(): void
    {
        $this->artisan('inventory:map-packages')->expectsOutput('topix: 0 packages')->expectsOutput('limblox: 0 packages')->assertSuccessful();

        // A product of another game is no product of this one.
        $package = $this->topixPackage('mlbb:86');
        $package->update(['primary_sku' => 'freefire_sg:100']);
        $this->map($package);
        $this->assertDatabaseCount('package_supplier_mappings', 0);
    }

    public function test_the_command_maps_old_packages_once_and_asks_no_supplier(): void
    {
        array_map($this->topixPackage(...), ['mlbb:86', 'robux_viaid:100', 'robux_viaid:500']);

        foreach (range(1, 2) as $ignored) {
            $this->artisan('inventory:map-packages')
                ->expectsOutput('topix: 3 packages')
                ->expectsOutput('limblox: 2 packages')
                ->assertSuccessful();
        }

        // All amounts of Robux share one pool. The pools of the three routes are always there.
        $this->assertSame(['mlbb:86', 'robux_viaid:100', 'robux_viaid:500'], SupplierProduct::where('is_shared_pool', false)->orderBy('id')->pluck('product_code')->all());
        $this->assertDatabaseCount('supplier_products', 6);
        $this->assertDatabaseCount('admin_audit_logs', 0);
        Http::assertNothingSent();
    }

    public function test_a_second_run_keeps_what_an_admin_has_decided(): void
    {
        $mapping = $this->mappingOf($this->topixPackage('robux_viaid:100'), 'limblox');
        $this->verify($mapping)->assertStatus(200);
        $before = $mapping->fresh()->getAttributes();

        $this->travel(1)->days();
        $this->artisan('inventory:map-packages');

        $this->assertSame($before, $mapping->fresh()->getAttributes());
    }

    public function test_it_lists_and_filters(): void
    {
        $robux = $this->topixPackage('robux_viaid:100');
        $this->map($this->topixPackage('mlbb:86'));
        $limblox = $this->mappingOf($robux, 'limblox');

        $this->getJson(self::URL)->assertStatus(200)->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 20, 'total' => 3, 'last_page' => 1]);
        $this->getJson(self::URL.'?per_page=2&page=2')->assertJsonCount(1, 'data')->assertJsonPath('meta.last_page', 2);
        $this->getJson(self::URL.'?game=mlbb')->assertJsonCount(1, 'data')->assertJsonPath('data.0.product_code', 'mlbb:86');
        $this->getJson(self::URL.'?state=verified')->assertJsonCount(0, 'data');
        $this->getJson(self::URL.'?supplier=limblox&state=unverified')->assertExactJson([
            'data' => [[
                'id' => $limblox->id,
                'supplier' => 'limblox',
                'package' => [
                    'id' => $robux->id,
                    'name' => 'Package robux_viaid:100',
                    'game' => 'roblox',
                    'primary_sku' => 'robux_viaid:100',
                    'delivery_type' => 'api_direct',
                    'is_active' => true,
                ],
                'product_code' => 'instant_transfer',
                'is_shared_pool' => true,
                'pool_units' => 100,
                'state' => 'unverified',
                'has_duplicate' => false,
                'region' => null,
                'note' => null,
                'verified_by' => null,
                'verified_at' => null,
            ]],
            'meta' => ['current_page' => 1, 'per_page' => 20, 'total' => 1, 'last_page' => 1],
        ]);

        foreach (['supplier=nexus', 'state=sold', 'per_page=101', 'page=0'] as $query) {
            $this->getJson(self::URL.'?'.$query)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        }
    }

    public function test_an_admin_verifies_and_disables_a_mapping(): void
    {
        $mapping = $this->mappingOf($this->topixPackage('mlbb:86'), 'topix');

        $this->verify($mapping, ['region' => 'Global', 'note' => 'Checked in the price list'])
            ->assertStatus(200)
            ->assertJsonPath('data.state', 'verified')
            ->assertJsonPath('data.region', 'Global')
            ->assertJsonPath('data.note', 'Checked in the price list')
            ->assertJsonPath('data.verified_by', $this->admin->name)
            ->assertJsonPath('data.verified_at', '2026-12-28T12:00:00Z');

        $this->verify($mapping, ['state' => 'disabled'])
            ->assertJsonPath('data.state', 'disabled')
            ->assertJsonPath('data.verified_by', null)
            ->assertJsonPath('data.verified_at', null);

        [$first, $second] = AdminAuditLog::orderBy('id')->get()->all();
        $this->assertSame([$this->admin->id, 'mapping.updated', 'package_supplier_mappings', $mapping->id], [
            $first->admin_id, $first->action, $first->subject_type, $first->subject_id,
        ]);
        $this->assertSame(['unverified', 'verified', 'mlbb:86', 'Global'], [
            $first->changes['before']['state'], $first->changes['after']['state'],
            $first->changes['after']['product_code'], $first->changes['after']['region'],
        ]);
        $this->assertSame(['verified', 'disabled'], [$second->changes['before']['state'], $second->changes['after']['state']]);
    }

    public function test_a_new_sku_needs_a_new_check(): void
    {
        $package = $this->topixPackage('robux_viaid:100');
        $mapping = $this->mappingOf($package, 'limblox');
        $this->verify($mapping, ['region' => 'Global', 'note' => 'Checked'])->assertStatus(200);

        $this->patchJson("/api/admin/packages/{$package->id}", ['sell_price_usd' => '1.99'])->assertStatus(200);
        $this->assertSame(MappingState::Verified, $mapping->fresh()->state);

        $this->patchJson("/api/admin/packages/{$package->id}", ['primary_sku' => 'robux_viaid:200'])->assertStatus(200);
        $changed = $mapping->fresh();
        $this->assertSame(
            [MappingState::Unverified, 200, null, null, null, null],
            [$changed->state, $changed->pool_units, $changed->region, $changed->note, $changed->verified_by, $changed->verified_at],
        );
        $log = AdminAuditLog::where('action', 'mapping.product_changed')->where('subject_id', $mapping->id)->sole();
        $this->assertSame([100, 'verified', 200, 'unverified', $this->admin->id], [
            $log->changes['before']['pool_units'], $log->changes['before']['state'],
            $log->changes['after']['pool_units'], $log->changes['after']['state'], $log->admin_id,
        ]);

        // The admin still sees the old SKU in another tab.
        $this->verify($mapping, ['primary_sku' => 'robux_viaid:100'])->assertStatus(409)->assertJsonPath('error.code', 'MAPPING_OUTDATED');
        $this->assertSame(MappingState::Unverified, $mapping->fresh()->state);
    }

    public function test_a_sku_without_a_supplier_removes_the_mapping_and_keeps_the_history(): void
    {
        $package = $this->topixPackage('mlbb:86');
        $mapping = $this->mappingOf($package, 'topix');

        $this->patchJson("/api/admin/packages/{$package->id}", ['primary_sku' => 'MLBB-DIA-86'])->assertStatus(200);

        $this->assertModelMissing($mapping);
        $this->assertSame('mlbb:86', AdminAuditLog::where('action', 'mapping.removed')->sole()->changes['before']['product_code']);
        $this->verify($mapping, ['primary_sku' => 'MLBB-DIA-86'])->assertStatus(404)->assertJsonPath('error.code', 'MAPPING_NOT_FOUND');
    }

    /**
     * Somebody changed the database by hand.
     */
    public function test_a_mapping_that_does_not_fit_the_package_cannot_be_verified(): void
    {
        $package = $this->topixPackage('mlbb:86');
        $mapping = $this->mappingOf($package, 'topix');
        DB::table('packages')->where('id', $package->id)->update(['primary_sku' => 'mlbb:172']);

        $this->verify($mapping, ['primary_sku' => 'mlbb:172'])->assertStatus(409);
        $this->artisan('inventory:map-packages');
        $this->verify($mapping, ['primary_sku' => 'mlbb:172'])->assertStatus(200)->assertJsonPath('data.product_code', 'mlbb:172');
    }

    public function test_a_new_package_is_mapped_at_once(): void
    {
        $gameId = Package::firstOrFail()->game->id;

        $id = $this->postJson('/api/admin/packages', [
            'game_id' => $gameId, 'name' => '86 Diamonds', 'primary_sku' => 'mlbb:86', 'cost_price' => '1.00', 'sell_price_usd' => '1.20',
        ])->assertStatus(201)->json('data.id');

        $this->assertSame(['topix' => ['mlbb:86', false, null]], $this->productsOf(Package::findOrFail($id)));
    }

    public function test_the_packages_of_the_topix_seeder_are_mapped(): void
    {
        $this->useTopix();
        $this->fakeTopix();

        $this->seed(TopixPackageSeeder::class);

        // The numbers from before anything else maps them. Robux Send can come from both suppliers.
        $this->getJson('/api/admin/suppliers')
            ->assertJsonPath('data.0.mappings.0', ['state' => 'unverified', 'total' => 13])
            ->assertJsonPath('data.1.mappings.0', ['state' => 'unverified', 'total' => 2]);
    }

    public function test_two_packages_on_sale_for_the_same_product_are_marked(): void
    {
        $first = $this->topixPackage('robux_viaid:100');
        $second = $this->topixPackage('robux_viaid:100');
        $this->topixPackage('robux_viaid:500');
        $this->artisan('inventory:map-packages');
        $marked = fn (): array => collect($this->getJson(self::URL.'?per_page=100')->json('data'))
            ->where('has_duplicate', true)->map(fn (array $row): string => "{$row['package']['id']} {$row['supplier']}")->values()->all();

        // 500 Robux come from the same pool, but they are another amount.
        $this->assertSame(["{$first->id} topix", "{$first->id} limblox", "{$second->id} topix", "{$second->id} limblox"], $marked());

        $second->update(['is_active' => false]);
        $this->assertSame(["{$second->id} topix", "{$second->id} limblox"], $marked());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('invalidChanges')]
    public function test_it_rejects_invalid_changes(array $data, string $field): void
    {
        $mapping = $this->mappingOf($this->topixPackage('mlbb:86'), 'topix');

        $this->verify($mapping, $data)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED')->assertJsonStructure(['error' => ['details' => [$field]]]);
        $this->assertDatabaseCount('admin_audit_logs', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidChanges(): array
    {
        return [
            'unknown state' => [['state' => 'approved'], 'state'],
            'no state' => [['state' => null], 'state'],
            'no SKU' => [['primary_sku' => null], 'primary_sku'],
            'long note' => [['note' => str_repeat('a', 501)], 'note'],
            'long region' => [['region' => str_repeat('a', 51)], 'region'],
        ];
    }

    public function test_it_shows_both_suppliers_without_a_secret(): void
    {
        config(['services.topix.api_key' => 'topix-secret', 'services.limblox.api_key' => 'limblox-secret']);
        $this->verify($this->mappingOf($this->topixPackage('robux_viaid:100'), 'limblox'));

        $response = $this->getJson('/api/admin/suppliers')->assertStatus(200)->assertJsonCount(2, 'data');

        [$topix, $limblox] = $response->json('data');
        $this->assertSame(['topix', 'limblox'], [$topix['code'], $limblox['code']]);
        $status = fn (array $supplier, string $name): string => collect($supplier['capabilities'])->firstWhere('name', $name)['status'];
        // Decision D1: a listed product of Topix is not a product in stock.
        $this->assertSame(['not_supported', 'unknown'], [$status($topix, 'stock_quantity'), $status($topix, 'availability')]);
        $this->assertSame(['verified', 'not_supported'], [$status($limblox, 'stock_quantity'), $status($limblox, 'catalogue')]);
        $this->assertSame([
            ['state' => 'unverified', 'total' => 1], ['state' => 'verified', 'total' => 0], ['state' => 'disabled', 'total' => 0],
        ], $topix['mappings']);
        $this->assertSame(1, $limblox['mappings'][1]['total']);

        foreach ([$topix, $limblox] as $supplier) {
            $this->assertCount(12, $supplier['capabilities']);
            foreach ($supplier['capabilities'] as $capability) {
                $this->assertNotNull(CapabilityStatus::tryFrom($capability['status']));
                $this->assertNotSame('', $capability['evidence']);
            }
        }
        $this->assertStringNotContainsString('secret', $response->content());
        Http::assertNothingSent();
    }

    public function test_only_admins_get_in(): void
    {
        $mapping = $this->mappingOf($this->topixPackage('mlbb:86'), 'topix');
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/suppliers')->assertStatus(403);
        $this->getJson(self::URL)->assertStatus(403);
        $this->verify($mapping)->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->assertSame(MappingState::Unverified, $mapping->fresh()->state);
    }

    /**
     * Phase 2 only describes. Who delivers a package, and whether it can be sold, does not depend on a mapping.
     */
    public function test_a_mapping_changes_nothing_for_customers(): void
    {
        $package = $this->topixPackage('mlbb:86');
        $before = $this->getJson('/api/packages?game=mlbb')->json();

        $this->verify($this->mappingOf($package, 'topix'), ['state' => 'disabled'])->assertStatus(200);

        $this->assertSame($before, $this->getJson('/api/packages?game=mlbb')->json());
    }

    private function map(Package $package): void
    {
        $this->app->make(SupplierMappingService::class)->syncPackage($package);
    }

    private function mappingOf(Package $package, string $supplier): PackageSupplierMapping
    {
        $this->map($package);

        return $package->supplierMappings()->whereRelation('supplier', 'code', $supplier)->sole();
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function verify(PackageSupplierMapping $mapping, array $changes = []): TestResponse
    {
        return $this->patchJson(self::URL."/{$mapping->id}", [
            'state' => 'verified', 'primary_sku' => $mapping->package->primary_sku, ...$changes,
        ]);
    }

    /**
     * @return array<string, array{string, bool, int|null}>
     */
    private function productsOf(Package $package): array
    {
        return $package->supplierMappings()->with(['supplier', 'product'])->orderBy('supplier_id')->get()
            ->mapWithKeys(fn (PackageSupplierMapping $mapping): array => [
                $mapping->supplier->code => [$mapping->product->product_code, $mapping->product->is_shared_pool, $mapping->pool_units],
            ])->all();
    }
}
