<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Suppliers\MockGameCore;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * SERVICE_MODE decides if this process may use real money. Only an explicit "live" allows it. Production works without the
 * setting, because it has its own checks against mock drivers.
 */
class ServiceMode
{
    private const string MOCK = 'mock';

    private const string LIVE = 'live';

    /**
     * The only values that mock mode accepts. Everything else could reach a real service.
     */
    private const array MOCK_SETTINGS = [
        'services.bakong.driver' => ['mock'],
        'services.supplier.driver' => ['mock'],
        'services.roblox.supplier_driver' => ['', 'mock'],
        'services.roblox.pin_driver' => ['mock'],
        'services.roblox.pin_supplier' => ['stock'],
        'services.mlbb.lookup_driver' => ['mock'],
        'services.freefire.lookup_driver' => ['mock'],
        'services.roblox.lookup_driver' => ['mock'],
        'services.topix.allow_mock_payments' => [false],
        'services.telegram.driver' => ['log'],
    ];

    public static function isMock(): bool
    {
        return self::current() === self::MOCK;
    }

    /**
     * Runs at every start of the app, so a wrong setting stops web requests, the queue worker and the scheduler.
     *
     * @throws RuntimeException
     */
    public static function enforce(): void
    {
        $mode = self::current();

        if ($mode === self::LIVE) {
            return;
        }
        if ($mode !== self::MOCK) {
            throw new RuntimeException('SERVICE_MODE must be mock or live.');
        }

        $unsafe = array_keys(array_filter(
            self::MOCK_SETTINGS,
            fn (array $allowed, string $setting): bool => ! in_array(config($setting), $allowed, true),
            ARRAY_FILTER_USE_BOTH,
        ));

        // Only the names. A value could be a key that was pasted into the wrong line.
        if ($unsafe !== []) {
            throw new RuntimeException('SERVICE_MODE is mock, but these settings are not: '.implode(', ', $unsafe).'.');
        }

        Http::preventStrayRequests();
        MockGameCore::install();
    }

    private static function current(): string
    {
        $mode = (string) config('services.mode');

        return $mode === '' ? (app()->environment('production') ? self::LIVE : self::MOCK) : $mode;
    }
}
