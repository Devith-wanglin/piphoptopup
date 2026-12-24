<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Exceptions\AccountNotEligibleException;
use App\Exceptions\InvalidPlayerException;
use App\Exceptions\LookupUnavailableException;
use App\Interfaces\GameLookupInterface;
use App\Models\Game;
use App\Services\Games\Lookup\MockRobloxDriver;
use App\Services\Games\Lookup\RobloxLookupDriver;
use App\Services\Games\Lookup\TopixRobloxLookupDriver;
use Carbon\CarbonImmutable;

/**
 * Only Robux need this check, because they go to the account with this username. A gift card works for every account.
 */
class RobloxService
{
    /**
     * 3 to 20 letters and digits. One underscore is allowed, but not at the start or the end.
     */
    public const string USERNAME_RULE = 'regex:/^(?=.{3,20}$)[A-Za-z0-9]+(_[A-Za-z0-9]+)?$/D';

    /**
     * @var array<string, class-string<GameLookupInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockRobloxDriver::class,
        'roblox' => RobloxLookupDriver::class,
        'topix' => TopixRobloxLookupDriver::class,
    ];

    public function __construct(private readonly PlayerLookupService $lookup) {}

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPlayerException
     * @throws AccountNotEligibleException
     * @throws LookupUnavailableException
     */
    public function lookupPlayer(string $username): array
    {
        $player = $this->lookup->find(Game::ROBLOX, self::DRIVERS, ['username' => $username])
            ?? throw new InvalidPlayerException('Roblox username not found');
        $createdAt = CarbonImmutable::parse($player['created_at']);

        return [
            ...$player,
            'created_at' => $createdAt->toIso8601ZuluString(),
            'account_age_days' => (int) $createdAt->diffInDays(now()),
            'account_age_years' => (int) $createdAt->diffInYears(now()),
        ];
    }
}
