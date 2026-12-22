<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Game;
use Illuminate\Database\Seeder;

class GameSeeder extends Seeder
{
    public function run(): void
    {
        Game::updateOrCreate(
            ['slug' => 'mlbb'],
            [
                'name' => 'Mobile Legends: Bang Bang',
                'input_type' => 'uid_zone',
                'region_notice' => 'Global / Cambodia',
                'is_active' => true,
            ],
        );
    }
}
