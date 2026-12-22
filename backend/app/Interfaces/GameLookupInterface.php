<?php

declare(strict_types=1);

namespace App\Interfaces;

interface GameLookupInterface
{
    /**
     * Look up a player. Returns ['valid' => false] when the player does not exist.
     * Any exception thrown means that the lookup itself is unavailable.
     *
     * @param  array<string, string>  $input
     * @return array<string, mixed>
     */
    public function lookup(string $gameSlug, array $input): array;
}
