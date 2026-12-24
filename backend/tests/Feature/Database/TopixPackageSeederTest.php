<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Package;
use App\Models\User;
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
            ['55 Diamonds', 'mlbb:55', '0.80', '0.88', 'First top-up bonus'],
            ['86 Diamonds', 'mlbb:86', '1.11', '1.23', null],
            ['165 Diamonds', 'mlbb:165', '2.30', '2.53', 'First top-up bonus'],
            ['172 Diamonds', 'mlbb:172', '2.18', '2.40', null],
            ['275 Diamonds', 'mlbb:275', '3.80', '4.18', 'First top-up bonus'],
            ['565 Diamonds', 'mlbb:565', '7.60', '8.36', 'First top-up bonus'],
            ['Weekly Elite Pack', 'mlbb:Weekly Elite Pack', '0.71', '0.79', null],
            ['100 Diamonds', 'freefire_sg:100', '0.91', '1.01', null],
            ['100 Robux', 'robux_viaid:100', '1.00', '1.10', null],
            ['1000 Robux', 'robux_viaid:1000', '9.50', '10.45', null],
        ], $this->topixPackages()->map(fn (Package $package): array => [
            $package->name, $package->primary_sku, $package->cost_price, $package->sell_price, $package->badge_note,
        ])->all());
        // An admin has to look at the packages of the other games first.
        $this->assertSame(['robux_viaid:100', 'robux_viaid:1000'], $this->activeTopixSkus());
        $this->getJson('/api/games')->assertJsonPath('games.2.robux_send.in_stock', true);
        $this->assertSame(['api_direct'], $this->topixPackages()->pluck('delivery_type')->unique()->all());
        $this->assertSame(['mlbb', 'freefire', 'roblox'], $this->topixPackages()->pluck('game.slug')->unique()->values()->all());
    }

    public function test_running_it_again_keeps_the_changes_of_an_admin_and_adds_what_is_new(): void
    {
        $this->fakePrices();
        $this->seed(TopixPackageSeeder::class);
        Package::where('primary_sku', 'mlbb:86')->update(['sell_price' => '1.49', 'is_active' => true]);
        Package::where('primary_sku', 'robux_viaid:100')->delete();

        $this->seed(TopixPackageSeeder::class);

        $this->assertCount(10, $this->topixPackages());
        $package = Package::where('primary_sku', 'mlbb:86')->sole();
        $this->assertSame(['1.49', true], [$package->sell_price, $package->is_active]);
    }

    public function test_robux_that_an_older_version_has_created_go_on_sale(): void
    {
        $this->fakePrices();
        $this->seed(TopixPackageSeeder::class);
        // The older version created every package like this, and nobody has touched them since.
        Package::where('primary_sku', 'like', '%:%')->toBase()->update(['is_active' => false]);

        $this->seed(TopixPackageSeeder::class);

        $this->assertSame(['robux_viaid:100', 'robux_viaid:1000'], $this->activeTopixSkus());
    }

    public function test_robux_that_an_admin_has_switched_off_stay_off(): void
    {
        $this->fakePrices();
        $this->seed(TopixPackageSeeder::class);
        $this->travel(1)->minutes();
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
        $id = Package::where('primary_sku', 'robux_viaid:100')->value('id');
        $this->patchJson("/api/admin/packages/{$id}", ['is_active' => false])->assertStatus(200);

        $this->seed(TopixPackageSeeder::class);
        $this->assertSame(['robux_viaid:1000'], $this->activeTopixSkus());

        $this->patchJson('/api/admin/roblox/robux', ['robux_paused' => true])->assertStatus(200);
        $this->seed(TopixPackageSeeder::class);
        $this->getJson('/api/games')->assertJsonPath('games.2.robux_send.in_stock', false);
    }

    public function test_a_game_without_an_answer_does_not_stop_the_others(): void
    {
        $this->fakePrices(['mlbb' => Http::response(['code' => '502', 'message' => 'Try again'], 502)]);

        $this->artisan('db:seed', ['--class' => TopixPackageSeeder::class])
            ->expectsOutput('mlbb: UNKNOWN: topix answered with status 502 (502: Try again).')
            ->expectsOutput('freefire_sg: 3 offered, 1 new packages, 0 active')
            ->expectsOutput('robux_viaid: 2 offered, 2 new packages, 2 active')
            ->assertSuccessful();

        $this->assertCount(3, $this->topixPackages());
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
     * @return list<string>
     */
    private function activeTopixSkus(): array
    {
        return $this->topixPackages()->where('is_active', true)->pluck('primary_sku')->all();
    }

    /**
     * @return Collection<int, Package>
     */
    private function topixPackages(): Collection
    {
        return Package::with('game')->where('primary_sku', 'like', '%:%')->orderBy('id')->get();
    }
}
