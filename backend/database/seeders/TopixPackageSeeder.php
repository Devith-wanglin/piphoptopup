<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Exceptions\SupplierException;
use App\Models\Game;
use App\Models\Package;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;
use Illuminate\Database\Seeder;

/**
 * Creates a package for everything that Topix sells for our games. It asks Topix, because the list and the prices change.
 * So it is not part of DatabaseSeeder. Run it with: php artisan db:seed --class=TopixPackageSeeder
 *
 * Robux are on sale at once. New packages of the other games are inactive until an admin has checked the name and the
 * price. Packages that exist already stay as they are, so running this again only adds what is new. The only exception
 * are Robux packages of an older version, which created them inactive.
 */
class TopixPackageSeeder extends Seeder
{
    private const string FIRST_TOP_UP_NOTE = 'First top-up bonus';

    /**
     * The diamonds of these packages are more on the first top-up of an account.
     */
    private const array FIRST_TOP_UP_SKUS = ['mlbb:55', 'mlbb:165', 'mlbb:275', 'mlbb:565'];

    public function run(TopixService $topix): void
    {
        foreach (TopixCatalog::GAMES as $slug => $code) {
            try {
                $prices = $topix->getDenominations($code);
            } catch (SupplierException $e) {
                $this->command->error("{$code}: {$e->getMessage()}");

                continue;
            }

            $result = $this->seedGame(Game::where('slug', $slug)->firstOrFail(), $code, $prices);
            $this->command->info(sprintf(
                '%s: %d offered, %d new packages, %d active',
                $code,
                count($prices),
                $result['created'],
                $result['active'],
            ));
        }
    }

    /**
     * @param  array<int|string, mixed>  $prices
     * @return array{created: int, active: int} how many packages are new, and how many are active
     */
    private function seedGame(Game $game, string $code, array $prices): array
    {
        $created = 0;
        $active = 0;
        // Customers see the packages in the order in which they were created.
        ksort($prices, SORT_NATURAL);

        foreach ($prices as $denom => $price) {
            if (! is_numeric($price) || $price <= 0) {
                continue;
            }

            $sku = "{$code}:{$denom}";
            $isRobux = TopixCatalog::isRobux($sku);
            $cost = $this->roundUp($price * 100);
            $package = Package::firstOrCreate(['game_id' => $game->id, 'primary_sku' => $sku], [
                'name' => $this->nameOf($game, (string) $denom),
                'delivery_type' => Package::TOP_UP,
                'cost_price' => $this->toDollars($cost),
                'sell_price' => $this->toDollars($this->roundUp($cost * (1 + config('services.supplier.markup_percent') / 100))),
                'badge_note' => in_array($sku, self::FIRST_TOP_UP_SKUS, true) ? self::FIRST_TOP_UP_NOTE : null,
                'is_active' => $isRobux,
            ]);

            if ($isRobux && $this->isUntouched($package)) {
                $package->update(['is_active' => true]);
            }

            $created += $package->wasRecentlyCreated ? 1 : 0;
            $active += $package->is_active ? 1 : 0;
        }

        return ['created' => $created, 'active' => $active];
    }

    /**
     * An admin who switches a package off also changes `updated_at`. That package has to stay off.
     */
    private function isUntouched(Package $package): bool
    {
        return $package->updated_at->equalTo($package->created_at);
    }

    private function nameOf(Game $game, string $denom): string
    {
        if (! ctype_digit($denom)) {
            return $denom;
        }

        return $game->slug === Game::ROBLOX ? "{$denom} Robux" : "{$denom} Diamonds";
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
