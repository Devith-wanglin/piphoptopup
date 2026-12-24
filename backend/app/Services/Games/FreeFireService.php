<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Exceptions\InvalidPlayerException;
use App\Exceptions\LookupUnavailableException;
use App\Interfaces\GameLookupInterface;
use App\Services\Games\Lookup\MockFreeFireDriver;
use App\Services\Games\Lookup\TopixLookupDriver;

class FreeFireService
{
    private const string GAME_SLUG = 'freefire';

    /**
     * @var array<string, class-string<GameLookupInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockFreeFireDriver::class,
        'topix' => TopixLookupDriver::class,
    ];

    public function __construct(private readonly PlayerLookupService $lookup) {}

    /**
     * Free Fire and Free Fire MAX share their UIDs, so one lookup covers both.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPlayerException
     * @throws LookupUnavailableException
     */
    public function lookupPlayer(string $uid): array
    {
        return $this->lookup->find(self::GAME_SLUG, self::DRIVERS, ['uid' => $uid])
            ?? throw new InvalidPlayerException('Player UID not found');
    }
}
