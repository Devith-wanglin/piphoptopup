<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SecretRedactor;
use Tests\TestCase;

class SecretRedactorTest extends TestCase
{
    public function test_it_removes_configured_secrets_and_limits_the_length(): void
    {
        config([
            'app.key' => 'base64:app-key-for-test',
            'services.topix.api_key' => 'topix-secret',
            'services.limblox.api_key' => 'limblox-secret',
            'services.anajakpay.secret_key' => 'anajakpay-secret',
            'services.anajakpay.api_key' => 'anajakpay-profile',
            'services.payway.api_key' => 'payway-secret',
            'services.telegram.bot_token' => 'telegram-secret',
        ]);

        $redacted = SecretRedactor::redact('topix-secret limblox-secret anajakpay-secret anajakpay-profile payway-secret telegram-secret base64:app-key-for-test ok');

        $this->assertSame('*** *** *** *** *** *** *** ok', $redacted);
        $this->assertSame('aaaaaaaaaa...', SecretRedactor::redact(str_repeat('a', 50), 10));
    }
}
