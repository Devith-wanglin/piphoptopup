<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Exceptions\NotificationFailedException;
use App\Interfaces\NotifierInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends alerts to the admin chat with the Telegram Bot API.
 */
class RealTelegramDriver implements NotifierInterface
{
    private const int TIMEOUT_SECONDS = 10;

    /**
     * Two retries. NotifyAdminJob::$timeout must be longer than three requests and these waits.
     */
    private const array RETRY_WAITS_MS = [500, 1500];

    public function send(string $message): void
    {
        $token = (string) config('services.telegram.bot_token');
        $chatId = (string) config('services.telegram.admin_chat_id');

        if ($token === '' || $chatId === '') {
            Log::warning('telegram.not_configured', ['message' => $message]);

            return;
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->retry(self::RETRY_WAITS_MS, when: $this->isTemporary(...), throw: false)
                ->post("https://api.telegram.org/bot{$token}/sendMessage", ['chat_id' => $chatId, 'text' => $message]);
        } catch (ConnectionException) {
            // The original exception is dropped on purpose: its message contains the URL, and so the bot token.
            throw new NotificationFailedException('Telegram could not be reached.');
        }

        if ($response->json('ok') !== true) {
            throw new NotificationFailedException($this->describe($response));
        }
    }

    /**
     * A wrong token or chat ID stays wrong, so only trouble on the way or at Telegram is tried again.
     */
    private function isTemporary(Throwable $e): bool
    {
        return $e instanceof ConnectionException
            || ($e instanceof RequestException && ($e->response->serverError() || $e->response->tooManyRequests()));
    }

    private function describe(Response $response): string
    {
        $reason = $response->json('description');

        return "Telegram answered with status {$response->status()}".(is_string($reason) ? ": {$reason}" : '.');
    }
}
