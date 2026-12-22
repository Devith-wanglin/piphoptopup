<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Interfaces\GameLookupInterface;

/**
 * Deterministic stand-in until supplier credentials exist. It accepts any well-formed ID,
 * except a user_id starting with "000", which is treated as an unknown player.
 */
class MockMlbbLookupDriver implements GameLookupInterface
{
    public function lookup(string $gameSlug, array $input): array
    {
        if (str_starts_with($input['user_id'], '000')) {
            return ['valid' => false];
        }

        return [
            'valid' => true,
            'ign' => 'Player'.substr($input['user_id'], -4),
            'user_id' => $input['user_id'],
            'zone_id' => $input['zone_id'],
            'region' => 'KH',
        ];
    }
}
