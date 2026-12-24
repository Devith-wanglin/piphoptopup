<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Interfaces\GameLookupInterface;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;

/**
 * Finds the name of a Mobile Legends or Free Fire player at Topix. Topix does not say from which region an account is.
 * Roblox has a driver of its own, because Roblox itself knows more about its accounts.
 */
class TopixLookupDriver implements GameLookupInterface
{
    public function __construct(private readonly TopixService $topix) {}

    public function lookup(string $gameSlug, array $input): array
    {
        $player = $this->topix->validatePlayer(
            TopixCatalog::GAMES[$gameSlug],
            $input['user_id'] ?? $input['uid'],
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
            },
        ];
    }
}
