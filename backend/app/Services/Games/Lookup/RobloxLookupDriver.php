<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Exceptions\AccountNotEligibleException;
use App\Interfaces\GameLookupInterface;
use App\Services\Games\RobloxProfileService;
use Illuminate\Support\Arr;

/**
 * Finds a Roblox account at Roblox itself. Nobody asks the supplier, so use TopixRobloxLookupDriver for real orders.
 */
class RobloxLookupDriver implements GameLookupInterface
{
    public function __construct(private readonly RobloxProfileService $profiles) {}

    public function lookup(string $gameSlug, array $input): array
    {
        $profile = $this->profiles->find($input['username']);

        if ($profile === null) {
            return ['valid' => false];
        }
        if ($profile['is_banned']) {
            throw AccountNotEligibleException::banned();
        }

        return ['valid' => true, ...Arr::except($profile, 'is_banned')];
    }
}
