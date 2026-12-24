<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Interfaces\GameLookupInterface;
use RuntimeException;

/**
 * The Nexus has no player lookup. Its documentation says: "The API cannot check a player ID before you order; there is
 * no validation endpoint today." So every lookup answers 503 while MLBB_LOOKUP_DRIVER is `nexus`, and no customer can
 * order. When they add such an endpoint, call it here.
 */
class TheNexusLookupDriver implements GameLookupInterface
{
    public function lookup(string $gameSlug, array $input): array
    {
        throw new RuntimeException('The Nexus has no player lookup. Set MLBB_LOOKUP_DRIVER to another driver.');
    }
}
