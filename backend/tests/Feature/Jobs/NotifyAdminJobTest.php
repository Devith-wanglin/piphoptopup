<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AdminAlert;
use App\Exceptions\NotificationFailedException;
use App\Exceptions\NotificationUnavailableException;
use App\Jobs\NotifyAdminJob;
use App\Services\Notification\TelegramService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use RuntimeException;
use Tests\TestCase;

class NotifyAdminJobTest extends TestCase
{
    private const string MESSAGE = "[TopUpKH] Late payment received, order needs manual review\norder_number: TKH-20250101-0001\nreason: -";

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.name' => 'TopUpKH',
            'services.telegram.driver' => 'real',
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.admin_chat_id' => '42',
        ]);
        Http::preventStrayRequests();
        Sleep::fake();
    }

    public function test_the_log_driver_writes_the_message_to_the_log(): void
    {
        config(['services.telegram.driver' => 'log']);
        Log::spy();

        $this->runJob();

        Log::shouldHaveReceived('info')->once()->with('[telegram]', ['message' => self::MESSAGE]);
    }

    public function test_the_real_driver_posts_the_message(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->runJob();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.telegram.org/bottest-token/sendMessage'
            && $request['chat_id'] === '42'
            && $request['text'] === self::MESSAGE);
    }

    public function test_an_empty_token_logs_a_warning_and_sends_nothing(): void
    {
        config(['services.telegram.bot_token' => null]);
        Http::fake();
        Log::spy();

        $this->runJob();

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_short_outage_is_survived(): void
    {
        Http::fake(['api.telegram.org/*' => Http::sequence()->push([], 502)->push([], 429)->push(['ok' => true])]);

        $this->runJob();

        Http::assertSentCount(3);
    }

    public function test_a_long_outage_makes_the_job_fail_so_that_it_is_retried(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response([], 500)]);

        try {
            $this->runJob();
            $this->fail('An exception was expected.');
        } catch (NotificationFailedException $e) {
            $this->assertSame('Telegram answered with status 500.', $e->getMessage());
        }
        Http::assertSentCount(3);
    }

    #[DataProvider('wrongSettings')]
    public function test_wrong_settings_are_not_tried_again_and_the_error_says_what_is_wrong(int $status, string $reason): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => $status, 'description' => $reason], $status)]);

        try {
            $this->runJob();
            $this->fail('An exception was expected.');
        } catch (NotificationFailedException $e) {
            $this->assertSame("Telegram answered with status {$status}: {$reason}", $e->getMessage());
            $this->assertStringNotContainsString('test-token', (string) $e);
        }
        Http::assertSentCount(1);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function wrongSettings(): array
    {
        return [
            'wrong token' => [401, 'Unauthorized'],
            'wrong chat' => [400, 'Bad Request: chat not found'],
            'bot is blocked' => [403, 'Forbidden: bot was blocked by the user'],
        ];
    }

    public function test_an_answer_that_is_not_from_telegram_counts_as_a_failure(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response('<html></html>')]);
        $this->expectException(NotificationFailedException::class);

        $this->runJob();
    }

    public function test_a_network_failure_is_tried_three_times_and_never_exposes_the_bot_token(): void
    {
        $tries = 0;
        Http::fake(function () use (&$tries): never {
            $tries++;

            throw new ConnectionException('timeout for https://api.telegram.org/bottest-token/sendMessage');
        });

        try {
            $this->runJob();
            $this->fail('An exception was expected.');
        } catch (NotificationFailedException $e) {
            $this->assertStringNotContainsString('test-token', (string) $e);
        }
        $this->assertSame(3, $tries);
    }

    /**
     * @param  array<string, string|null>  $settings
     */
    #[DataProvider('settingsThatReachNobody')]
    public function test_production_refuses_settings_that_reach_nobody(array $settings): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config($settings);
        Http::fake();
        Log::spy();

        try {
            $this->runJob();
            $this->fail('An exception was expected.');
        } catch (NotificationUnavailableException $e) {
            $this->assertSame(503, $e->status);
        }

        Http::assertNothingSent();
        Log::shouldHaveReceived('critical')->once()->withArgs(
            fn (string $event, array $context): bool => $context['message'] === self::MESSAGE,
        );
    }

    /**
     * @return array<string, array{array<string, string|null>}>
     */
    public static function settingsThatReachNobody(): array
    {
        return [
            'log driver' => [['services.telegram.driver' => 'log']],
            'no token' => [['services.telegram.bot_token' => null]],
            'no chat' => [['services.telegram.admin_chat_id' => null]],
        ];
    }

    public function test_production_sends_with_the_real_driver(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->runJob();

        Http::assertSentCount(1);
    }

    #[WithEnvironmentVariable('TG_DRIVER', '')]
    #[WithEnvironmentVariable('TELEGRAM_BOT_TOKEN', 'test-token')]
    #[WithEnvironmentVariable('TELEGRAM_ADMIN_CHAT_ID', '42')]
    public function test_a_bot_and_a_chat_are_enough_to_send_alerts(): void
    {
        $this->assertSame('real', (require config_path('services.php'))['telegram']['driver']);
    }

    #[WithEnvironmentVariable('TG_DRIVER', '')]
    #[WithEnvironmentVariable('TELEGRAM_BOT_TOKEN', 'test-token')]
    #[WithEnvironmentVariable('TELEGRAM_ADMIN_CHAT_ID', '')]
    public function test_without_a_chat_alerts_only_go_to_the_log(): void
    {
        $this->assertSame('log', (require config_path('services.php'))['telegram']['driver']);
    }

    public function test_an_unknown_driver_is_an_error(): void
    {
        config(['services.telegram.driver' => 'telegram']);
        $this->expectException(RuntimeException::class);

        $this->runJob();
    }

    private function runJob(): void
    {
        (new NotifyAdminJob(AdminAlert::LatePayment, ['order_number' => 'TKH-20250101-0001', 'reason' => null]))
            ->handle($this->app->make(TelegramService::class));
    }
}
