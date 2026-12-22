<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Models\Game;

class GameService
{
    /**
     * List active games with only the fields exposed to guests.
     *
     * @return list<array{slug: string, name: string, input_type: string, region_notice: string|null, is_active: bool}>
     */
    public function listActive(): array
    {
        return Game::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['slug', 'name', 'input_type', 'region_notice', 'is_active'])
            ->toArray();
    }
}
