<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

/**
 * The header `X-Topix-Signature: t=<unix time>,v1=<hex>`. `v1` is the HMAC-SHA256 of "<t>.<raw body>" with
 * TOPIX_WEBHOOK_SECRET, so it proves who has sent the request, what is in it and when it was sent.
 */
class TopixWebhookSignature
{
    /**
     * An older request can be a copy that somebody sends again.
     */
    private const int MAX_AGE_SECONDS = 300;

    public function isValid(string $rawBody, string $header): bool
    {
        $secret = (string) config('services.topix.webhook_secret');
        $parts = [];

        foreach (explode(',', $header) as $part) {
            [$name, $value] = [...explode('=', trim($part), 2), ''];
            $parts[$name] = $value;
        }

        $timestamp = $parts['t'] ?? '';

        // With an empty secret, everybody could calculate the signature.
        if ($secret === ''
            || ! ctype_digit($timestamp)
            || abs(now()->timestamp - (int) $timestamp) > self::MAX_AGE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret), $parts['v1'] ?? '');
    }
}
