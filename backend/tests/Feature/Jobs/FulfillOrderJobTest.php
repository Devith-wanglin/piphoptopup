<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AdminAlert;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Supplier\MockSmileOneDriver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReadsTelegramMessages;
use Tests\TestCase;

class FulfillOrderJobTest extends TestCase
{
    use ReadsTelegramMessages, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.supplier.driver' => 'mock']);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:01:33');
    }

    /**
     * A second job for an order that is being delivered is dropped, and the running one goes on. After a crash the queue
     * gives the job to another worker. The lock must be gone by then, or that job would be dropped too and the order
     * would stay open for ever.
     */
    public function test_the_lock_of_an_order_outlives_a_running_job_but_not_a_crashed_one(): void
    {
        $order = $this->createOrder();
        $job = new FulfillOrderJob($order);
        [$lock] = $job->middleware();

        $this->assertInstanceOf(WithoutOverlapping::class, $lock);
        $this->assertNull($lock->releaseAfter);
        $this->assertGreaterThan($job->timeout, $lock->expiresAfter);
        $this->assertLessThan(config('queue.connections.redis.retry_after'), $lock->expiresAfter);
        $this->assertSame((string) $order->id, $lock->key);
    }

    /**
     * The worker that gave up may still hold the lock. See LimbloxWebhookTest for the alert that would be lost.
     */
    public function test_only_an_order_that_waits_for_an_admin_has_no_lock(): void
    {
        $order = $this->createOrder();

        foreach (OrderStatus::cases() as $status) {
            $order->update(['status' => $status]);
            $this->assertCount($status === OrderStatus::ManualReview ? 0 : 1, (new FulfillOrderJob($order))->middleware(), $status->value);
        }
    }

    public function test_it_completes_a_paid_order(): void
    {
        $order = $this->createOrder();

        FulfillOrderJob::dispatchSync($order);

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame('MOCK-SMLE-TKH-20250101-0001', $order->supplier_ref);
        $this->assertSame('2025-01-01T12:01:33Z', $order->completed_at->toIso8601ZuluString());
        $this->assertNull($order->failure_reason);
    }

    public function test_the_order_is_processing_while_the_supplier_is_called(): void
    {
        $order = $this->createOrder();
        $this->mock(MockSmileOneDriver::class, function (MockInterface $mock) use ($order): void {
            $mock->shouldReceive('fulfill')->once()->andReturnUsing(function () use ($order): array {
                $this->assertSame(OrderStatus::Processing, $order->fresh()->status);

                return ['success' => true, 'supplier_ref' => 'REF-1'];
            });
        });

        FulfillOrderJob::dispatchSync($order);

        $this->assertSame('REF-1', $order->fresh()->supplier_ref);
    }

    public function test_running_twice_calls_the_supplier_once(): void
    {
        $order = $this->createOrder();
        $this->mock(MockSmileOneDriver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('fulfill')->once()->andReturn(['success' => true, 'supplier_ref' => 'REF-1']);
        });

        FulfillOrderJob::dispatchSync($order);
        $this->travel(1)->minutes();
        FulfillOrderJob::dispatchSync($order);

        $this->assertSame('2025-01-01T12:01:33Z', $order->fresh()->completed_at->toIso8601ZuluString());
    }

    /**
     * The order is settled while the supplier is still answering. The money may be on its way back, or an admin has delivered
     * the order by hand, so the answer changes nothing and the admin hears about it.
     */
    #[DataProvider('settledStatuses')]
    public function test_a_delivery_never_changes_an_order_that_was_settled_in_the_meantime(OrderStatus $status): void
    {
        Queue::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
        $order = $this->createOrder();
        $this->mock(MockSmileOneDriver::class, function (MockInterface $mock) use ($order, $status): void {
            $mock->shouldReceive('fulfill')->once()->andReturnUsing(function () use ($order, $status): array {
                $order->fresh()->update(['status' => $status]);

                return ['success' => true, 'supplier_ref' => 'REF-1'];
            });
        });

        FulfillOrderJob::dispatchSync($order);

        $order->refresh();
        $this->assertSame([$status, null, null], [$order->status, $order->supplier_ref, $order->completed_at]);
        // The delivery is still recorded.
        $this->assertSame('REF-1', $order->fulfillmentAttempts()->sole()->supplier_ref);
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushed(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::DeliveryUnclear);
        Queue::assertNotPushed(SendOrderTelegramNotificationJob::class);
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function settledStatuses(): array
    {
        return ['failed' => [OrderStatus::Failed], 'completed by hand' => [OrderStatus::Completed]];
    }

    #[DataProvider('statusesThatMustNotBeDelivered')]
    public function test_it_never_delivers_an_order_that_is_not_paid(OrderStatus $status): void
    {
        $order = $this->createOrder(['status' => $status]);
        $this->mock(MockSmileOneDriver::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('fulfill');
        });

        FulfillOrderJob::dispatchSync($order);

        $this->assertSame($status, $order->fresh()->status);
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function statusesThatMustNotBeDelivered(): array
    {
        return [
            'pending payment' => [OrderStatus::PendingPayment],
            'manual review' => [OrderStatus::ManualReview],
            'failed' => [OrderStatus::Failed],
        ];
    }

    /**
     * Only an order that waits for an admin without a message needs one. An admin who has settled it knows about it.
     *
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('ordersThatAreLeftAlone')]
    public function test_a_job_that_comes_too_late_queues_only_a_missing_alert(array $state, int $alerts): void
    {
        Queue::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
        $order = $this->createOrder(['failure_reason' => 'supplier_failed', ...$state]);

        foreach (range(1, 2) as $ignored) {
            FulfillOrderJob::dispatchSync($order);
            Queue::assertPushed(SendOrderTelegramNotificationJob::class, $alerts);
        }

        Queue::assertNotPushed(NotifyAdminJob::class);
        $this->assertSame([$state['status'], 0], [$order->fresh()->status, $order->fulfillmentAttempts()->count()]);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function ordersThatAreLeftAlone(): array
    {
        return [
            'waits, no message' => [['status' => OrderStatus::ManualReview], 1],
            'waits, the admin has the message' => [['status' => OrderStatus::ManualReview, 'telegram_fulfillment_notified_at' => '2025-01-01 12:00:00'], 0],
            'failed' => [['status' => OrderStatus::Failed], 0],
            'completed' => [['status' => OrderStatus::Completed], 0],
        ];
    }

    /**
     * Uses the real database queue and worker, so that tries and backoff are covered too.
     */
    public function test_it_retries_and_then_sends_the_order_to_manual_review(): void
    {
        config(['queue.default' => 'database']);
        Package::where('primary_sku', 'MLBB-DIA-56')->update(['primary_sku' => 'MLBB-FAIL-56']);
        $order = $this->createOrder();
        FulfillOrderJob::dispatch($order);

        $this->runWorkerOnce();
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);

        $this->travel(9)->seconds();
        $this->runWorkerOnce();
        $this->assertSame(1, (int) DB::table('jobs')->where('queue', 'high')->value('attempts'));

        $this->travel(1)->seconds();
        $this->runWorkerOnce();
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);

        $this->travel(30)->seconds();
        $this->runWorkerOnce();

        $order->refresh();
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame('supplier_failed', $order->failure_reason);
        $this->assertNull($order->supplier_ref);
        $this->assertNull($order->completed_at);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'high')->count());
        $alerts = DB::table('jobs')->where('queue', 'default')->pluck('payload');
        $this->assertCount(1, $alerts);
        $this->assertSame(SendOrderTelegramNotificationJob::class, json_decode($alerts[0], true)['displayName']);
    }

    public function test_a_rejected_delivery_is_treated_as_a_failure(): void
    {
        Queue::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
        $order = $this->createOrder();
        $this->mock(MockSmileOneDriver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('fulfill')->once()->andReturn(['success' => false, 'supplier_ref' => null]);
        });

        rescue(fn () => FulfillOrderJob::dispatchSync($order), report: false);

        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
        Queue::assertNotPushed(NotifyAdminJob::class);
    }

    public function test_production_with_the_mock_supplier_goes_to_manual_review_without_a_fake_success(): void
    {
        Queue::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
        $order = $this->createOrder();
        $this->app->detectEnvironment(fn (): string => 'production');

        FulfillOrderJob::dispatchSync($order);

        $order->refresh();
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame('supplier_failed', $order->failure_reason);
        $this->assertNull($order->supplier_ref);
        Queue::assertPushedOn('default', SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->notification === OrderNotification::Delivery);
        Queue::assertNotPushed(NotifyAdminJob::class);
        $message = $this->messageOf(Queue::pushed(SendOrderTelegramNotificationJob::class)->sole());
        $this->assertSame([AdminAlert::ManualReview->title(), 'TKH-20250101-0001'], [$message[1], $message['Order']]);
    }

    private function runWorkerOnce(): void
    {
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'high', '--sleep' => 0]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(array $overrides = []): Order
    {
        $package = Package::where('sell_price', '0.99')->firstOrFail();

        return Order::create([
            'order_number' => 'TKH-20250101-0001',
            'game_id' => $package->game_id,
            'package_id' => $package->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            'player_name' => 'Player6789',
            'amount_usd' => '0.99',
            'amount_khr' => 4000,
            'payment_method' => 'bakong',
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
            ...$overrides,
        ]);
    }
}
