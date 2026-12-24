<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Models\Game;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GameService
{
    /**
     * List active games with only the fields exposed to guests. `delivery_types` says how their active packages are
     * delivered, because a customer who gets a code needs other instructions than one who gets a top-up.
     *
     * @return list<array{slug: string, name: string, input_type: string, region_notice: string|null, is_active: bool, delivery_types: list<string>}>
     */
    public function listActive(): array
    {
        return Game::query()
            ->where('is_active', true)
            ->with(['packages' => fn (HasMany $packages): HasMany => $packages
                ->where('is_active', true)
                ->select(['game_id', 'delivery_type'])
                ->distinct()
                ->orderBy('delivery_type')])
            ->orderBy('id')
            ->get()
            ->map(fn (Game $game): array => [
                ...$game->only(['slug', 'name', 'input_type', 'region_notice', 'is_active']),
                'delivery_types' => $game->packages->pluck('delivery_type')->all(),
            ])
            ->all();
    }
}
