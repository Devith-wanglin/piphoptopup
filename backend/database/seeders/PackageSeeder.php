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
        'mlbb' => [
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
        ],
        'freefire' => [
            ['sku' => 'FF-DIA-25', 'name' => '25 Diamonds', 'cost' => '0.25', 'sell' => '0.35', 'note' => null],
            ['sku' => 'FF-DIA-100', 'name' => '100 Diamonds', 'cost' => '0.90', 'sell' => '1.09', 'note' => null],
            ['sku' => 'FF-DIA-210', 'name' => '210 Diamonds', 'cost' => '1.80', 'sell' => '2.19', 'note' => null],
            ['sku' => 'FF-DIA-310', 'name' => '310 Diamonds', 'cost' => '2.65', 'sell' => '3.19', 'note' => null],
            ['sku' => 'FF-DIA-520', 'name' => '520 Diamonds', 'cost' => '4.40', 'sell' => '5.29', 'note' => null],
            ['sku' => 'FF-DIA-1060', 'name' => '1060 Diamonds', 'cost' => '8.80', 'sell' => '10.59', 'note' => null],
            ['sku' => 'FF-DIA-1080', 'name' => '1080 Diamonds', 'cost' => '9.00', 'sell' => '10.79', 'note' => null],
            ['sku' => 'FF-DIA-2180', 'name' => '2180 Diamonds', 'cost' => '17.80', 'sell' => '21.29', 'note' => null],
            ['sku' => 'FF-DIA-5600', 'name' => '5600 Diamonds', 'cost' => '44.50', 'sell' => '52.99', 'note' => null],
            ['sku' => 'FF-WEEKLY', 'name' => 'Weekly Membership', 'cost' => '1.60', 'sell' => '1.99', 'note' => null],
            ['sku' => 'FF-MONTHLY', 'name' => 'Monthly Membership', 'cost' => '7.80', 'sell' => '9.49', 'note' => null],
            ['sku' => 'FF-BOOYAH', 'name' => 'Booyah Pass Card', 'cost' => '2.60', 'sell' => '3.19', 'note' => null],
            ['sku' => 'FF-LEVELUP', 'name' => 'Level Up Pass', 'cost' => '3.20', 'sell' => '3.89', 'note' => '1x per account'],
        ],
        // The number in the SKU is the value of the gift card in USD.
        Game::ROBLOX => [
            ['sku' => 'RBX-PIN-5', 'name' => '$5 Gift Card', 'cost' => '5.00', 'sell' => '5.49', 'note' => null],
            ['sku' => 'RBX-PIN-10', 'name' => '$10 Gift Card', 'cost' => '10.00', 'sell' => '10.79', 'note' => null],
            ['sku' => 'RBX-PIN-25', 'name' => '$25 Gift Card', 'cost' => '25.00', 'sell' => '26.49', 'note' => null],
        ],
    ];

    public function run(): void
    {
        foreach (self::PACKAGES as $gameSlug => $packages) {
            $this->seedGame(Game::where('slug', $gameSlug)->firstOrFail(), $packages);
        }
    }

    /**
     * @param  list<array{sku: string, name: string, cost: string, sell: string, note: string|null}>  $packages
     */
    private function seedGame(Game $game, array $packages): void
    {
        foreach ($packages as $package) {
            // Existing rows are left alone so that seeding again never resets prices edited by an admin.
            Package::firstOrCreate(
                ['game_id' => $game->id, 'primary_sku' => $package['sku']],
                [
                    'name' => $package['name'],
                    'delivery_type' => $game->slug === Game::ROBLOX ? 'pin_stock' : 'api_direct',
                    'cost_price' => $package['cost'],
                    'sell_price' => $package['sell'],
                    'badge_note' => $package['note'],
                    'is_active' => true,
                ],
            );
        }
    }
}
