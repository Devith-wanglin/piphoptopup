<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Production is not set up to send alerts. Alerts run in the queue, so this shows up in the failed jobs.
 */
class NotificationUnavailableException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'NOTIFICATION_UNAVAILABLE',
            503,
            'Admin alerts are not set up. Production needs TG_DRIVER=real, TELEGRAM_BOT_TOKEN and TELEGRAM_ADMIN_CHAT_ID.',
        );
    }
}
