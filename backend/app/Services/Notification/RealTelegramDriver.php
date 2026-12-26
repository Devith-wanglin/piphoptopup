<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Exceptions\NotificationFailedException;
use App\Exceptions\NotificationRateLimitedException;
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
     * Two retries. The $timeout of every job that sends a message must be longer than three requests and these waits.
     */
    private const array RETRY_WAITS_MS = [500, 1500];

    /**
     * For a rate limit without the time to wait.
     */
    private const int DEFAULT_RETRY_AFTER_SECONDS = 30;

    public function send(string $message, bool $isHtml = false): void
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
                ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $message,
                    ...($isHtml ? ['parse_mode' => 'HTML'] : []),
                ]);
        } catch (ConnectionException) {
            // The original exception is dropped on purpose: its message contains the URL, and so the bot token.
            throw new NotificationFailedException('Telegram could not be reached.');
        }

        if ($response->tooManyRequests()) {
            $retryAfter = (int) $response->json('parameters.retry_after');
            $retryAfter = $retryAfter < 1 ? self::DEFAULT_RETRY_AFTER_SECONDS : $retryAfter;
            Log::warning('telegram.rate_limited', ['retry_after' => $retryAfter]);

            throw new NotificationRateLimitedException($this->describe($response), $retryAfter);
        }

        if ($response->json('ok') !== true) {
            throw new NotificationFailedException($this->describe($response));
        }
    }

    /**
     * A wrong token or chat ID stays wrong, so only trouble on the way or at Telegram is tried again. After too many
     * messages, Telegram says how long to wait, and the job does that.
     */
    private function isTemporary(Throwable $e): bool
    {
        return $e instanceof ConnectionException
            || ($e instanceof RequestException && $e->response->serverError());
    }

    private function describe(Response $response): string
    {
        $reason = $response->json('description');

        return "Telegram answered with status {$response->status()}".(is_string($reason) ? ": {$reason}" : '.');
    }
}
