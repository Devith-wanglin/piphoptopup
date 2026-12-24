<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Exceptions\InvalidPlayerException;
use App\Exceptions\LookupUnavailableException;
use App\Interfaces\GameLookupInterface;
use App\Services\Games\Lookup\MockMlbbLookupDriver;
use App\Services\Games\Lookup\SmileOneMlbbLookupDriver;
use App\Services\Games\Lookup\TheNexusLookupDriver;
use App\Services\Games\Lookup\TopixLookupDriver;

class MlbbService
{
    private const string GAME_SLUG = 'mlbb';

    /**
     * @var array<string, class-string<GameLookupInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockMlbbLookupDriver::class,
        'smileone' => SmileOneMlbbLookupDriver::class,
        'nexus' => TheNexusLookupDriver::class,
        'topix' => TopixLookupDriver::class,
    ];

    public function __construct(private readonly PlayerLookupService $lookup) {}

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPlayerException
     * @throws LookupUnavailableException
     */
    public function lookupPlayer(string $userId, string $zoneId): array
    {
        return $this->lookup->find(self::GAME_SLUG, self::DRIVERS, ['user_id' => $userId, 'zone_id' => $zoneId])
            ?? throw new InvalidPlayerException('Player ID or Zone ID not found');
    }
}
