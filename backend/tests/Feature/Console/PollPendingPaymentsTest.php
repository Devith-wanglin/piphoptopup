<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\AdminAlert;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Enums\TransactionStatus;
use App\Exceptions\PaymentAccessDeniedException;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\Transaction;
use App\Services\Payment\MockBakongDriver;
use App\Services\Payment\PaymentAlertService;
use App\Services\Payment\PaymentConfirmationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PollPendingPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private const string COMMAND = 'payments:poll-pending';

    private const array NOT_FOUND = [
        'found' => false,
        'external_ref' => null,
        'amount' => null,
        'currency' => null,
        'transaction_hash' => null,
        'raw' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.bakong.driver' => 'mock', 'services.bakong.mock_paid' => true]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
        Queue::fake();
    }

    public function test_a_paid_order_is_confirmed_and_its_delivery_is_queued(): void
    {
        $order = $this->createOrder(1);
        $this->travel(10)->seconds();

        $this->artisan(self::COMMAND)
            ->expectsOutput('Checked: 1, confirmed: 1, errors: 0')
            ->assertSuccessful();

        $order->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame('2025-01-01T12:00:10Z', $order->paid_at->toIso8601ZuluString());
        $transaction = Transaction::sole();
        $this->assertSame(TransactionStatus::Verified, $transaction->status);
        $this->assertSame($order->order_number, $transaction->external_ref);
        $this->assertSame('4000.00', $transaction->amount);
        $this->assertSame('KHR', $transaction->currency);
        $this->assertSame(md5('MOCK-KHQR|TKH-20250101-0001|4000|KHR'), $transaction->md5_hash);
        $this->assertSame('polling', $transaction->raw_payload['source']);
        Queue::assertPushedOn('high', FulfillOrderJob::class, fn (FulfillOrderJob $job): bool => $job->order->is($order));
        Queue::assertPushedOn('default', SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->order->is($order)
            && $job->notification === OrderNotification::Payment);
        Queue::assertCount(2);
    }

    public function test_looking_at_an_order_never_asks_the_mock(): void
    {
        $order = $this->createOrder(1);

        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'pending_payment');

        Queue::assertNothingPushed();
    }

    public function test_an_unpaid_order_stays_pending(): void
    {
        config(['services.bakong.mock_paid' => false]);
        $order = $this->createOrder(1);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 1, confirmed: 0, errors: 0')->assertSuccessful();

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 0);
        Queue::assertNothingPushed();
    }

    public function test_settled_orders_are_not_checked(): void
    {
        foreach ([OrderStatus::Paid, OrderStatus::Completed, OrderStatus::ManualReview, OrderStatus::Failed] as $i => $status) {
            $this->createOrder($i + 1, ['status' => $status]);
        }

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 0, confirmed: 0, errors: 0')->assertSuccessful();

        Queue::assertNothingPushed();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('expiredStates')]
    public function test_a_payment_found_within_fifteen_minutes_after_expiry_goes_to_manual_review(array $state): void
    {
        $order = $this->createOrder(1, [...$state, 'expires_at' => '2025-01-01 11:45:01']);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 1, confirmed: 1, errors: 0')->assertSuccessful();

        $order->refresh();
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame('late_payment', $order->failure_reason);
        $this->assertSame('2025-01-01T12:00:00Z', $order->paid_at->toIso8601ZuluString());
        $this->assertSame('2025-01-01T11:45:01Z', $order->expires_at->toIso8601ZuluString());
        $transaction = Transaction::sole();
        $this->assertSame(TransactionStatus::LatePayment, $transaction->status);
        $this->assertSame($order->order_number, $transaction->external_ref);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::LatePayment);
        Queue::assertCount(1);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 0, confirmed: 0, errors: 0')->assertSuccessful();

        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 1);
        Queue::assertCount(1);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('expiredStates')]
    public function test_an_expired_order_is_not_checked_forever(array $state): void
    {
        $unpaid = $this->createOrder(1, [
            ...$state, 'expires_at' => now()->subMinutes(16), 'unpaid_confirmed_at' => now()->subMinutes(15),
        ]);
        $neverAnswered = $this->createOrder(2, [...$state, 'expires_at' => now()->subDay()]);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 0, confirmed: 0, errors: 0')->assertSuccessful();

        foreach ([$unpaid, $neverAnswered] as $order) {
            $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
            $this->assertSame('payment_expired', $order->fresh()->failure_reason);
        }
        $this->assertDatabaseCount('transactions', 0);
        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function expiredStates(): array
    {
        return [
            'already marked as expired' => [['status' => OrderStatus::Failed, 'failure_reason' => 'payment_expired']],
            'still pending because the customer closed the page' => [['status' => OrderStatus::PendingPayment]],
        ];
    }

    public function test_an_unpaid_expired_order_stays_failed_and_does_not_affect_a_pending_order(): void
    {
        config(['services.bakong.mock_paid' => false]);
        $expired = $this->createOrder(1, ['expires_at' => now()->subMinute()]);
        $pending = $this->createOrder(2, ['expires_at' => now()->addSecond()]);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 2, confirmed: 0, errors: 0')->assertSuccessful();

        $this->assertSame(OrderStatus::Failed, $expired->fresh()->status);
        $this->assertSame('payment_expired', $expired->fresh()->failure_reason);
        $this->assertSame(OrderStatus::PendingPayment, $pending->fresh()->status);
        $this->assertNull($pending->fresh()->failure_reason);
        Queue::assertNothingPushed();
    }

    public function test_a_late_payment_does_not_change_the_delivery_of_a_pending_order(): void
    {
        $expired = $this->createOrder(1, ['expires_at' => now()->subMinute()]);
        $pending = $this->createOrder(2);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 2, confirmed: 2, errors: 0')->assertSuccessful();

        $this->assertSame(OrderStatus::ManualReview, $expired->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $pending->fresh()->status);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushed(FulfillOrderJob::class, fn (FulfillOrderJob $job): bool => $job->order->is($pending));
        Queue::assertPushed(NotifyAdminJob::class, 1);
    }

    public function test_running_again_confirms_nothing_twice(): void
    {
        $this->createOrder(1);

        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND)->expectsOutput('Checked: 0, confirmed: 0, errors: 0')->assertSuccessful();

        $this->assertDatabaseCount('transactions', 1);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
        Queue::assertCount(2);
    }

    public function test_a_payment_confirmed_by_the_webhook_during_the_check_is_not_recorded_again(): void
    {
        $order = $this->createOrder(1);
        $payment = ['amount' => '4000', 'currency' => 'KHR', 'transaction_hash' => 'same-payment'];
        $this->mockCheck(function (Order $order) use ($payment): array {
            $webhook = ['external_ref' => $order->order_number, ...$payment, 'md5_hash' => md5($order->qr_string)];
            $this->app->make(PaymentConfirmationService::class)->confirm($webhook, $webhook);

            return ['found' => true, 'external_ref' => null, ...$payment, 'raw' => []];
        });

        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 1);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
        Queue::assertCount(2);
    }

    public function test_a_failed_check_does_not_stop_the_other_orders(): void
    {
        $first = $this->createOrder(1);
        $second = $this->createOrder(2);
        $this->mockCheck(fn (Order $order): array => $order->is($first)
            ? throw new RuntimeException('timeout')
            : ['found' => true, 'external_ref' => 'BANK-REF', 'amount' => '4000', 'currency' => 'KHR', 'transaction_hash' => 'tx', 'raw' => []]);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 2, confirmed: 1, errors: 1')->assertSuccessful();

        $this->assertSame(OrderStatus::PendingPayment, $first->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $second->fresh()->status);
        $this->assertSame($second->order_number, Transaction::sole()->external_ref);
    }

    public function test_a_problem_with_the_alert_does_not_stop_the_polling(): void
    {
        $order = $this->createOrder(1);
        $this->mockCheck(fn (): array => throw new PaymentAccessDeniedException('HTTP 401'));
        $this->mock(PaymentAlertService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendGatewayProblem')->once()->andThrow(new RuntimeException('The queue is down'));
        });

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 1, confirmed: 0, errors: 1')->assertSuccessful();

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
    }

    public function test_the_log_says_why_a_check_failed(): void
    {
        $this->createOrder(1);
        config(['services.bakong.driver' => 'bakong']);
        Log::spy();

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 1, confirmed: 0, errors: 1')->assertSuccessful();

        Log::shouldHaveReceived('warning')->once()->with('payments.poll.failed', [
            'order_number' => 'TKH-20250101-0001', 'error' => 'Bakong driver [bakong] does not exist.',
        ]);
    }

    public function test_a_wrong_amount_goes_to_manual_review(): void
    {
        $order = $this->createOrder(1);
        $this->mockCheck(fn (): array => [
            'found' => true, 'external_ref' => null, 'amount' => '100', 'currency' => 'KHR', 'transaction_hash' => 'tx', 'raw' => [],
        ]);

        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
        $this->assertSame('amount_mismatch', $order->fresh()->failure_reason);
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('unusableAnswers')]
    public function test_an_incomplete_answer_changes_nothing(array $overrides): void
    {
        $order = $this->createOrder(1);
        $this->mockCheck(fn (): array => [
            'found' => true, 'external_ref' => null, 'amount' => '4000', 'currency' => 'KHR', 'transaction_hash' => 'tx', 'raw' => [], ...$overrides,
        ]);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 1, confirmed: 0, errors: 0')->assertSuccessful();

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 0);
        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unusableAnswers(): array
    {
        return [
            'no amount' => [['amount' => null]],
            'no transaction hash' => [['transaction_hash' => null]],
            'other currency' => [['currency' => 'THB']],
        ];
    }

    public function test_each_run_checks_fifty_orders_and_the_next_run_continues(): void
    {
        for ($i = 1; $i <= 52; $i++) {
            $this->createOrder($i);
        }
        $checked = [];
        $this->mockCheck(function (Order $order) use (&$checked): array {
            $checked[] = $order->id;

            return self::NOT_FOUND;
        });

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 50, confirmed: 0, errors: 0');
        $this->artisan(self::COMMAND)->expectsOutput('Checked: 2, confirmed: 0, errors: 0');
        $this->assertCount(52, array_unique($checked));

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 50, confirmed: 0, errors: 0');
        $this->assertSame($checked[0], $checked[52]);
    }

    public function test_production_never_trusts_the_mock_check(): void
    {
        $order = $this->createOrder(1);
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 1, confirmed: 0, errors: 1')->assertSuccessful();

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        Queue::assertNotPushed(FulfillOrderJob::class);
        Queue::assertPushed(NotifyAdminJob::class, 1);
    }

    public function test_it_is_scheduled_every_ten_seconds_without_overlapping(): void
    {
        $events = array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event): bool => $event->description === self::COMMAND,
        );

        $this->assertCount(1, $events);
        $event = reset($events);
        $this->assertSame(10, $event->repeatSeconds);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);

        $order = $this->createOrder(1);
        $event->run($this->app);

        $this->assertSame(0, $event->exitCode);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    private function mockCheck(callable $check): void
    {
        $this->mock(MockBakongDriver::class, function (MockInterface $mock) use ($check): void {
            $mock->shouldReceive('verifyTransaction')->andReturnUsing($check);
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(int $number, array $overrides = []): Order
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail();
        $orderNumber = sprintf('TKH-20250101-%04d', $number);

        return Order::create([
            'order_number' => $orderNumber,
            'game_id' => $package->game_id,
            'package_id' => $package->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            'player_name' => 'Player6789',
            'amount_usd' => '0.99',
            'amount_khr' => 4000,
            'payment_method' => 'bakong',
            'qr_string' => "MOCK-KHQR|{$orderNumber}|4000|KHR",
            'expires_at' => now()->addMinutes(30),
            'status' => OrderStatus::PendingPayment,
            ...$overrides,
        ]);
    }
}
