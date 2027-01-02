<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AdminAlert;
use App\Exceptions\NotificationFailedException;
use App\Exceptions\NotificationUnavailableException;
use App\Jobs\NotifyAdminJob;
use App\Services\Notification\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use RuntimeException;
use Tests\Support\RunsDeliveries;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class NotifyAdminJobTest extends TestCase
{
    use RefreshDatabase, RunsDeliveries, RunsLiveCode;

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
        $this->freezeSecond();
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
            // No parse_mode: a text that is not HTML must not be read as HTML.
            && $request->data() === ['chat_id' => '42', 'text' => self::MESSAGE]);
    }

    public function test_the_message_names_the_company_and_not_our_code_for_it(): void
    {
        config(['services.telegram.driver' => 'log']);
        Log::spy();

        (new NotifyAdminJob(AdminAlert::LowSupplierBalance, ['supplier' => 'gamecore', 'balance' => null]))->handle($this->app->make(TelegramService::class));

        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $line, array $context): bool => str_ends_with($context['message'], "supplier: Nexus\nbalance: -"));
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
        Http::fake(['api.telegram.org/*' => Http::sequence()->push([], 502)->push([], 503)->push(['ok' => true])]);

        $this->runJob();

        Http::assertSentCount(3);
    }

    /**
     * The chat has one limit for all messages. Telegram says it more often than the job may fail, because waiting is not a
     * failure.
     */
    public function test_it_waits_as_long_as_telegram_says(): void
    {
        config(['queue.default' => 'database']);
        Http::fake(['api.telegram.org/*' => Http::sequence(array_fill(0, 3, Http::response(['parameters' => ['retry_after' => 17]], 429)))
            ->push(['ok' => true])]);
        NotifyAdminJob::dispatch(AdminAlert::LatePayment);

        $this->workOnce('default');

        Http::assertSentCount(1);
        $this->assertSame(now()->timestamp + 17, DB::table('jobs')->sole()->available_at);

        $this->assertSame([17, 17, 17], $this->work('default'));
        Http::assertSentCount(4);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_a_message_that_cannot_be_sent_is_tried_twice(): void
    {
        config(['queue.default' => 'database']);
        Http::fake(['api.telegram.org/*' => Http::response([], 500)]);
        NotifyAdminJob::dispatch(AdminAlert::LatePayment);

        $this->assertSame([0, 10], $this->work('default'));
        $this->assertDatabaseCount('failed_jobs', 1);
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
    public function test_a_bot_and_a_chat_are_enough_to_send_alerts(): void
    {
        // Not as attributes, because the app does not start with a real driver in mock mode.
        $before = $_ENV;
        $_ENV = [...$before, 'TELEGRAM_BOT_TOKEN' => 'test-token', 'TELEGRAM_ADMIN_CHAT_ID' => '42'];
        $driver = (require config_path('services.php'))['telegram']['driver'];
        $_ENV = $before;

        $this->assertSame('real', $driver);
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
