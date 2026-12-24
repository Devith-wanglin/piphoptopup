<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Exceptions\AccountNotEligibleException;
use App\Exceptions\LookupUnavailableException;
use App\Interfaces\GameLookupInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The part of a player lookup that is the same for every game. The driver comes from services.<game>.lookup_driver.
 */
class PlayerLookupService
{
    private const int CACHE_SECONDS = 300;

    public function __construct(private readonly Container $container) {}

    /**
     * Returns null when the player does not exist.
     *
     * @param  array<string, class-string<GameLookupInterface>>  $drivers
     * @param  array<string, string>  $input
     * @return array<string, mixed>|null
     *
     * @throws AccountNotEligibleException
     * @throws LookupUnavailableException
     */
    public function find(string $gameSlug, array $drivers, array $input): ?array
    {
        $driver = (string) config("services.{$gameSlug}.lookup_driver");

        // The mock accepts almost any ID, so in production customers could pay for a player that does not exist.
        if ($driver === 'mock' && app()->environment('production')) {
            Log::critical("{$gameSlug}.lookup.mock_driver_in_production");

            throw new LookupUnavailableException;
        }

        try {
            // The driver name is part of the key so that mock results are never served after switching drivers.
            $result = Cache::remember(
                "{$gameSlug}.lookup.{$driver}.".implode('.', $input),
                self::CACHE_SECONDS,
                fn (): array => $this->callDriver($gameSlug, $driver, $drivers, $input),
            );
        } catch (AccountNotEligibleException $e) {
            Log::info("{$gameSlug}.lookup", ['driver' => $driver, ...$input, 'refused' => $e->errorCode]);

            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw new LookupUnavailableException($e);
        }

        return $result['valid'] ? $result : null;
    }

    /**
     * @param  array<string, class-string<GameLookupInterface>>  $drivers
     * @param  array<string, string>  $input
     * @return array<string, mixed>
     */
    private function callDriver(string $gameSlug, string $driver, array $drivers, array $input): array
    {
        $class = $drivers[$driver]
            ?? throw new RuntimeException("The lookup driver [{$driver}] for {$gameSlug} is not implemented.");

        $result = $this->container->make($class)->lookup($gameSlug, $input);

        Log::info("{$gameSlug}.lookup", ['driver' => $driver, ...$input, 'result' => $result]);

        return $result;
    }
}
