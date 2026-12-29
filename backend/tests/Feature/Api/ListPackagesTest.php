<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Game;
use App\Models\Package;
use Database\Seeders\GameSeeder;
use Database\Seeders\PackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ListPackagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.bakong.exchange_rate' => 4000]);
        $this->seed(GameSeeder::class);
    }

    public function test_it_returns_packages_in_the_contract_shape(): void
    {
        $game = Game::where('slug', 'mlbb')->firstOrFail();
        $diamonds = $this->createPackage($game);
        $pass = $this->createPackage($game, [
            'name' => 'Twilight Pass',
            'primary_sku' => 'MLBB-TWLIGHT',
            'sell_price' => '9.99',
            'badge_note' => '1x per account',
        ]);

        $this->getJson('/api/packages?game=mlbb')
            ->assertStatus(200)
            ->assertExactJson([
                'game' => [
                    'slug' => 'mlbb',
                    'name' => 'Mobile Legends: Bang Bang',
                    'input_type' => 'uid_zone',
                    'region_notice' => 'Global / Cambodia',
                ],
                'packages' => [
                    [
                        'id' => $diamonds->id,
                        'name' => '56 Diamonds',
                        'sku' => 'MLBB-DIA-56',
                        'sell_price_usd' => '0.99',
                        'sell_price_khr' => 4000,
                        'badge_note' => null,
                        'delivery_type' => 'api_direct',
                        'delivery_time' => '1-5 seconds',
                    ],
                    [
                        'id' => $pass->id,
                        'name' => 'Twilight Pass',
                        'sku' => 'MLBB-TWLIGHT',
                        'sell_price_usd' => '9.99',
                        'sell_price_khr' => 40000,
                        'badge_note' => '1x per account',
                        'delivery_type' => 'api_direct',
                        'delivery_time' => '1-5 seconds',
                    ],
                ],
                'payment_methods' => ['aba_khqr', 'bakong_khqr'],
            ]);
    }

    public function test_it_excludes_inactive_packages(): void
    {
        $this->createPackage(Game::where('slug', 'mlbb')->firstOrFail(), ['is_active' => false]);

        $this->getJson('/api/packages?game=mlbb')
            ->assertStatus(200)
            ->assertJsonPath('packages', []);
    }

    public function test_it_excludes_packages_of_other_games(): void
    {
        $other = Game::create(['slug' => 'other-game', 'name' => 'Other Game', 'input_type' => 'uid']);
        $this->createPackage($other);

        $this->getJson('/api/packages?game=mlbb')
            ->assertStatus(200)
            ->assertJsonPath('packages', []);
    }

    public function test_it_returns_404_for_an_unknown_or_inactive_game(): void
    {
        Game::create(['slug' => 'inactive-game', 'name' => 'Inactive Game', 'input_type' => 'uid', 'is_active' => false]);

        foreach (['unknown', 'inactive-game'] as $slug) {
            $this->get("/api/packages?game={$slug}")
                ->assertStatus(404)
                ->assertExactJson([
                    'error' => ['code' => 'GAME_NOT_FOUND', 'message' => 'Game not found or inactive'],
                ]);
        }
    }

    #[DataProvider('invalidQueries')]
    public function test_it_returns_the_contract_error_for_an_invalid_game_parameter(string $query): void
    {
        $this->get("/api/packages{$query}")
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['game']]])
            ->assertJsonMissingPath('errors');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidQueries(): array
    {
        return [
            'missing' => [''],
            'empty' => ['?game='],
            'array' => ['?game[]=mlbb'],
        ];
    }

    public function test_seeder_activates_all_packages_with_a_margin_and_keeps_admin_edits(): void
    {
        $this->seed(PackageSeeder::class);
        $this->getJson('/api/packages?game=mlbb')->assertStatus(200)->assertJsonCount(10, 'packages');
        $this->getJson('/api/packages?game=freefire')->assertStatus(200)->assertJsonCount(13, 'packages');
        $this->assertSame(0, Package::where('cost_price', '<=', 0)->orWhereColumn('sell_price', '<=', 'cost_price')->count());

        Package::where('primary_sku', 'MLBB-DIA-56')->update(['sell_price' => '1.29']);
        $this->seed(PackageSeeder::class);

        $this->assertDatabaseCount('packages', 26);
        $this->assertSame('1.29', Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail()->sell_price);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPackage(Game $game, array $overrides = []): Package
    {
        return $game->packages()->create([
            'name' => '56 Diamonds',
            'primary_sku' => 'MLBB-DIA-56',
            'delivery_type' => 'api_direct',
            'cost_price' => '0.80',
            'sell_price' => '0.99',
            ...$overrides,
        ]);
    }
}
