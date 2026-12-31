<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Removes configured keys, tokens and the application key from text that goes to a log or a database column.
 * SupplierClient and the drivers already redact their own answers; this is the last guard for everything else.
 */
class SecretRedactor
{
    public static function redact(string $text, int $limit = 300): string
    {
        $secrets = array_filter([
            config('app.key'),
            config('services.topix.api_key'),
            config('services.topix.webhook_secret'),
            config('services.limblox.api_key'),
            config('services.limblox.webhook_secret'),
            config('services.gamecore.api_key'),
            config('services.gamecore.webhook_secret'),
            config('services.smileone.api_key'),
            config('services.fazercards.api_key'),
            config('services.nexus.api_key'),
            config('services.anajakpay.api_key'),
            config('services.anajakpay.secret_key'),
            config('services.payway.api_key'),
            config('services.bakong.token'),
            config('services.telegram.bot_token'),
        ], fn (mixed $secret): bool => is_string($secret) && $secret !== '');

        foreach (array_unique($secrets) as $secret) {
            $text = str_replace($secret, '***', $text);
        }

        return Str::limit($text, $limit);
    }
}
