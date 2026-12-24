<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Models\Game;
use App\Models\Package;
use Illuminate\Support\Facades\Cache;

/**
 * What Topix sells for our games. The primary SKU of a package names the game and the denomination there, exactly as
 * Topix writes them: `mlbb:86`, `mlbb:Weekly Elite Pack`, `freefire_sg:100`, `robux_viaid:100`.
 */
class TopixCatalog
{
    /**
     * The code of each of our games at Topix.
     */
    public const array GAMES = [
        'mlbb' => 'mlbb',
        'freefire' => 'freefire_sg',
        Game::ROBLOX => 'robux_viaid',
    ];

    /**
     * Topix changes prices three times a day, so nobody pays an old price for long.
     */
    private const int CACHE_SECONDS = 600;

    private const int BALANCE_CACHE_SECONDS = 60;

    public function __construct(private readonly TopixService $topix) {}

    public static function isProduct(string $sku): bool
    {
        return in_array(strstr($sku, ':', before_needle: true), self::GAMES, true);
    }

    /**
     * Robux go to the account of the player, and all other Roblox packages are gift cards.
     */
    public static function isRobux(string $sku): bool
    {
        return str_starts_with($sku, self::GAMES[Game::ROBLOX].':');
    }

    /**
     * @return array{game: string, denom: string}
     *
     * @throws PermanentSupplierException
     */
    public function productOf(Package $package): array
    {
        $game = self::GAMES[$package->game->slug];
        [$prefix, $denom] = [...explode(':', $package->primary_sku, 2), ''];

        if ($prefix !== $game || $denom === '') {
            throw new PermanentSupplierException(
                "UNKNOWN: the SKU {$package->primary_sku} is not a product of Topix, such as {$game}:100.",
            );
        }

        return ['game' => $game, 'denom' => $denom];
    }

    /**
     * The price in USD, or null when Topix does not sell this denomination.
     *
     * @throws SupplierException
     */
    public function priceOf(string $game, string $denom): ?float
    {
        $prices = Cache::remember(
            "topix.denominations.{$game}",
            self::CACHE_SECONDS,
            fn (): array => $this->topix->getDenominations($game),
        );
        $price = $prices[$denom] ?? null;

        return is_numeric($price) ? (float) $price : null;
    }

    /**
     * @return list<string> what Topix must know about a player of this game
     *
     * @throws SupplierException
     */
    public function fieldsOf(string $game): array
    {
        return Cache::remember(
            "topix.fields.{$game}",
            self::CACHE_SECONDS,
            fn (): array => $this->topix->getGameFields($game)['info']['fields'],
        );
    }

    /**
     * @throws SupplierException
     */
    public function balance(): float
    {
        return Cache::remember(
            'topix.balance',
            self::BALANCE_CACHE_SECONDS,
            fn (): float => (float) $this->topix->getBalance()['balance'],
        );
    }
}
