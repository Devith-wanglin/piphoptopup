<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

/**
 * The headers `webhook-id`, `webhook-timestamp` (Unix seconds) and `webhook-signature` (`v1,` and a base64 HMAC-SHA256).
 * The HMAC is over "{webhook-id}.{webhook-timestamp}.{raw body}" with the whole LIMBLOX_WEBHOOK_SECRET, prefix `whsec_`
 * included and not decoded. The official receiver code compares the base64 text itself, and so does this class.
 */
class LimbloxWebhookSignature
{
    /**
     * An older request can be a copy that somebody sends again. Limblox asks receivers to reject timestamps more than
     * 5 minutes old, and the official code refuses a time in the future too.
     */
    private const int MAX_AGE_SECONDS = 300;

    public function isValid(string $rawBody, string $id, string $timestamp, string $signature): bool
    {
        $secret = (string) config('services.limblox.webhook_secret');

        // With an empty secret, everybody could calculate the signature.
        if ($secret === ''
            || $id === ''
            || ! ctype_digit($timestamp)
            || ! str_starts_with($signature, 'v1,')
            || abs(now()->timestamp - (int) $timestamp) > self::MAX_AGE_SECONDS) {
            return false;
        }

        $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$rawBody}", $secret, true));

        return hash_equals($expected, $signature);
    }
}
