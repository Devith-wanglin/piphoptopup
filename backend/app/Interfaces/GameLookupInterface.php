<?php

declare(strict_types=1);

namespace App\Interfaces;

use App\Exceptions\AccountNotEligibleException;

interface GameLookupInterface
{
    /**
     * Look up a player. Returns ['valid' => false] when the player does not exist.
     * Any other exception thrown means that the lookup itself is unavailable.
     *
     * @param  array<string, string>  $input
     * @return array<string, mixed>
     *
     * @throws AccountNotEligibleException when the player exists, but must not buy
     */
    public function lookup(string $gameSlug, array $input): array;
}
