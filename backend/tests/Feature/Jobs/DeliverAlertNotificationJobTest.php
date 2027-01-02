<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\AlertType;
use App\Enums\DeliveryStatus;
use App\Jobs\DeliverAlertNotificationJob;
use App\Models\InventoryAlert;
use App\Models\NotificationDelivery;
use App\Services\Alerts\AlertMessage;
use App\Services\Alerts\AlertOutbox;
use App\Services\Notification\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class DeliverAlertNotificationJobTest extends TestCase
{
    use RefreshDatabase, RunsLiveCode;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.name' => 'TopUpKH',
            'services.telegram.driver' => 'real',
            'services.telegram.bot_token' => 'secret-bot-token',
            'services.telegram.admin_chat_id' => '42',
        ]);
        Http::preventStrayRequests();
        Sleep::fake();
        $this->freezeSecond();
        $this->travelTo('2026-12-28 12:00:00');
    }

    public function test_it_sends_the_alert_and_marks_the_delivery(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        [$alert, $delivery] = $this->alert();

        $this->deliver($delivery);

        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Delivered, 1, '2026-12-28 12:00:00'], [
            $delivery->status, $delivery->attempts, $delivery->delivered_at->toDateTimeString(),
        ]);
        $this->assertNull($delivery->next_attempt_at);
        $this->assertNull($delivery->last_error);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telegram.org/botsecret-bot-token/sendMessage'
            && $request->data()['chat_id'] === '42'
            && $request->data()['parse_mode'] === 'HTML'
            && str_contains($request->data()['text'], '<b>🔔 [TopUpKH] Out of stock</b>')
            && str_contains($request->data()['text'], 'Supplier: <code>limblox</code>')
            && str_contains($request->data()['text'], 'Quantity: <code>0</code>'));
        $this->assertSame('Out of stock', $alert->type->title());
    }

    public function test_a_delivered_message_is_not_sent_again(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        [, $delivery] = $this->alert(delivery: ['status' => DeliveryStatus::Delivered, 'attempts' => 1, 'delivered_at' => now()]);

        $this->deliver($delivery);

        Http::assertNothingSent();
        $this->assertSame(1, $delivery->fresh()->attempts);
    }

    public function test_a_rejected_token_fails_the_delivery_without_a_secret(): void
    {
        Log::spy();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401)]);
        [, $delivery] = $this->alert();

        $this->deliver($delivery);

        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Failed, 1, '2026-12-28 12:01:00', 'Telegram answered with status 401: Unauthorized'], [
            $delivery->status, $delivery->attempts, $delivery->next_attempt_at->toDateTimeString(), $delivery->last_error,
        ]);
        $this->assertStringNotContainsString('secret-bot-token', (string) $delivery->last_error);
        Http::assertSentCount(1);
        Log::shouldHaveReceived('warning')->with('alerts.delivery_failed', \Mockery::on(
            fn (array $context): bool => $context['delivery_id'] === $delivery->id && ! str_contains($context['error'], 'secret-bot-token'),
        ));
    }

    public function test_a_rate_limit_waits_as_long_as_telegram_says(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response([
            'ok' => false, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 45],
        ], 429)]);
        [, $delivery] = $this->alert();

        $this->deliver($delivery);

        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Failed, 1, '2026-12-28 12:00:45'], [
            $delivery->status, $delivery->attempts, $delivery->next_attempt_at->toDateTimeString(),
        ]);
        Http::assertSentCount(1);
    }

    public function test_a_server_error_is_tried_three_times_and_waits_one_minute(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response('', 500)]);
        [, $delivery] = $this->alert();

        $this->deliver($delivery);

        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Failed, 1, '2026-12-28 12:01:00', 'Telegram answered with status 500.'], [
            $delivery->status, $delivery->attempts, $delivery->next_attempt_at->toDateTimeString(), $delivery->last_error,
        ]);
        Http::assertSentCount(3);
    }

    public function test_a_timeout_never_puts_the_token_in_the_delivery_or_the_log(): void
    {
        Log::spy();
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://api.telegram.org/botsecret-bot-token/sendMessage'));
        [, $delivery] = $this->alert();

        $this->deliver($delivery);

        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Failed, 'Telegram could not be reached.'], [$delivery->status, $delivery->last_error]);
        $this->assertStringNotContainsString('secret-bot-token', $delivery->last_error);
        Log::shouldHaveReceived('warning')->with('alerts.delivery_failed', \Mockery::on(
            fn (array $context): bool => ! str_contains($context['error'], 'secret-bot-token'),
        ));
    }

    public function test_the_backoff_grows_and_stops_at_one_hour(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request'], 400)]);
        [$alert, $delivery] = $this->alert();
        $outbox = app(AlertOutbox::class);
        $waits = [];

        foreach (range(0, 8) as $attempt) {
            $delivery->refresh();
            $this->travel(2)->hours();
            $this->deliver($delivery);
            $delivery->refresh();
            $waits[] = (int) now()->diffInMinutes($delivery->next_attempt_at, false);
        }

        $this->assertSame([1, 2, 4, 8, 16, 32, 60, 60, 60], $waits);
        $this->assertSame(9, $delivery->attempts);
        $this->assertSame(DeliveryStatus::Failed, $delivery->status);
        $this->assertNotNull($alert->fresh());
    }

    public function test_the_sweep_queues_only_the_rows_that_are_due(): void
    {
        Queue::fake();
        [, $pendingDue] = $this->alert(delivery: ['status' => DeliveryStatus::Pending, 'next_attempt_at' => now()->subMinute()]);
        [, $failedDue] = $this->alert(delivery: ['status' => DeliveryStatus::Failed, 'attempts' => 2, 'next_attempt_at' => now()->subMinute()]);
        [, $waiting] = $this->alert(delivery: ['status' => DeliveryStatus::Pending, 'next_attempt_at' => now()->addMinute()]);
        [, $delivered] = $this->alert(delivery: ['status' => DeliveryStatus::Delivered, 'delivered_at' => now()]);

        $this->assertSame(2, app(AlertOutbox::class)->queueDue());

        Queue::assertPushed(DeliverAlertNotificationJob::class, 2);
        foreach ([$pendingDue, $failedDue] as $delivery) {
            $this->assertSame('2026-12-28 12:01:00', $delivery->fresh()->next_attempt_at->toDateTimeString());
        }
        $this->assertSame('2026-12-28 12:01:00', $waiting->fresh()->next_attempt_at->toDateTimeString());
        $this->assertSame(0, app(AlertOutbox::class)->queueDue());

        $this->travel(61)->seconds();
        $this->assertSame(3, app(AlertOutbox::class)->queueDue());
        $this->assertSame(DeliveryStatus::Delivered, $delivered->fresh()->status);
    }

    public function test_the_command_queues_a_row_from_a_dead_worker_and_it_is_delivered(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        [, $delivery] = $this->alert(delivery: ['status' => DeliveryStatus::Pending, 'next_attempt_at' => now()->subMinute()]);

        $this->artisan('alerts:sweep')->expectsOutput('Queued: 1')->assertSuccessful();

        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Delivered, 1], [$delivery->status, $delivery->attempts]);
        $this->assertNotNull($delivery->delivered_at);
    }

    public function test_the_text_escapes_html_and_never_contains_a_secret(): void
    {
        [$alert] = $this->alert(context: [
            'supplier' => 'limblox', 'package' => '<b>X</b>', 'order_number' => 'TKH-1', 'product_code' => 'instant_transfer',
        ]);

        $text = AlertMessage::text($alert);

        $this->assertStringContainsString('Package: <code>&lt;b&gt;X&lt;/b&gt;</code>', $text);
        $this->assertStringContainsString('Order: <code>TKH-1</code>', $text);
        $this->assertStringNotContainsString('<b>X</b>', $text);
        $this->assertStringNotContainsString('secret-bot-token', $text);
    }

    /**
     * @param  array<string, mixed>  $alert
     * @param  array<string, mixed>  $delivery
     * @param  array<string, mixed>  $context
     * @return array{InventoryAlert, NotificationDelivery}
     */
    private function alert(array $alert = [], array $delivery = [], array $context = []): array
    {
        $alert = InventoryAlert::create([
            'type' => AlertType::OutOfStock,
            'severity' => AlertSeverity::High,
            'status' => AlertStatus::Open,
            'open_key' => 'stock:'.Str::random(10),
            'context' => [
                'supplier' => 'limblox', 'product_code' => 'instant_transfer', 'status' => 'OUT_OF_STOCK', 'reason' => 'shared_pool',
                'quantity' => 0, 'is_shared_pool' => true, ...$context,
            ],
            'detected_at' => now(),
            'last_seen_at' => now(),
            'last_notified_at' => now(),
            ...$alert,
        ]);
        $delivery = NotificationDelivery::create([
            'inventory_alert_id' => $alert->id,
            'channel' => 'telegram',
            'status' => DeliveryStatus::Pending,
            'attempts' => 0,
            'next_attempt_at' => now(),
            ...$delivery,
        ]);

        return [$alert, $delivery];
    }

    private function deliver(NotificationDelivery $delivery): void
    {
        (new DeliverAlertNotificationJob($delivery->id))->handle(app(TelegramService::class), app(AlertOutbox::class));
    }
}
