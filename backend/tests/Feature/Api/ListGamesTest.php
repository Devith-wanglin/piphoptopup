<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Game;
use Database\Seeders\GameSeeder;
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
                    ],
                    [
                        'slug' => 'freefire',
                        'name' => 'Garena Free Fire',
                        'input_type' => 'uid',
                        'region_notice' => 'Supports KH / SG / MY / PH accounts',
                        'is_active' => true,
                    ],
                    [
                        'slug' => 'roblox',
                        'name' => 'Roblox',
                        'input_type' => 'username',
                        'region_notice' => 'Gift card code in USD. You redeem it yourself at roblox.com/redeem',
                        'is_active' => true,
                    ],
                ],
            ]);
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
