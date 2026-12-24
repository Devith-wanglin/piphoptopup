<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Interfaces\GameLookupInterface;

/**
 * Deterministic stand-in for development. It accepts any well-formed username,
 * except one starting with "000", which is treated as an unknown account.
 */
class MockRobloxDriver implements GameLookupInterface
{
    public function lookup(string $gameSlug, array $input): array
    {
        if (str_starts_with($input['username'], '000')) {
            return ['valid' => false];
        }

        return ['valid' => true, 'username' => $input['username'], 'display_name' => $input['username']];
    }
}
