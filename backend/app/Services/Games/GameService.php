<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Enums\RobuxRoute;
use App\Models\Game;
use App\Services\Roblox\RobuxRouteService;
use App\Services\Suppliers\GameCoreCatalog;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GameService
{
    public function __construct(
        private readonly RobuxRouteService $routes,
        private readonly GameCoreCatalog $gamecore,
    ) {}

    /**
     * List active games with only the fields exposed to guests. `delivery_types` says how their active packages are
     * delivered, because a customer who gets a code needs other instructions than one who gets a top-up. Only Roblox has
     * `robux_send`.
     *
     * @return list<array{slug: string, name: string, input_type: string, region_notice: string|null, is_active: bool, delivery_types: list<string>, robux_send?: array{in_stock: bool, routes: list<RobuxRoute>, group_url: string|null}}>
     */
    public function listActive(): array
    {
        return Game::query()
            ->where('is_active', true)
            ->with(['packages' => fn (HasMany $packages): HasMany => $packages
                ->where('is_active', true)
                ->select(['id', 'game_id', 'delivery_type', 'primary_sku', 'backup_sku', 'sell_price'])
                ->orderBy('delivery_type')])
            ->orderBy('id')
            ->get()
            ->map(fn (Game $game): array => [
                ...$game->only(['slug', 'name', 'input_type', 'region_notice', 'is_active']),
                'delivery_types' => $game->packages->except($this->gamecore->undeliverableCards($game->packages))->pluck('delivery_type')->unique()->values()->all(),
                ...($game->slug === Game::ROBLOX ? ['robux_send' => $this->robuxSend($game)] : []),
            ])
            ->all();
    }

    /**
     * By which routes customers can buy Robux now, and where they read when they are back.
     *
     * @return array{in_stock: bool, routes: list<RobuxRoute>, group_url: string|null}
     */
    private function robuxSend(Game $roblox): array
    {
        $routes = $this->routes->onSale($roblox, $roblox->packages);

        return [
            // For a page that was opened before there were other routes.
            'in_stock' => in_array(RobuxRoute::Instant, $routes, true),
            'routes' => $routes,
            'group_url' => config('services.roblox.stock_group_url') ?: null,
        ];
    }
}
