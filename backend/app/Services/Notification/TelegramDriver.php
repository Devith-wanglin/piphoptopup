<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Exceptions\NotificationFailedException;
use App\Interfaces\NotifierInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramDriver implements NotifierInterface
{
    public function send(string $message): void
    {
        $token = (string) config('services.telegram.bot_token');
        $chatId = (string) config('services.telegram.admin_chat_id');

        if ($token === '' || $chatId === '') {
            Log::warning('telegram.not_configured', ['message' => $message]);

            return;
        }

        try {
            $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $message,
            ]);
        } catch (ConnectionException) {
            // The original exception is dropped on purpose: its message contains the URL, and so the bot token.
            throw new NotificationFailedException('Telegram could not be reached.');
        }

        if ($response->failed()) {
            throw new NotificationFailedException("Telegram answered with status {$response->status()}.");
        }
    }
}
