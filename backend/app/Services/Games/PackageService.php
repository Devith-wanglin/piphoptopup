<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Enums\PaymentMethod;
use App\Exceptions\GameNotFoundException;
use App\Models\Game;
use App\Models\Package;
use App\Services\Payment\BakongService;
use App\Services\Payment\ExchangeRateService;
use App\Services\Supplier\SmileOneService;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixCatalog;

class PackageService
{
    private const string DELIVERY_TIME = '1-5 seconds';

    /**
     * Instant Transfer of Limblox arrives in 5 to 60 seconds.
     */
    private const string LIMBLOX_ROBUX_DELIVERY_TIME = '5-60 seconds';

    public function __construct(
        private readonly ExchangeRateService $exchangeRate,
        private readonly SmileOneService $supplier,
        private readonly BakongService $payments,
    ) {}

    /**
     * List active packages of an active game with only the fields exposed to guests.
     *
     * @return array{game: array<string, mixed>, packages: list<array<string, mixed>>, payment_methods: list<PaymentMethod>}
     */
    public function listForGame(string $slug): array
    {
        $game = Game::query()->where('slug', $slug)->where('is_active', true)->first()
            ?? throw new GameNotFoundException;

        $packages = $game->packages()->where('is_active', true)->orderBy('id')->get()
            ->each(fn (Package $package) => $package->setRelation('game', $game));

        return [
            'game' => $game->only(['slug', 'name', 'input_type', 'region_notice']),
            'packages' => $packages->map(fn (Package $package): array => [
                'id' => $package->id,
                'name' => $package->name,
                'sku' => $package->primary_sku,
                'sell_price_usd' => $package->sell_price,
                'sell_price_khr' => $this->exchangeRate->usdToKhr($package->sell_price),
                'badge_note' => $package->badge_note,
                'delivery_type' => $package->delivery_type,
                'delivery_time' => $this->deliveryTime($package),
            ])->values()->all(),
            'payment_methods' => array_values(array_filter(PaymentMethod::cases(), $this->payments->isAvailable(...))),
        ];
    }

    /**
     * Topix needs up to 3 minutes. With Topix, Roblox holds Robux back for some days before the player can spend them.
     * With Limblox, Instant Transfer arrives in seconds, ready to spend.
     */
    private function deliveryTime(Package $package): string
    {
        return match (true) {
            TopixCatalog::isRobux($package->primary_sku) => $this->supplier->supplierNameFor($package) === LimbloxService::SUPPLIER
                ? self::LIMBLOX_ROBUX_DELIVERY_TIME
                : 'Up to 7 days',
            TopixCatalog::isProduct($package->primary_sku) => '1-3 minutes',
            default => self::DELIVERY_TIME,
        };
    }
}
