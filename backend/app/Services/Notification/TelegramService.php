<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Exceptions\NotificationUnavailableException;
use App\Interfaces\NotifierInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TelegramService implements NotifierInterface
{
    /**
     * @var array<string, class-string<NotifierInterface>>
     */
    private const array DRIVERS = [
        'log' => LogTelegramDriver::class,
        'real' => RealTelegramDriver::class,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @throws NotificationUnavailableException
     */
    public function send(string $message, bool $isHtml = false): void
    {
        $driver = (string) config('services.telegram.driver');
        $class = self::DRIVERS[$driver]
            ?? throw new RuntimeException("Telegram driver [{$driver}] does not exist.");

        // In production a lost alert means a paid order that nobody looks at, so this must fail and not stay quiet.
        if (app()->environment('production') && ! $this->reachesAdmin($driver)) {
            Log::critical('telegram.not_ready_in_production', ['driver' => $driver, 'message' => $message]);

            throw new NotificationUnavailableException;
        }

        $this->container->make($class)->send($message, $isHtml);
    }

    private function reachesAdmin(string $driver): bool
    {
        return $driver !== 'log'
            && (string) config('services.telegram.bot_token') !== ''
            && (string) config('services.telegram.admin_chat_id') !== '';
    }
}
