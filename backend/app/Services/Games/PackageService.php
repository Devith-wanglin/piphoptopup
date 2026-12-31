<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Enums\PaymentMethod;
use App\Enums\RobuxRoute;
use App\Exceptions\GameNotFoundException;
use App\Models\Game;
use App\Models\Package;
use App\Services\Payment\BakongService;
use App\Services\Payment\ExchangeRateService;
use App\Services\Roblox\RobuxFallbackService;
use App\Services\Roblox\RobuxRouteService;
use App\Services\Supplier\SmileOneService;
use App\Services\Suppliers\GameCoreCatalog;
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
        private readonly RobuxRouteService $routes,
        private readonly RobuxFallbackService $fallback,
        private readonly GameCoreCatalog $gamecore,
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
        $routes = $slug === Game::ROBLOX ? $this->routes->onSale($game, $packages) : [];
        // Without the Robux of a route that is stopped or that cannot send so few.
        $packages = $packages->filter(function (Package $package) use ($routes): bool {
            $route = RobuxRoute::ofSku($package->primary_sku);

            return $route === null || (in_array($route, $routes, true) && $route->allows($package->primary_sku));
        });
        $packages = $packages->except($this->gamecore->undeliverableCards($packages));
        $started = $this->gamecore->started($packages);
        $replaced = $this->fallback->replaced($packages);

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
                'delivery_time' => $this->deliveryTime($package, isset($replaced[$package->id]), isset($started[$package->id])),
                ...(RobuxRoute::ofSku($package->primary_sku) === RobuxRoute::Gamepass
                    ? ['gamepass_price_robux' => RobuxRoute::gamepassPrice(RobuxRoute::robuxIn($package->primary_sku) ?? 0)]
                    : []),
            ])->values()->all(),
            'payment_methods' => array_values(array_filter(PaymentMethod::cases(), $this->payments->isAvailable(...))),
        ];
    }

    /**
     * Topix needs up to 3 minutes. With Topix, Roblox holds Robux back for some days before the player can spend them.
     * With Limblox, it depends on the route. GameCore promises no time.
     */
    private function deliveryTime(Package $package, bool $isReplaced, bool $isStarted): string
    {
        $route = RobuxRoute::ofSku($package->primary_sku);

        return match (true) {
            $route === RobuxRoute::Group, $isReplaced => 'A few minutes',
            $route === RobuxRoute::Gamepass => '5-7 days',
            $route === RobuxRoute::Instant => $this->supplier->supplierNameFor($package) === LimbloxService::SUPPLIER
                ? self::LIMBLOX_ROBUX_DELIVERY_TIME
                : 'Up to 7 days',
            TopixCatalog::isProduct($package->primary_sku), $isStarted => '1-3 minutes',
            default => self::DELIVERY_TIME,
        };
    }
}
