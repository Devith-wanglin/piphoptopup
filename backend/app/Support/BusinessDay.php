<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A day of the business: midnight to midnight in Cambodia, which is 17:00 to 17:00 UTC.
 * The database and the API keep all times in UTC.
 */
class BusinessDay
{
    public const string TIMEZONE = 'Asia/Phnom_Penh';

    /**
     * The date in Cambodia at the given moment, as YYYY-MM-DD.
     */
    public static function dateOf(CarbonInterface $moment): string
    {
        return $moment->toImmutable()->setTimezone(self::TIMEZONE)->format('Y-m-d');
    }

    /**
     * The first and the last moment of a date in Cambodia, in UTC, ready to compare with a database column.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function range(string $date): array
    {
        $day = CarbonImmutable::parse($date, self::TIMEZONE);

        return [$day->startOfDay()->utc(), $day->endOfDay()->utc()];
    }
}
