<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Models\Game;
use App\Models\Package;
use App\Services\Suppliers\TopixCatalog;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GameService
{
    /**
     * List active games with only the fields exposed to guests. `delivery_types` says how their active packages are
     * delivered, because a customer who gets a code needs other instructions than one who gets a top-up. Only Roblox has
     * `robux_send`.
     *
     * @return list<array{slug: string, name: string, input_type: string, region_notice: string|null, is_active: bool, delivery_types: list<string>, robux_send?: array{in_stock: bool, group_url: string|null}}>
     */
    public function listActive(): array
    {
        return Game::query()
            ->where('is_active', true)
            ->with(['packages' => fn (HasMany $packages): HasMany => $packages
                ->where('is_active', true)
                ->select(['game_id', 'delivery_type', 'primary_sku'])
                ->orderBy('delivery_type')])
            ->orderBy('id')
            ->get()
            ->map(fn (Game $game): array => [
                ...$game->only(['slug', 'name', 'input_type', 'region_notice', 'is_active']),
                'delivery_types' => $game->packages->pluck('delivery_type')->unique()->values()->all(),
                ...($game->slug === Game::ROBLOX ? ['robux_send' => $this->robuxSend($game)] : []),
            ])
            ->all();
    }

    /**
     * Whether customers can buy Robux now, and where they read when they are back.
     *
     * @return array{in_stock: bool, group_url: string|null}
     */
    private function robuxSend(Game $roblox): array
    {
        $isOffered = $roblox->packages->contains(fn (Package $package): bool => TopixCatalog::isRobux($package->primary_sku));

        return [
            'in_stock' => $isOffered && ! $roblox->robux_paused,
            'group_url' => config('services.roblox.stock_group_url') ?: null,
        ];
    }
}
