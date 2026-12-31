<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Game;
use Database\Seeders\GameSeeder;
use Database\Seeders\PackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListGamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_active_games_in_the_contract_shape(): void
    {
        $this->seed(GameSeeder::class);

        $this->getJson('/api/games')
            ->assertStatus(200)
            ->assertExactJson([
                'games' => [
                    [
                        'slug' => 'mlbb',
                        'name' => 'Mobile Legends: Bang Bang',
                        'input_type' => 'uid_zone',
                        'region_notice' => 'Global / Cambodia',
                        'is_active' => true,
                        'delivery_types' => [],
                    ],
                    [
                        'slug' => 'freefire',
                        'name' => 'Garena Free Fire',
                        'input_type' => 'uid',
                        'region_notice' => 'Supports KH / SG / MY / PH accounts',
                        'is_active' => true,
                        'delivery_types' => [],
                    ],
                    [
                        'slug' => 'roblox',
                        'name' => 'Roblox',
                        'input_type' => 'username',
                        'region_notice' => 'Gift card code. You redeem it yourself at roblox.com/redeem',
                        'is_active' => true,
                        'delivery_types' => [],
                        'robux_send' => ['in_stock' => false, 'routes' => [], 'group_url' => null],
                    ],
                ],
            ]);
    }

    public function test_it_says_how_the_active_packages_of_a_game_are_delivered(): void
    {
        $this->seed([GameSeeder::class, PackageSeeder::class]);
        $deliveryTypes = fn (): array => $this->getJson('/api/games')->json('games.*.delivery_types');

        $this->assertSame([['api_direct'], ['api_direct'], ['pin_stock']], $deliveryTypes());

        $robux = Game::where('slug', 'roblox')->firstOrFail()->packages()->create([
            'name' => '100 Robux',
            'primary_sku' => 'robux_viaid:100',
            'delivery_type' => 'api_direct',
            'cost_price' => '1.00',
            'sell_price' => '1.20',
            'is_active' => false,
        ]);
        $this->assertSame(['pin_stock'], $deliveryTypes()[2]);

        $robux->update(['is_active' => true]);
        $this->assertSame(['api_direct', 'pin_stock'], $deliveryTypes()[2]);
    }

    public function test_it_says_whether_robux_are_in_stock(): void
    {
        $this->seed([GameSeeder::class, PackageSeeder::class]);
        config(['services.roblox.stock_group_url' => 'https://t.me/robux_stock']);
        $roblox = Game::where('slug', 'roblox')->firstOrFail();
        $robux = $roblox->packages()->create([
            'name' => '100 Robux',
            'primary_sku' => 'robux_viaid:100',
            'delivery_type' => 'api_direct',
            'cost_price' => '1.00',
            'sell_price' => '1.20',
            'is_active' => false,
        ]);
        $assertStock = fn (bool $inStock) => $this->getJson('/api/games')->assertJsonPath(
            'games.2.robux_send',
            ['in_stock' => $inStock, 'routes' => $inStock ? ['instant_transfer'] : [], 'group_url' => 'https://t.me/robux_stock'],
        );

        // Gift cards are on sale, but they are not Robux.
        $assertStock(false);

        $robux->update(['is_active' => true]);
        $assertStock(true);

        $roblox->update(['robux_paused' => true]);
        $assertStock(false);
    }

    public function test_it_excludes_inactive_games(): void
    {
        $this->seed(GameSeeder::class);
        Game::where('slug', 'freefire')->update(['is_active' => false]);

        $this->getJson('/api/games')
            ->assertStatus(200)
            ->assertJsonCount(2, 'games')
            ->assertJsonPath('games.0.slug', 'mlbb');
    }

    public function test_it_returns_an_empty_list_when_no_game_is_active(): void
    {
        $this->getJson('/api/games')
            ->assertStatus(200)
            ->assertExactJson(['games' => []]);
    }

    public function test_it_returns_the_contract_error_when_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get('/api/games')->assertStatus(200);
        }

        $this->get('/api/games')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertExactJson([
                'error' => [
                    'code' => 'RATE_LIMITED',
                    'message' => 'Too many requests. Please try again later.',
                ],
            ]);
    }
}
