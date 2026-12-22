<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Game;
use App\Models\Package;
use Illuminate\Database\Seeder;

class PackageSeeder extends Seeder
{
    // Prices are a placeholder until Smile.one price list.
    private const array PACKAGES = [
        ['sku' => 'MLBB-DIA-11', 'name' => '11 Diamonds', 'cost' => '0.20', 'sell' => '0.29', 'note' => null],
        ['sku' => 'MLBB-DIA-22', 'name' => '22 Diamonds', 'cost' => '0.35', 'sell' => '0.49', 'note' => null],
        ['sku' => 'MLBB-DIA-56', 'name' => '56 Diamonds', 'cost' => '0.80', 'sell' => '0.99', 'note' => null],
        ['sku' => 'MLBB-DIA-86', 'name' => '86 Diamonds', 'cost' => '1.20', 'sell' => '1.49', 'note' => null],
        ['sku' => 'MLBB-DIA-172', 'name' => '172 Diamonds', 'cost' => '2.40', 'sell' => '2.99', 'note' => null],
        ['sku' => 'MLBB-DIA-257', 'name' => '257 Diamonds', 'cost' => '3.50', 'sell' => '4.29', 'note' => null],
        ['sku' => 'MLBB-DIA-706', 'name' => '706 Diamonds', 'cost' => '9.50', 'sell' => '11.99', 'note' => null],
        ['sku' => 'MLBB-DIA-2195', 'name' => '2195 Diamonds', 'cost' => '28.00', 'sell' => '34.99', 'note' => null],
        ['sku' => 'MLBB-WDP', 'name' => 'Weekly Diamond Pass', 'cost' => '1.20', 'sell' => '1.49', 'note' => 'Max stack 10 weeks'],
        ['sku' => 'MLBB-TWLIGHT', 'name' => 'Twilight Pass', 'cost' => '8.50', 'sell' => '9.99', 'note' => '1x per account'],
    ];

    public function run(): void
    {
        $game = Game::where('slug', 'mlbb')->firstOrFail();

        foreach (self::PACKAGES as $package) {
            // Existing rows are left alone so that seeding again never resets prices edited by an admin.
            Package::firstOrCreate(
                ['game_id' => $game->id, 'primary_sku' => $package['sku']],
                [
                    'name' => $package['name'],
                    'delivery_type' => 'api_direct',
                    'cost_price' => $package['cost'],
                    'sell_price' => $package['sell'],
                    'badge_note' => $package['note'],
                    'is_active' => true,
                ],
            );
        }
    }
}
