<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Interfaces\GameLookupInterface;
use App\Models\Game;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;

/**
 * Finds the name of a player at Topix, for all three games. Topix does not say from which region an account is.
 */
class TopixLookupDriver implements GameLookupInterface
{
    public function __construct(private readonly TopixService $topix) {}

    public function lookup(string $gameSlug, array $input): array
    {
        $player = $this->topix->validatePlayer(
            TopixCatalog::GAMES[$gameSlug],
            $input['user_id'] ?? $input['uid'] ?? $input['username'],
            $input['zone_id'] ?? null,
        );

        if (! $player['valid']) {
            return ['valid' => false];
        }

        return [
            'valid' => true,
            ...$input,
            ...match ($gameSlug) {
                'mlbb' => ['ign' => $player['username'], 'region' => null],
                'freefire' => ['nickname' => $player['username'], 'server' => 'freefire', 'region' => null],
                Game::ROBLOX => ['display_name' => $player['username']],
            },
        ];
    }
}
