<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AdminAlert;
use App\Exceptions\NotificationFailedException;
use App\Jobs\NotifyAdminJob;
use App\Services\Notification\TelegramService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class NotifyAdminJobTest extends TestCase
{
    private const string MESSAGE = "[TopUpKH] Late payment received, order needs manual review\norder_number: TKH-20250101-0001\nreason: -";

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.name' => 'TopUpKH',
            'services.telegram.driver' => 'telegram',
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.admin_chat_id' => '42',
        ]);
        Http::preventStrayRequests();
    }

    public function test_the_log_driver_writes_the_message_to_the_log(): void
    {
        config(['services.telegram.driver' => 'log']);
        Log::spy();

        $this->runJob();

        Log::shouldHaveReceived('info')->once()->with('[telegram]', ['message' => self::MESSAGE]);
    }

    public function test_the_telegram_driver_posts_the_message(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->runJob();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telegram.org/bottest-token/sendMessage'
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

    public function test_an_error_answer_makes_the_job_fail_so_that_it_is_retried(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response([], 500)]);
        $this->expectException(NotificationFailedException::class);

        $this->runJob();
    }

    public function test_a_connection_error_never_exposes_the_bot_token(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout for https://api.telegram.org/bottest-token/sendMessage'));

        try {
            $this->runJob();
            $this->fail('An exception was expected.');
        } catch (NotificationFailedException $e) {
            $this->assertStringNotContainsString('test-token', (string) $e);
        }
    }

    private function runJob(): void
    {
        (new NotifyAdminJob(AdminAlert::LatePayment, ['order_number' => 'TKH-20250101-0001', 'reason' => null]))
            ->handle($this->app->make(TelegramService::class));
    }
}
