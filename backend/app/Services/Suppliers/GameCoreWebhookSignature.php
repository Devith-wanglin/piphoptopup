<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

/**
 * The header `Sign`: the hex HMAC-SHA256 over the raw body. The key is the whole shop token, as in GAMECORE_API_KEY. Nexus has no
 * other secret for it.
 *
 * Nothing in it says when the event was sent. So a copy of an old event is valid too, and GameCoreOrderService reads the order again.
 */
class GameCoreWebhookSignature
{
    public function isValid(string $rawBody, string $signature): bool
    {
        $token = (string) config('services.gamecore.api_key');

        // With an empty token, everybody could calculate the signature.
        return $token !== '' && hash_equals(hash_hmac('sha256', $rawBody, $token), strtolower($signature));
    }
}
