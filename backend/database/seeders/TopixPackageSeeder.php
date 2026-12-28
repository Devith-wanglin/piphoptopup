<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Exceptions\SupplierException;
use App\Models\Game;
use App\Models\Package;
use App\Services\Inventory\SupplierMappingService;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;
use Illuminate\Database\Seeder;

/**
 * Creates a package for everything that Topix sells for our games. It asks Topix, because the list and the prices change.
 * So it is not part of DatabaseSeeder. Run it with: php artisan db:seed --class=TopixPackageSeeder
 *
 * New packages are on sale at once. Packages that exist already stay as they are, so running this again only adds what is
 * new. There are two exceptions:
 *
 * - An older version created packages inactive. Those go on sale too, unless an admin has changed them.
 * - Packages that Topix cannot deliver are switched off, such as the placeholders of PackageSeeder.
 */
class TopixPackageSeeder extends Seeder
{
    private const string FIRST_TOP_UP_NOTE = 'First top-up bonus';

    /**
     * The diamonds of these packages are more on the first top-up of an account.
     */
    private const array FIRST_TOP_UP_SKUS = ['mlbb:55', 'mlbb:165', 'mlbb:275', 'mlbb:565'];

    public function run(TopixService $topix, SupplierMappingService $mappings): void
    {
        if (config('services.supplier.driver') !== TopixService::SUPPLIER) {
            $this->command->error('SUPPLIER_DRIVER is not topix, so nobody could deliver these packages.');

            return;
        }

        foreach ([...array_flip(TopixCatalog::GAMES), TopixCatalog::GIFT_CARDS => Game::ROBLOX] as $code => $slug) {
            // Robux Send belongs to ROBLOX_SUPPLIER_DRIVER then, so this seeder must not add packages with Topix prices
            // for it, nor put switched-off ones back on sale.
            if ($code === TopixCatalog::GAMES[Game::ROBLOX] && ! $this->topixDeliversRobux()) {
                $this->command->info("{$code}: Roblox Robux come from ROBLOX_SUPPLIER_DRIVER, so they are left as they are.");

                continue;
            }

            try {
                $prices = $topix->getDenominations($code);
            } catch (SupplierException $e) {
                $this->command->error("{$code}: {$e->getMessage()}");

                continue;
            }

            $result = $this->seedGame(Game::where('slug', $slug)->firstOrFail(), $code, $prices);
            $this->command->info(sprintf(
                '%s: %d offered, %d new packages, %d active, %d others switched off',
                $code,
                count($prices),
                $result['created'],
                $result['active'],
                $result['switched_off'],
            ));
        }

        $mappings->syncAll();
    }

    private function topixDeliversRobux(): bool
    {
        $driver = (string) config('services.roblox.supplier_driver');

        return $driver === '' || $driver === TopixService::SUPPLIER;
    }

    /**
     * @param  array<int|string, mixed>  $prices
     * @return array{created: int, active: int, switched_off: int} how many packages are new, how many are active, and
     *                                                             how many Topix cannot deliver
     */
    private function seedGame(Game $game, string $code, array $prices): array
    {
        $created = 0;
        $active = 0;
        // Customers see the packages in the order in which they were created.
        ksort($prices, SORT_NATURAL);

        foreach ($prices as $denom => $price) {
            $sku = TopixCatalog::skuOf($code, (string) $denom);

            // The SKU is no product when the name of a gift card does not say how many Robux it has.
            if (! is_numeric($price) || $price <= 0 || ! TopixCatalog::isProduct($sku)) {
                continue;
            }

            $cost = $this->roundUp($price * 100);
            $columns = [
                'name' => $this->nameOf($code, (string) $denom),
                'delivery_type' => $code === TopixCatalog::GIFT_CARDS ? Package::GIFT_CARD : Package::TOP_UP,
                'cost_price' => $this->toDollars($cost),
                'sell_price' => $this->toDollars($this->roundUp($cost * (1 + config('services.supplier.markup_percent') / 100))),
                'badge_note' => in_array($sku, self::FIRST_TOP_UP_SKUS, true) ? self::FIRST_TOP_UP_NOTE : null,
                'is_active' => true,
            ];
            $package = Package::firstOrCreate(['game_id' => $game->id, 'primary_sku' => $sku], $columns);

            if (! $package->is_active && $this->isUntouched($package)) {
                $package->update($columns);
            }

            $created += $package->wasRecentlyCreated ? 1 : 0;
            $active += $package->is_active ? 1 : 0;
        }

        return ['created' => $created, 'active' => $active, 'switched_off' => $this->switchOffOthers($game)];
    }

    /**
     * Gift cards in USD come from our own stock, so they stay. But the codes of the mock driver are invented.
     */
    private function switchOffOthers(Game $game): int
    {
        $hasStock = config('services.roblox.pin_driver') === 'stock';
        $others = $game->packages()->where('is_active', true)->get()->reject(
            fn (Package $package): bool => TopixCatalog::isProduct($package->primary_sku) || ($package->isGiftCard() && $hasStock),
        );

        return $game->packages()->whereKey($others->modelKeys())->update(['is_active' => false]);
    }

    /**
     * An admin who switches a package off also changes `updated_at`. That package has to stay off.
     */
    private function isUntouched(Package $package): bool
    {
        return $package->updated_at->equalTo($package->created_at);
    }

    private function nameOf(string $code, string $denom): string
    {
        return match (true) {
            $code === TopixCatalog::GIFT_CARDS => "{$denom} Gift Card",
            ! ctype_digit($denom) => $denom,
            $code === TopixCatalog::GAMES[Game::ROBLOX] => "{$denom} Robux",
            default => "{$denom} Diamonds",
        };
    }

    /**
     * 1.11 * 100 is 111.00000000000001 for a computer. Without round(), that would become 112 cents.
     */
    private function roundUp(float $cents): int
    {
        return (int) ceil(round($cents, 4));
    }

    private function toDollars(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
