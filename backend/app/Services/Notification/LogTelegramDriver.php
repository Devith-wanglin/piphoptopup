<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Interfaces\NotifierInterface;
use Illuminate\Support\Facades\Log;

/**
 * Writes alerts to the application log, for local development and tests.
 */
class LogTelegramDriver implements NotifierInterface
{
    public function send(string $message, bool $isHtml = false): void
    {
        Log::info('[telegram]', ['message' => $message]);
    }
}
