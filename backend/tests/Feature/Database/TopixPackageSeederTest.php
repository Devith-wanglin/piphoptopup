<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Package;
use App\Models\User;
use App\Services\Suppliers\TopixCatalog;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TopixPackageSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakesTopix;
use Tests\TestCase;

class TopixPackageSeederTest extends TestCase
{
    use FakesTopix, RefreshDatabase;

    private const array PRICES = [
        'mlbb' => ['Weekly Elite Pack' => 0.71, '172' => 2.18, '86' => 1.11, '55' => 0.8, '165' => 2.3, '275' => 3.8, '565' => 7.6],
        'freefire_sg' => ['100' => 0.905, 'broken' => 'n/a', 'free' => 0],
        'robux_viaid' => ['1000' => 9.5, '100' => 1],
        'roblox' => ['1000 Robux' => 9.734, '50 Robux' => 0.567, 'Mystery card' => 1],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        config(['services.supplier.markup_percent' => 10.0]);
    }

    public function test_it_creates_a_package_for_everything_that_topix_sells(): void
    {
        $this->fakePrices();

        $this->seed(TopixPackageSeeder::class);

        $this->assertSame([
            // The cost is rounded up to a cent. So is the price, which is 10 percent higher.
            ['mlbb', '55 Diamonds', 'mlbb:55', '0.80', '0.88', 'First top-up bonus'],
            ['mlbb', '86 Diamonds', 'mlbb:86', '1.11', '1.23', null],
            ['mlbb', '165 Diamonds', 'mlbb:165', '2.30', '2.53', 'First top-up bonus'],
            ['mlbb', '172 Diamonds', 'mlbb:172', '2.18', '2.40', null],
            ['mlbb', '275 Diamonds', 'mlbb:275', '3.80', '4.18', 'First top-up bonus'],
            ['mlbb', '565 Diamonds', 'mlbb:565', '7.60', '8.36', 'First top-up bonus'],
            ['mlbb', 'Weekly Elite Pack', 'mlbb:Weekly Elite Pack', '0.71', '0.79', null],
            ['freefire', '100 Diamonds', 'freefire_sg:100', '0.91', '1.01', null],
            ['roblox', '100 Robux', 'robux_viaid:100', '1.00', '1.10', null],
            ['roblox', '1000 Robux', 'robux_viaid:1000', '9.50', '10.45', null],
            ['roblox', '50 Robux Gift Card', 'RBX-PIN-50 Robux', '0.57', '0.63', null],
            ['roblox', '1000 Robux Gift Card', 'RBX-PIN-1000 Robux', '9.74', '10.72', null],
        ], $this->topixPackages()->map(fn (Package $package): array => [
            $package->game->slug, $package->name, $package->primary_sku, $package->cost_price, $package->sell_price, $package->badge_note,
        ])->all());
        $this->assertSame(
            ['RBX-PIN-50 Robux', 'RBX-PIN-1000 Robux'],
            $this->topixPackages()->where('delivery_type', 'pin_stock')->pluck('primary_sku')->all(),
        );
    }

    public function test_afterwards_topix_can_deliver_everything_that_is_on_sale(): void
    {
        $this->fakePrices();
        $before = Package::where('is_active', true)->pluck('id');

        $this->seed(TopixPackageSeeder::class);

        $active = Package::with('game')->where('is_active', true)->get();
        $this->assertSame($this->topixPackages()->pluck('id')->all(), $active->sortBy('id')->pluck('id')->values()->all());
        $this->assertCount(12, $active);
        // Throws when the package is not a product of Topix.
        $active->each(fn (Package $package) => $this->app->make(TopixCatalog::class)->productOf($package));
        // The placeholders are only switched off, because old orders need them.
        $this->assertSame($before->count(), Package::whereKey($before)->where('is_active', false)->count());
        // Customers can choose between Robux and gift cards.
        $this->getJson('/api/games')
            ->assertJsonPath('games.2.robux_send.in_stock', true)
            ->assertJsonPath('games.2.delivery_types', ['api_direct', 'pin_stock']);
    }

    public function test_gift_cards_from_our_own_stock_stay_on_sale(): void
    {
        config(['services.roblox.pin_driver' => 'stock']);
        $this->fakePrices();

        $this->seed(TopixPackageSeeder::class);

        $this->assertSame(3, Package::where('is_active', true)->whereIn('primary_sku', ['RBX-PIN-5', 'RBX-PIN-10', 'RBX-PIN-25'])->count());
        $this->assertDatabaseMissing('packages', ['primary_sku' => 'MLBB-DIA-56', 'is_active' => true]);
    }

