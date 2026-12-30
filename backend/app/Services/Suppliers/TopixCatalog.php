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
 *
 * A Roblox gift card is `RBX-PIN-1000 Robux`. With only a number, such as `RBX-PIN-10`, it is a card in USD from our own
 * stock, which Topix does not sell.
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
     * Roblox gift cards have a code of their own at Topix, because they are not top-ups.
     */
    public const string GIFT_CARDS = 'roblox';

    private const string GIFT_CARD_PREFIX = 'RBX-PIN-';

    /**
     * Topix changes prices three times a day, so nobody pays an old price for long.
     */
    private const int CACHE_SECONDS = 600;

    private const int BALANCE_CACHE_SECONDS = 60;

    public function __construct(private readonly TopixService $topix) {}

    /**
     * @param  string  $code  one of GAMES, or GIFT_CARDS
     */
    public static function skuOf(string $code, string $denom): string
    {
        return $code === self::GIFT_CARDS ? self::GIFT_CARD_PREFIX.$denom : "{$code}:{$denom}";
    }

    public static function isProduct(string $sku): bool
    {
        return self::isGiftCard($sku) || in_array(strstr($sku, ':', before_needle: true), self::GAMES, true);
    }

    public static function isGiftCard(string $sku): bool
    {
        return preg_match('/^'.self::GIFT_CARD_PREFIX.'\d+ Robux$/D', $sku) === 1;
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
        if ($package->isGiftCard() && self::isGiftCard($package->primary_sku)) {
            return ['game' => self::GIFT_CARDS, 'denom' => substr($package->primary_sku, strlen(self::GIFT_CARD_PREFIX))];
        }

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
     * @param  bool  $isFresh  asks Topix also when the last answer is only seconds old
     *
     * @throws SupplierException
     */
    public function balance(bool $isFresh = false): float
    {
        if ($isFresh) {
            Cache::forget('topix.balance');
        }

        // Redis gives a number back as text.
        return (float) Cache::remember(
            'topix.balance',
            self::BALANCE_CACHE_SECONDS,
            fn (): float => (float) $this->topix->getBalance()['balance'],
        );
    }
}
