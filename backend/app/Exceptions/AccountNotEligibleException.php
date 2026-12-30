<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The account exists, but nobody can top it up.
 */
class AccountNotEligibleException extends ApiException implements ShouldntReport
{
    public static function banned(): self
    {
        return new self('ACCOUNT_BANNED', 422, 'គណនី Roblox នេះត្រូវបានបិទ (Banned) មិនអាចទិញបានទេ');
    }

    public static function refusedBySupplier(): self
    {
        return new self('ACCOUNT_NOT_ELIGIBLE', 422, 'This Roblox account cannot receive Robux');
    }

    /**
     * Roblox lets a group send Robux only to somebody who has been a member for some days.
     */
    public static function notInGroup(): self
    {
        return new self('GROUP_NOT_ELIGIBLE', 422, 'This Roblox account has not been in the group for long enough');
    }

    /**
     * Roblox's receive limit stops this account from getting more Robux now, for the month or until the next day.
     */
    public static function receiveLimitReached(): self
    {
        return new self('ACCOUNT_RECEIVE_LIMIT', 422, 'This Roblox account has reached the limit of Robux it can receive now');
    }
}
