<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The ways in which Limblox sends Robux. The value is the name of the route and of its stock at Limblox. The SKU of a
 * package names the route and the amount, such as `robux_gamepass:100`.
 */
enum RobuxRoute: string
{
    /**
     * 5 to 60 seconds. The account must have passed the age check of Roblox.
     */
    case Instant = 'instant_transfer';

    /**
     * A few minutes, but only for somebody who has been in the group of a seller for 3 to 14 days.
     */
    case Group = 'group_payout';

    /**
     * A seller buys a gamepass of the customer. Roblox holds these Robux back for 5 to 7 days.
     */
    case Gamepass = 'gamepass';

    public static function ofSku(string $sku): ?self
    {
        return array_find(self::cases(), fn (self $route): bool => str_starts_with($sku, $route->skuPrefix()));
    }

    /**
     * @return int|null null when the SKU does not name an amount
     */
    public static function robuxIn(string $sku): ?int
    {
        $amount = explode(':', $sku, 2)[1] ?? '';

        return ctype_digit($amount) && (int) $amount > 0 ? (int) $amount : null;
    }

    /**
     * Whether the route can send the amount of this SKU at all. Limblox refuses smaller orders.
     */
    public function allows(string $sku): bool
    {
        return (self::robuxIn($sku) ?? 0) >= $this->minRobux();
    }

    /**
     * Roblox keeps 30 % of the price of a gamepass, so this is the lowest price that leaves the customer the full amount.
     */
    public static function gamepassPrice(int $robux): int
    {
        return intdiv($robux * 10 + 6, 7);
    }

    public function skuOf(int $robux): string
    {
        return $this->skuPrefix().$robux;
    }

    public function label(): string
    {
        return match ($this) {
            self::Instant => 'Instant Transfer',
            self::Group => 'Group Payout',
            self::Gamepass => 'Gamepass',
        };
    }

    /**
     * The name in `allowedRoutes` of an order at Limblox.
     */
    public function orderName(): string
    {
        return match ($this) {
            self::Instant => 'instant',
            self::Group => 'group',
            self::Gamepass => 'gamepass',
        };
    }

    public function minRobux(): int
    {
        return match ($this) {
            self::Instant => 10,
            self::Group => 100,
            self::Gamepass => 25,
        };
    }

    private function skuPrefix(): string
    {
        return match ($this) {
            // The name of this product at Topix, which can deliver it too.
            self::Instant => 'robux_viaid:',
            self::Group => 'robux_group:',
            self::Gamepass => 'robux_gamepass:',
        };
    }
}
