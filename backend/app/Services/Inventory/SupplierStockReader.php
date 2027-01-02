<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\RobuxRoute;
use App\Exceptions\SupplierException;
use App\Models\SupplierProduct;
use App\Services\Supplier\SupplierClient;
use App\Services\Suppliers\GameCoreCatalog;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;
use App\Support\ServiceMode;
use Illuminate\Support\Facades\Cache;

/**
 * Asks a supplier about its stock. One read() is one request of at most 10 seconds, because the only queue worker also
 * delivers the paid orders.
 */
class SupplierStockReader
{
    /**
     * While this key is in the cache, the mock of LimbLox has no Robux for Instant Transfer, see MockFallbackCommand.
     */
    public const string MOCK_SOLD_OUT = 'mock.limblox.sold_out';

    public function __construct(
        private readonly SupplierClient $client,
        private readonly TopixService $topix,
        private readonly LimbloxService $limblox,
        private readonly TopixCatalog $catalog,
        private readonly GameCoreService $gamecore,
    ) {}

    /**
     * What has to be asked for one after the other.
     *
     * @return list<string> the codes of the games at Topix, the routes of LimbLox, or the categories at Nexus
     */
    public static function scopesOf(string $supplier): array
    {
        return match ($supplier) {
            TopixService::SUPPLIER => [...array_values(TopixCatalog::GAMES), TopixCatalog::GIFT_CARDS],
            LimbloxService::SUPPLIER => array_column(RobuxRoute::cases(), 'value'),
            GameCoreService::SUPPLIER => array_values(GameCoreCatalog::CATEGORIES),
        };
    }

    public function isConfigured(string $supplier): bool
    {
        return $supplier === GameCoreService::SUPPLIER
            ? GameCoreService::isEnabled()
            : ServiceMode::isMock() || filled(config("services.{$supplier}.api_key"));
    }

    /**
     * Why the supplier must not be asked now. Null when nothing speaks against it.
     */
    public function obstacle(string $supplier): ?string
    {
        return match (true) {
            ! $this->isConfigured($supplier) => 'not_configured',
            $this->client->secondsToWait($supplier) > 0 => 'supplier_asked_to_wait',
            $supplier === TopixService::SUPPLIER
                && $this->topix->remainingQuestions() <= config('inventory.topix_reserved_questions') => 'rate_budget',
            default => null,
        };
    }

    /**
     * @return array<string, float> the price of every product that Topix lists. An empty list is no answer
     *
     * @throws SupplierException
     */
    public function prices(string $game): array
    {
        $prices = [];

        foreach (ServiceMode::isMock() ? $this->inventedPrices($game) : $this->topix->getDenominations($game) as $denom => $price) {
            // An error that comes with status 200 would look like a list with these products.
            if (is_numeric($price) && $price > 0 && ! in_array($denom, ['code', 'status', 'message', 'error'], true)) {
                $prices["{$game}:{$denom}"] = (float) $price;
            }
        }

        return $prices === [] ? throw new SupplierException("UNKNOWN: topix sent an empty price list for {$game}.") : $prices;
    }

    /**
     * Everything that Nexus sells in one category now. It answers in mock mode too, see MockGameCore.
     *
     * @return array<string, float> the price of every product. An empty list is no answer
     *
     * @throws SupplierException
     */
    public function gameCorePrices(string $category): array
    {
        $prices = [];

        foreach ($this->gamecore->products($category) as $product) {
            $price = GameCoreCatalog::priceOf($product);

            // Orders for a `degraded` product fail more often, and then somebody has to pay the customer back by hand.
            if ($price !== null && is_string($product['id'] ?? null) && ($product['status'] ?? null) !== 'degraded') {
                $prices[$product['id']] = $price;
            }
        }

        return $prices === [] ? throw new SupplierException("UNKNOWN: Nexus sent an empty list for {$category}.") : $prices;
    }

    /**
     * @return array{total_robux: int|null, max_order_robux: int, rate_usd_per_1k: string|null, as_of: string}
     *
     * @throws SupplierException
     */
    public function pool(RobuxRoute $route): array
    {
        return ServiceMode::isMock() ? $this->inventedPool($route) : $this->limblox->stock($route);
    }

    /**
     * @param  list<int>  $amounts
     * @return array<int, int> US cents by amount. An amount that nobody can send now is missing
     *
     * @throws SupplierException
     */
    public function costs(RobuxRoute $route, array $amounts): array
    {
        if (! ServiceMode::isMock()) {
            return $this->limblox->costs($route, $amounts);
        }

        ['max_order_robux' => $max, 'rate_usd_per_1k' => $rate] = $this->inventedPool($route);
        $possible = array_filter($amounts, fn (int $robux): bool => $robux <= $max);

        return array_combine($possible, array_map(fn (int $robux): int => (int) ceil($robux * (float) $rate / 10), $possible));
    }

    /**
     * Our money at the supplier, in USD.
     *
     * @throws SupplierException
     */
    public function balance(string $supplier): float
    {
        return match (true) {
            // MockGameCore answers in mock mode.
            $supplier === GameCoreService::SUPPLIER => $this->gamecore->balance(isFresh: true),
            // Goes up and down like the pool, so that every state can be seen.
            ServiceMode::isMock() => round(max(0, 6 + 7 * $this->wave($supplier === TopixService::SUPPLIER ? 0 : 1800)), 2),
            $supplier === TopixService::SUPPLIER => $this->catalog->balance(isFresh: true),
            default => (float) $this->limblox->balance(isFresh: true)['balanceUsd'],
        };
    }

    /**
     * Mock mode has no way to the internet. So that the admin panel has something to show, Topix lists all of our products.
     *
     * @return array<string, float>
     */
    private function inventedPrices(string $game): array
    {
        return SupplierProduct::whereRelation('supplier', 'code', TopixService::SUPPLIER)
            ->where('product_code', 'like', "{$game}:%")
            ->pluck('product_code')
            ->mapWithKeys(fn (string $code): array => [substr($code, strlen($game) + 1) => 0.8])
            ->all();
    }

    /**
     * The pool of Instant Transfer goes up and down between 0 and 14,000 Robux within two hours, so that every status can be
     * seen, unless MOCK_SOLD_OUT keeps it at 0. The others always have some.
     *
     * @return array{total_robux: int|null, max_order_robux: int, rate_usd_per_1k: string|null, as_of: string}
     */
    private function inventedPool(RobuxRoute $route): array
    {
        $instant = Cache::has(self::MOCK_SOLD_OUT) ? 0 : (int) max(0, 6500 + 7500 * $this->wave());
        [$total, $max, $rate] = match ($route) {
            RobuxRoute::Instant => [$instant, min($instant, 5000), $instant > 0 ? '5.80' : null],
            RobuxRoute::Group => [120_000, 50_000, '6.75'],
            RobuxRoute::Gamepass => [null, 14_000, '8.57'],
        };

        return ['total_robux' => $total, 'max_order_robux' => $max, 'rate_usd_per_1k' => $rate, 'as_of' => now()->toIso8601ZuluString()];
    }

    /**
     * Between -1 and 1 within two hours.
     */
    private function wave(int $delaySeconds = 0): float
    {
        return sin((now()->timestamp + $delaySeconds) / 7200 * 2 * M_PI);
    }
}