    public function test_running_it_again_keeps_the_changes_of_an_admin_and_adds_what_is_new(): void
    {
        $this->fakePrices();
        $this->seed(TopixPackageSeeder::class);
        Package::where('primary_sku', 'mlbb:86')->update(['sell_price' => '1.49']);
        Package::where('primary_sku', 'robux_viaid:100')->delete();

        $this->seed(TopixPackageSeeder::class);

        $this->assertCount(12, $this->topixPackages());
        $this->assertSame('1.49', Package::where('primary_sku', 'mlbb:86')->sole()->sell_price);
    }

    public function test_packages_that_an_older_version_has_created_go_on_sale_with_the_price_of_today(): void
    {
        $this->fakePrices();
        $this->seed(TopixPackageSeeder::class);
        // The older version created every package like this, and nobody has touched them since.
        Package::whereKey($this->topixPackages()->modelKeys())->toBase()->update(['is_active' => false, 'sell_price' => '0.10']);
        $this->travel(1)->days();

        $this->seed(TopixPackageSeeder::class);

        $this->assertCount(12, $this->topixPackages()->where('is_active', true));
        $this->assertSame('1.23', Package::where('primary_sku', 'mlbb:86')->sole()->sell_price);
    }

    public function test_packages_that_an_admin_has_switched_off_stay_off(): void
    {
        $this->fakePrices();
        $this->seed(TopixPackageSeeder::class);
        $this->travel(1)->minutes();
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
        $switchedOff = ['mlbb:86', 'freefire_sg:100', 'robux_viaid:100', 'RBX-PIN-50 Robux'];

        foreach (Package::whereIn('primary_sku', $switchedOff)->pluck('id') as $id) {
            $this->patchJson("/api/admin/packages/{$id}", ['is_active' => false])->assertStatus(200);
        }

        $this->seed(TopixPackageSeeder::class);
        $this->assertSame($switchedOff, $this->topixPackages()->where('is_active', false)->pluck('primary_sku')->values()->all());

        $this->patchJson('/api/admin/roblox/robux', ['robux_paused' => true])->assertStatus(200);
        $this->seed(TopixPackageSeeder::class);
        $this->getJson('/api/games')->assertJsonPath('games.2.robux_send.in_stock', false);
    }

    public function test_a_game_without_an_answer_does_not_stop_the_others(): void
    {
        $this->fakePrices(['mlbb' => Http::response(['code' => '502', 'message' => 'Try again'], 502)]);

        $this->artisan('db:seed', ['--class' => TopixPackageSeeder::class])
            ->expectsOutput('mlbb: UNKNOWN: topix answered with status 502 (502: Try again).')
            ->expectsOutput('freefire_sg: 3 offered, 1 new packages, 1 active, 13 others switched off')
            ->expectsOutput('robux_viaid: 2 offered, 2 new packages, 2 active, 3 others switched off')
            ->expectsOutput('roblox: 3 offered, 2 new packages, 2 active, 0 others switched off')
            ->assertSuccessful();

        $this->assertCount(5, $this->topixPackages());
        $this->assertDatabaseHas('packages', ['primary_sku' => 'MLBB-DIA-56', 'is_active' => true]);
    }

    public function test_it_leaves_robux_send_alone_while_limblox_delivers_it(): void
    {
        $this->fakePrices();
        config(['services.roblox.supplier_driver' => 'limblox']);

        $this->artisan('db:seed', ['--class' => TopixPackageSeeder::class])
            ->expectsOutput('robux_viaid: Roblox Robux come from ROBLOX_SUPPLIER_DRIVER, so they are left as they are.')
            ->assertSuccessful();

        $skus = $this->topixPackages()->pluck('primary_sku')->all();
        $this->assertNotContains('robux_viaid:100', $skus);
        $this->assertNotContains('robux_viaid:1000', $skus);
        $this->assertContains('mlbb:55', $skus);
        $this->assertContains('freefire_sg:100', $skus);
        $this->assertContains('RBX-PIN-50 Robux', $skus);
    }

    public function test_it_changes_nothing_while_another_supplier_delivers_the_orders(): void
    {
        config(['services.supplier.driver' => 'smileone']);
        $before = Package::orderBy('id')->get()->toArray();

        $this->artisan('db:seed', ['--class' => TopixPackageSeeder::class])
            ->expectsOutput('SUPPLIER_DRIVER is not topix, so nobody could deliver these packages.');

        $this->assertSame($before, Package::orderBy('id')->get()->toArray());
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, PromiseInterface>  $answers
     */
    private function fakePrices(array $answers = []): void
    {
        $this->fakeTopix(['/topix_api_denominations' => fn (Request $request): PromiseInterface => $answers[$request['game']]
            ?? Http::response(self::PRICES[$request['game']])]);
    }

    /**
     * @return Collection<int, Package>
     */
    private function topixPackages(): Collection
    {
        return Package::with('game')->orderBy('id')->get()
            ->filter(fn (Package $package): bool => TopixCatalog::isProduct($package->primary_sku))
            ->values();
    }
}
