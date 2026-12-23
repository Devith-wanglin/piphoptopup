<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Interfaces\GameLookupInterface;

/**
 * Deterministic stand-in until supplier credentials exist. It accepts any well-formed UID,
 * except one starting with "000", which is treated as an unknown player.
 */
class MockFreeFireDriver implements GameLookupInterface
{
    public function lookup(string $gameSlug, array $input): array
    {
        if (str_starts_with($input['uid'], '000')) {
            return ['valid' => false];
        }

        return [
            'valid' => true,
            'nickname' => 'FFPlayer'.substr($input['uid'], -4),
            'uid' => $input['uid'],
            'server' => 'freefire',
            'region' => 'KH',
        ];
    }
}
