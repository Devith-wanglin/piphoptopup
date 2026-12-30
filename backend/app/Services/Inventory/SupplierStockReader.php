<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Exceptions\SupplierException;
use App\Models\SupplierProduct;
use App\Services\Supplier\SupplierClient;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;
use App\Support\ServiceMode;

/**
 * Asks a supplier about its stock. One read() is one request of at most 10 seconds, because the only queue worker also
 * delivers the paid orders.
 */
class SupplierStockReader
{
    public function __construct(
        private readonly SupplierClient $client,
        private readonly TopixService $topix,
        private readonly LimbloxService $limblox,
    ) {}

    /**
     * What has to be asked for one after the other.
     *
     * @return list<string> the codes of the games at Topix, or the pool of LimbLox
     */
    public static function scopesOf(string $supplier): array
    {
        return match ($supplier) {
            TopixService::SUPPLIER => [...array_values(TopixCatalog::GAMES), TopixCatalog::GIFT_CARDS],
            LimbloxService::SUPPLIER => [LimbloxService::INSTANT_POOL],
        };
    }

    public function isConfigured(string $supplier): bool
    {
        return ServiceMode::isMock() || filled(config("services.{$supplier}.api_key"));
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
     * @return array{total_robux: int, min_order_robux: int, max_order_robux: int, lowest_rate_usd_per_1k: string|null, as_of: string}
     *
     * @throws SupplierException
     */
    public function pool(): array
    {
        return ServiceMode::isMock() ? $this->inventedPool() : $this->limblox->instantStock();
    }

    /**
     * @throws SupplierException
     */
    public function groupStock(): int
    {
        return ServiceMode::isMock() ? 120_000 : $this->limblox->groupStock();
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
     * A pool that goes up and down between 0 and 14,000 Robux within two hours, so that every status can be seen.
     *
     * @return array{total_robux: int, min_order_robux: int, max_order_robux: int, lowest_rate_usd_per_1k: string|null, as_of: string}
     */
    private function inventedPool(): array
    {
        $total = (int) max(0, 6500 + 7500 * sin(now()->timestamp / 7200 * 2 * M_PI));

        return [
            'total_robux' => $total,
            'min_order_robux' => 10,
            'max_order_robux' => min($total, 5000),
            'lowest_rate_usd_per_1k' => $total > 0 ? '5.80' : null,
            'as_of' => now()->toIso8601ZuluString(),
        ];
    }
}
