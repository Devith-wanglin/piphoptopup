<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\RobuxRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RobuxRouteTest extends TestCase
{
    public function test_the_sku_names_the_route_and_the_amount(): void
    {
        foreach (RobuxRoute::cases() as $route) {
            $sku = $route->skuOf(1700);

            $this->assertSame([$route, 1700], [RobuxRoute::ofSku($sku), RobuxRoute::robuxIn($sku)]);
        }

        // The Robux that were on sale before there were other routes.
        $this->assertSame('robux_viaid:100', RobuxRoute::Instant->skuOf(100));

        foreach (['RBX-PIN-10', 'RBX-PIN-1000 Robux', 'mlbb:86', 'robux_viaid', 'robux'] as $sku) {
            $this->assertNull(RobuxRoute::ofSku($sku), $sku);
        }
        foreach (['robux_viaid:', 'robux_viaid:0', 'robux_viaid:-5', 'robux_viaid:1.5', 'robux_viaid:many', 'RBX-PIN-10'] as $sku) {
            $this->assertNull(RobuxRoute::robuxIn($sku), $sku);
        }
    }

    /**
     * The first four are real quotes of Limblox (30 December 2026).
     */
    #[DataProvider('gamepassPrices')]
    public function test_the_price_of_a_gamepass_leaves_the_full_amount_after_the_fee(int $robux, int $price): void
    {
        $this->assertSame($price, RobuxRoute::gamepassPrice($robux));
        $this->assertGreaterThanOrEqual($robux, intdiv($price * 7, 10));
        $this->assertLessThan($robux, intdiv(($price - 1) * 7, 10));
    }

    /**
     * @return list<array{int, int}>
     */
    public static function gamepassPrices(): array
    {
        return [[25, 36], [100, 143], [1000, 1429], [1700, 2429], [70, 100], [7, 10], [5000, 7143]];
    }
}
