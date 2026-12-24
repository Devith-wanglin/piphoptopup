<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Exceptions\InvalidPlayerException;
use App\Exceptions\LookupUnavailableException;
use App\Interfaces\GameLookupInterface;
use App\Models\Game;
use App\Services\Games\Lookup\MockRobloxDriver;
use App\Services\Games\Lookup\TopixLookupDriver;

/**
 * Only Robux need this check, because they go to the account with this username. A gift card works for every account.
 */
class RobloxService
{
    /**
     * @var array<string, class-string<GameLookupInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockRobloxDriver::class,
        'topix' => TopixLookupDriver::class,
    ];

    public function __construct(private readonly PlayerLookupService $lookup) {}

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPlayerException
     * @throws LookupUnavailableException
     */
    public function lookupPlayer(string $username): array
    {
        return $this->lookup->find(Game::ROBLOX, self::DRIVERS, ['username' => $username])
            ?? throw new InvalidPlayerException('Roblox username not found');
    }
}
