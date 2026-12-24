<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Exceptions\AccountNotEligibleException;
use App\Interfaces\GameLookupInterface;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;

/**
 * Finds a Roblox account at Roblox itself, and then asks Topix whether it can deliver Robux to that account.
 */
class TopixRobloxLookupDriver implements GameLookupInterface
{
    public function __construct(
        private readonly RobloxLookupDriver $roblox,
        private readonly TopixService $topix,
    ) {}

    public function lookup(string $gameSlug, array $input): array
    {
        $player = $this->roblox->lookup($gameSlug, $input);

        if (! $player['valid']) {
            return $player;
        }

        // The same username as in the order. The customer may have typed a previous one.
        $answer = $this->topix->validatePlayer(TopixCatalog::GAMES[$gameSlug], $player['username']);

        return $answer['valid'] ? $player : throw AccountNotEligibleException::refusedBySupplier();
    }
}
