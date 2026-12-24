<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Exceptions\AccountNotEligibleException;
use App\Interfaces\GameLookupInterface;

/**
 * Deterministic stand-in for development. It accepts any well-formed username, except one starting with "000", which is
 * treated as an unknown account, and one starting with "banned".
 */
class MockRobloxDriver implements GameLookupInterface
{
    public function lookup(string $gameSlug, array $input): array
    {
        $username = $input['username'];

        if (str_starts_with($username, '000')) {
            return ['valid' => false];
        }
        if (str_starts_with(strtolower($username), 'banned')) {
            throw AccountNotEligibleException::banned();
        }

        return [
            'valid' => true,
            'user_id' => crc32(strtolower($username)),
            'username' => $username,
            'display_name' => $username,
            'has_verified_badge' => false,
            'avatar_url' => null,
            'created_at' => '2020-01-01T00:00:00Z',
        ];
    }
}
