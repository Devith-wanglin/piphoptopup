<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

/**
 * The headers `X-Webhook-Timestamp` (Unix seconds) and `X-Webhook-Signature`: `sha256=` and the hex HMAC-SHA256 over
 * "{timestamp}.{raw body}" with GAMECORE_WEBHOOK_SECRET.
 */
class GameCoreWebhookSignature
{
    /**
     * GameCore signs every retry again. So an older request is a copy that somebody sends again.
     */
    private const int MAX_AGE_SECONDS = 300;

    public function isValid(string $rawBody, string $timestamp, string $signature): bool
    {
        $secret = (string) config('services.gamecore.webhook_secret');

        // With an empty secret, everybody could calculate the signature.
        if ($secret === '' || ! ctype_digit($timestamp) || abs(now()->timestamp - (int) $timestamp) > self::MAX_AGE_SECONDS) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret), $signature);
    }
}
