<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * There were too many messages. The next one is useless before `retryAfter` seconds have passed.
 */
class NotificationRateLimitedException extends NotificationFailedException
{
    public function __construct(string $message, public readonly int $retryAfter)
    {
        parent::__construct($message);
    }
}
