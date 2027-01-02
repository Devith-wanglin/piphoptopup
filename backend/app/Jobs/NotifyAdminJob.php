<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AdminAlert;
use App\Exceptions\NotificationRateLimitedException;
use App\Services\Notification\TelegramService;
use App\Services\Suppliers\GameCoreService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class NotifyAdminJob implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions = 2;

    /**
     * Waiting for the rate limit of Telegram counts as a try too, so this is the number of waits and of exceptions together.
     */
    public int $tries = 25;

    /**
     * The Telegram driver may need 32 seconds: three requests of 10 seconds and the waits between them.
     */
    public int $timeout = 40;

    public int $backoff = 10;

    /**
     * @param  array<string, string|null>  $details
     */
    public function __construct(
        public AdminAlert $alert,
        public array $details = [],
    ) {
        $this->onQueue('default');
    }

    public function handle(TelegramService $telegram): void
    {
        $lines = ['['.config('app.name').'] '.$this->alert->title()];

        foreach ($this->details as $name => $value) {
            $lines[] = "{$name}: ".($value === GameCoreService::SUPPLIER ? GameCoreService::NAME : $value ?? '-');
        }

        try {
            $telegram->send(implode("\n", $lines));
        } catch (NotificationRateLimitedException $e) {
            $this->release($e->retryAfter);
        }
    }
}
