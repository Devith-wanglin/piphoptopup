<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Interfaces\NotifierInterface;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

class TelegramService implements NotifierInterface
{
    /**
     * @var array<string, class-string<NotifierInterface>>
     */
    private const array DRIVERS = [
        'log' => LogTelegramDriver::class,
        'telegram' => TelegramDriver::class,
    ];

    public function __construct(private readonly Container $container) {}

    public function send(string $message): void
    {
        $driver = (string) config('services.telegram.driver');
        $class = self::DRIVERS[$driver]
            ?? throw new RuntimeException("Telegram driver [{$driver}] does not exist.");

        $this->container->make($class)->send($message);
    }
}
