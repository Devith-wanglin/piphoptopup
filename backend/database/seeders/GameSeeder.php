<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Game;
use Illuminate\Database\Seeder;

class GameSeeder extends Seeder
{
    private const array GAMES = [
        [
            'slug' => 'mlbb',
            'name' => 'Mobile Legends: Bang Bang',
            'input_type' => 'uid_zone',
            'region_notice' => 'Global / Cambodia',
        ],
        [
            'slug' => 'freefire',
            'name' => 'Garena Free Fire',
            'input_type' => 'uid',
            'region_notice' => 'Supports KH / SG / MY / PH accounts',
        ],
        [
            'slug' => Game::ROBLOX,
            'name' => 'Roblox',
            'input_type' => 'username',
            'region_notice' => 'Gift card code in USD. You redeem it yourself at roblox.com/redeem',
        ],
    ];

    public function run(): void
    {
        foreach (self::GAMES as $game) {
            Game::updateOrCreate(['slug' => $game['slug']], [...$game, 'is_active' => true]);
        }
    }
}
