<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Exceptions\InvalidPlayerException;
use App\Exceptions\LookupUnavailableException;
use App\Interfaces\GameLookupInterface;
use App\Services\Games\Lookup\MockMlbbLookupDriver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class MlbbService
{
    private const string GAME_SLUG = 'mlbb';

    private const int CACHE_SECONDS = 300;

    /**
     * @var array<string, class-string<GameLookupInterface>>
     */
    private const array DRIVERS = [
        'mock' => MockMlbbLookupDriver::class,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPlayerException
     * @throws LookupUnavailableException
     */
    public function lookupPlayer(string $userId, string $zoneId): array
    {
        $driver = (string) config('services.mlbb.lookup_driver');

        // The mock accepts almost any ID, so in production customers could pay for a player that does not exist.
        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical('mlbb.lookup.mock_driver_in_production');

            throw new LookupUnavailableException;
        }

        try {
            // The driver name is part of the key so that mock results are never served after switching drivers.
            $result = Cache::remember(
                "mlbb.lookup.{$driver}.{$userId}.{$zoneId}",
                self::CACHE_SECONDS,
                fn (): array => $this->callDriver($driver, $userId, $zoneId),
            );
        } catch (Throwable $e) {
            report($e);

            throw new LookupUnavailableException($e);
        }

        return $result['valid'] ? $result : throw new InvalidPlayerException;
    }

    /**
     * @return array<string, mixed>
     */
    private function callDriver(string $driver, string $userId, string $zoneId): array
    {
        $class = self::DRIVERS[$driver]
            ?? throw new RuntimeException("MLBB lookup driver [{$driver}] is not implemented.");

        $result = $this->container->make($class)->lookup(self::GAME_SLUG, [
            'user_id' => $userId,
            'zone_id' => $zoneId,
        ]);

        Log::info('mlbb.lookup', ['driver' => $driver, 'user_id' => $userId, 'zone_id' => $zoneId, 'result' => $result]);

        return $result;
    }
}
