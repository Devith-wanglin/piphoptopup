<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Enums\TransactionStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use App\Services\Payment\PaymentConfirmationService;
use App\Services\Supplier\MockSmileOneDriver;
use Closure;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use RuntimeException;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesAnajakPay;
use Tests\Support\FakesPayWay;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * From the event to the text in the chat of the admin, with the real database queue and worker.
 */
class SendOrderTelegramNotificationJobTest extends TestCase
{
    use CreatesRobloxOrders, FakesAnajakPay, FakesPayWay, FakesTopix, RefreshDatabase, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useAnajakPay();
        config(['queue.default' => 'database']);
        Bus::fake([NotifyAdminJob::class]);
    }

    public function test_a_paid_order_is_reported_with_everything_that_the_admin_needs(): void
    {
        $this->fakeTelegram();
        $order = $this->pay();

        $jobs = DB::table('jobs')->orderBy('id')->get();
        $this->assertSame(['high', 'default'], $jobs->pluck('queue')->all());
        $this->assertSame(
            [FulfillOrderJob::class, SendOrderTelegramNotificationJob::class],
            $jobs->map(fn (object $job): string => json_decode($job->payload)->displayName)->all(),
        );
        $this->assertSame([], $this->sentMessages());

        $this->travel(5)->seconds();
        $this->assertCount(1, $this->chat());

        $this->assertSame(implode("\n", [
            '<b>💵 [TopUpKH] PAID</b>',
            'Order: <code>TKH-20250101-0001</code>',
            'Package: <code>Mobile Legends: Bang Bang - 56 Diamonds</code>',
            'Player: <code>ProGamerKH</code>',
            'Player ID: <code>123456789</code>',
            'Zone: <code>1234</code>',
            'Amount: <code>0.99 USD / 4,000 KHR</code>',
            'Gateway: <code>AnajakPay</code>',
            'Payment ref: <code>TKH-20250101-0001-abc123</code>',
            'Bakong MD5: <code>'.md5(self::KHQR).'</code>',
        ]), $this->requestsTo('/sendMessage')[0]['text']);
        $this->assertSame('2030-01-01T12:00:05Z', $order->refresh()->telegram_notified_at->toIso8601ZuluString());
        $this->assertNull($order->telegram_fulfillment_notified_at);
    }

    public function test_a_payment_with_aba_pay_is_reported_as_such(): void
    {
        $this->fakeTelegram();
        $this->fakePayWay($this->payWayPayment('APPROVED'));
        $this->abaOrder();

        $this->sendPayWayWebhook()->assertStatus(200);

        $this->assertSame(['ABA Pay (PayWay)'], array_column($this->chat(), 'Gateway'));
    }

    /**
     * @param  Closure(): mixed  $first
     * @param  Closure(): mixed  $second
     */
    #[DataProvider('waysToFindAPayment')]
    public function test_a_payment_that_is_found_twice_is_reported_once(Closure $first, Closure $second): void
    {
        $this->fakeTelegram();
        $meanwhile = [$second];
        $this->fakeAnajakPay(function () use (&$meanwhile): PromiseInterface {
            // The gateway is still answering the first one while the second one finds the same payment.
            array_shift($meanwhile)?->call($this);

            return $this->paymentIs('success');
        });
        $order = $this->anajakPayOrder();

        $first->call($this);
        $this->assertSame([], $meanwhile);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertCount(1, $this->chat());

        $first->call($this);
        $second->call($this);
        $this->assertCount(1, $this->chat());
    }

    /**
     * @return array<string, array{Closure, Closure}>
     */
    public static function waysToFindAPayment(): array
    {
        $webhook = fn () => $this->sendAnajakPayWebhook()->assertStatus(200);
        $polling = fn () => $this->artisan('payments:poll-pending')->run();

        return [
            'webhook twice' => [$webhook, $webhook],
            'polling during the webhook' => [$webhook, $polling],
            'webhook during the polling' => [$polling, $webhook],
        ];
    }

    /**
     * @param  Closure(): Order  $cause
     */
    #[DataProvider('notifications')]
    public function test_the_same_job_twice_sends_one_message(Closure $cause, OrderNotification $notification): void
    {
        $this->fakeTelegram();
        $order = $cause->call($this);
        $loadedBefore = $order->fresh();
        SendOrderTelegramNotificationJob::dispatch($order, $notification);

        $this->assertCount(1, $this->chat());
        $this->assertNotNull($order->fresh()->getAttribute($notification->value));

        // Its order says that no message was sent, because it was read before the other job was finished.
        $this->assertNull($loadedBefore->getAttribute($notification->value));
        $this->app->call([new SendOrderTelegramNotificationJob($loadedBefore, $notification), 'handle']);
        $this->assertCount(1, $this->chat());
    }

    /**
     * @return array<string, array{Closure, OrderNotification}>
     */
    public static function notifications(): array
    {
        return [
            'payment' => [fn (): Order => $this->pay(), OrderNotification::Payment],
            'delivery' => [function (): Order {
                $order = $this->sentOrder();
                $this->report('successful');

                return $order->refresh();
            }, OrderNotification::Delivery],
        ];
    }

    /**
     * The worker of the other job was killed, so nobody gives the lock back.
     */
    public function test_a_job_waits_for_another_job_about_the_same_order_but_not_forever(): void
    {
        $this->fakeTelegram();
        $order = $this->pay();
        $job = new SendOrderTelegramNotificationJob($order, OrderNotification::Delivery);
        [$overlapping] = $job->middleware();
        $this->assertGreaterThan($job->timeout, $overlapping->expiresAfter);
        $this->assertTrue(Cache::lock($overlapping->getLockKey($job), $overlapping->expiresAfter)->get());

        $this->workOnce('default');

        $this->assertSame([], $this->sentMessages());
        $this->assertSame(now()->timestamp + 5, DB::table('jobs')->where('queue', 'default')->sole()->available_at);
        $this->assertNull($order->fresh()->telegram_notified_at);

        $this->assertSame(array_fill(0, 12, 5), $this->work('default'));
        $this->assertCount(1, $this->sentMessages());
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    /**
     * The delivery does not wait for the message, so this is what happens with most orders.
     */
    public function test_a_payment_is_reported_once_although_the_order_changes_at_the_same_time(): void
    {
        $order = $this->pay();
        $this->fakeTelegram(function () use ($order): PromiseInterface {
            $order->fresh()->update(['status' => OrderStatus::Completed, 'failure_reason' => 'changed']);

            return Http::response(['ok' => true]);
        });
        SendOrderTelegramNotificationJob::dispatch($order, OrderNotification::Payment);

        $this->assertCount(1, $this->chat());
    }

    public function test_a_second_payment_does_not_change_the_message_about_the_first(): void
    {
        $this->fakeTelegram();
        $order = $this->createOrder(['qr_string' => 'qr', 'expires_at' => now()->addMinutes(30)]);
        foreach (['hash-1', 'hash-2'] as $hash) {
            $payment = ['external_ref' => $order->order_number, 'amount' => '4000', 'currency' => 'KHR', 'transaction_hash' => $hash, 'md5_hash' => md5($hash)];
            $this->app->make(PaymentConfirmationService::class)->confirm($payment, $payment);
        }

        [$message] = $chat = $this->chat();

        $this->assertCount(1, $chat);
        $this->assertSame(['Bakong KHQR', 'hash-1', md5('hash-1')], [$message['Gateway'], $message['Payment ref'], $message['Bakong MD5']]);
    }

    /**
     * readMessage() checks that Telegram accepts the text.
     */
    public function test_no_name_and_no_error_can_break_a_message(): void
    {
        $text = "_*Dara*_ <b>&lt; \"KH\" & '[a](https://x.test)' ~`x`~ 🎮 ភាសាខ្មែរ </code>";
        $this->fakeTelegram();
        config(['app.name' => $text]);
        $order = $this->pay(['player_name' => $text, 'player_id' => $text, 'zone_id' => $text]);
        $order->package->update(['name' => $text]);
        $order->transactions()->sole()->update(['raw_payload' => ['transaction_hash' => $text]]);
        $order->update(['fulfillment_supplier' => $text, 'fulfillment_ref' => $text]);
        foreach (['An older error', $text] as $error) {
            $order->fulfillmentAttempts()->create(['method' => 'api_direct', 'status' => FulfillmentAttemptStatus::Failed, 'error_message' => $error]);
        }
        $order->fulfillmentAttempts()->create(['method' => 'api_direct', 'status' => FulfillmentAttemptStatus::Success]);
        $this->app->make(FulfillmentService::class)->markSupplierFailed($order);

        [$paid, $unclear] = $this->chat();

        $this->assertSame(["💵 [{$text}] PAID", "⚠️ [{$text}] DELIVERY UNCLEAR"], [$paid[0], $unclear[0]]);
        $this->assertSame(["Mobile Legends: Bang Bang - {$text}", $paid['Package']], [$paid['Package'], $unclear['Package']]);
        foreach (['Player', 'Player ID', 'Zone', 'Payment ref'] as $label) {
            $this->assertSame($text, $paid[$label], $label);
        }
        foreach (['Player', 'Player ID', 'Zone', 'Supplier', 'Supplier ref', 'Error'] as $label) {
            $this->assertSame($text, $unclear[$label], $label);
        }
    }

    /**
     * Telegram says it more often than the job may fail, because waiting is not a failure.
     *
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('rateLimits')]
    public function test_the_job_waits_as_long_as_telegram_says(array $answer, int $seconds): void
    {
        $this->fakeTelegram(Http::sequence(array_fill(0, 6, Http::response($answer, 429)))->push(['ok' => true]));
        $order = $this->pay();
        Log::spy();

        $this->workOnce('default');

        $this->assertCount(1, $this->requestsTo('/sendMessage'));
        $this->assertSame(now()->timestamp + $seconds, DB::table('jobs')->where('queue', 'default')->sole()->available_at);
        $this->assertNull($order->fresh()->telegram_notified_at);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $event, array $context): bool => $event === 'telegram.rate_limited' && $context['retry_after'] === $seconds,
        );

        $this->assertSame(array_fill(0, 6, $seconds), $this->work('default'));
        $this->assertCount(7, $this->requestsTo('/sendMessage'));
        $this->assertNotNull($order->fresh()->telegram_notified_at);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function rateLimits(): array
    {
        return [
            '17 seconds' => [['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 17]], 17],
            'no time' => [['ok' => false, 'error_code' => 429], 30],
            'no seconds' => [['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 0]], 30],
        ];
    }

    #[DataProvider('longOutages')]
    public function test_a_message_survives_an_outage_of_twenty_minutes(int $failedTries, bool $isSent): void
    {
        // The driver sends each of them 3 times.
        $this->fakeTelegram(Http::sequence(array_fill(0, $failedTries * 3, Http::response('', 500)))->push(['ok' => true]));
        $order = $this->pay();

        $this->assertSame([0, 10, 60, 300, 900], $this->work('default'));

        $this->assertSame($isSent, $order->fresh()->telegram_notified_at !== null);
        $this->assertDatabaseCount('failed_jobs', $isSent ? 0 : 1);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function longOutages(): array
    {
        return ['Telegram works again' => [4, true], 'Telegram stays down' => [5, false]];
    }

    /**
     * @param  Closure(Order): mixed  $deliver
     */
    #[DataProvider('deliveries')]
    public function test_a_delivered_order_is_reported_with_the_reference_of_the_supplier(Closure $deliver): void
    {
        $this->fakeTelegram();
        $order = $this->sentOrder();

        $deliver->call($this, $order);

        $this->assertSame([[
            '✅ [TopUpKH] DELIVERED',
            'Order' => 'TKH-20250101-0001',
            'Package' => 'Mobile Legends: Bang Bang - Package mlbb:55',
            'Player' => 'ProGamerKH',
            'Player ID' => '123456789',
            'Zone' => '1234',
            'Supplier' => 'topix',
            'Supplier ref' => 'TPX-1',
        ]], $this->chat());
        $this->assertNotNull($order->fresh()->telegram_fulfillment_notified_at);
        $this->assertNull($order->fresh()->telegram_notified_at);
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    /**
     * @return array<string, array{Closure}>
     */
    public static function deliveries(): array
    {
        return [
            'by the job' => [function (Order $order): void {
                $order->update(['status' => OrderStatus::Paid, 'fulfillment_supplier' => null, 'fulfillment_ref' => null, 'fulfillment_request_ref' => null]);
                $this->fakeTopix(['/topix_reseller_topup_api' => $this->duplicate(), '/track_order' => $this->trackedAsOurs('successful')]);
                $this->deliver($order);
            }],
            'by the webhook' => [fn () => $this->report('successful')],
            'by the polling' => [function (): void {
                $this->fakeTopix(['/track_order' => $this->tracked('successful')]);
                $this->artisan('topix:poll-pending')->assertSuccessful();
            }],
        ];
    }

    /**
     * @param  Closure(Order): mixed  $fail
     * @param  array<string, string>  $details
     */
    #[DataProvider('failures')]
    public function test_a_failed_delivery_says_what_went_wrong_and_what_to_do(Closure $fail, string $title, AdminAlert $advice, array $details): void
    {
        $this->fakeTelegram();
        $order = $this->sentOrder();

        $fail->call($this, $order);

        $this->assertSame([[
            $title,
            $advice->title(),
            'Order' => 'TKH-20250101-0001',
            'Package' => 'Mobile Legends: Bang Bang - Package mlbb:55',
            'Player' => 'ProGamerKH',
            'Player ID' => '123456789',
            'Zone' => '1234',
            'Amount' => '0.99 USD / 4,000 KHR',
            'Supplier' => 'topix',
            'Supplier ref' => 'TPX-1',
            ...$details,
        ]], $this->chat());
        $this->assertNotNull($order->fresh()->telegram_fulfillment_notified_at);
        // Two messages about one event would look like two problems.
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    /**
     * @return array<string, array{Closure, string, AdminAlert, array<string, string>}>
     */
    public static function failures(): array
    {
        return [
            'the webhook says that it failed' => [
                fn () => $this->report('error', 'Invalid player'),
                '❌ [TopUpKH] FAILED',
                AdminAlert::DeliveryFailed,
                ['Status' => 'failed', 'Reason' => 'supplier_failed', 'Error' => 'UNKNOWN: Topix could not deliver the order (error: Invalid player).'],
            ],
            'the polling finds that it was cancelled' => [
                function (): void {
                    $this->fakeTopix(['/track_order' => $this->tracked('cancelled')]);
                    $this->artisan('topix:poll-pending')->assertSuccessful();
                },
                '❌ [TopUpKH] FAILED',
                AdminAlert::DeliveryFailed,
                ['Status' => 'failed', 'Reason' => 'supplier_failed', 'Error' => 'UNKNOWN: Topix could not deliver the order (cancelled: Sorry).'],
            ],
            'nobody knows' => [
                fn () => $this->waitTooLong(),
                '⚠️ [TopUpKH] DELIVERY UNCLEAR',
                AdminAlert::DeliveryUnclear,
                ['Status' => 'manual_review', 'Reason' => 'delivery_unclear', 'Error' => 'TIMEOUT: Topix has not delivered TPX-1 yet.'],
            ],
        ];
    }

    public function test_a_failure_without_a_supplier_asks_for_a_manual_review(): void
    {
        config(['services.roblox.pin_driver' => 'stock']);
        $this->fakeTelegram();
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        $this->assertSame([[
            '❌ [TopUpKH] FAILED',
            AdminAlert::ManualReview->title(),
            'Order' => 'TKH-20250101-0001',
            'Package' => 'Roblox - $10 Gift Card',
            'Player' => 'Builder_KH',
            'Player ID' => 'Builder_KH',
            'Amount' => '10.79 USD / 4,000 KHR',
            'Status' => 'manual_review',
            'Reason' => 'out_of_stock',
            'Error' => $order->fulfillmentAttempts()->sole()->error_message,
        ]], $this->chat());
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    #[DataProvider('laterResults')]
    public function test_a_later_result_of_an_unclear_delivery_is_reported_too(string $status, string $title): void
    {
        $this->fakeTelegram();
        $this->sentOrder();
        $this->waitTooLong();
        $this->assertSame(['⚠️ [TopUpKH] DELIVERY UNCLEAR'], array_column($this->chat(), 0));

        $this->report($status);
        $this->report($status);

        $this->assertSame(['⚠️ [TopUpKH] DELIVERY UNCLEAR', $title], array_column($this->chat(), 0));
    }

    #[DataProvider('laterResults')]
    public function test_a_result_that_comes_while_a_message_is_being_sent_is_reported_too(string $status, string $title): void
    {
        $reports = [$status];
        $this->fakeTelegram(function () use (&$reports): PromiseInterface {
            foreach (array_splice($reports, 0) as $status) {
                $this->report($status);
            }

            return Http::response(['ok' => true]);
        });
        $order = $this->sentOrder();
        $this->waitTooLong();

        $this->assertSame(['⚠️ [TopUpKH] DELIVERY UNCLEAR', $title], array_column($this->chat(), 0));
        $this->assertNotNull($order->fresh()->telegram_fulfillment_notified_at);
    }

    /**
     * After a refusal, the order still waits for an admin, and only its failure_reason is new.
     *
     * @return array<string, array{string, string}>
     */
    public static function laterResults(): array
    {
        return ['delivered' => ['successful', '✅ [TopUpKH] DELIVERED'], 'refused' => ['error', '❌ [TopUpKH] FAILED']];
    }

    /**
     * The supplier needs time to answer, and the order can get another result before. The admin already has a message about it.
     *
     * @param  list<string>  $titles
     */
    #[DataProvider('resultsBeforeTheAnswer')]
    public function test_a_delivery_after_another_result_is_reported_unless_it_is_the_same(OrderStatus $status, array $titles): void
    {
        $this->fakeTelegram();
        $order = $this->createOrder(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        $this->mock(MockSmileOneDriver::class, function (MockInterface $mock) use ($order, $status): void {
            $mock->shouldReceive('fulfill')->once()->andReturnUsing(function () use ($order, $status): array {
                $order->fresh()->update(['status' => $status, 'telegram_fulfillment_notified_at' => now()]);

                return ['success' => true, 'supplier_ref' => 'REF-1'];
            });
        });

        $this->deliver($order);

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame($titles, array_column($this->chat(), 0));
        $this->assertNotNull($order->fresh()->telegram_fulfillment_notified_at);
    }

    /**
     * @return array<string, array{OrderStatus, list<string>}>
     */
    public static function resultsBeforeTheAnswer(): array
    {
        return [
            'an admin has it' => [OrderStatus::ManualReview, ['✅ [TopUpKH] DELIVERED']],
            'the supplier has already reported it' => [OrderStatus::Completed, []],
        ];
    }

    /**
     * With the sync queue, everything runs inside of the webhook. So an exception that is not caught shows up there.
     */
    #[DataProvider('outages')]
    public function test_an_outage_of_telegram_stops_neither_the_payment_nor_the_delivery(PromiseInterface|callable $answer): void
    {
        config(['queue.default' => 'sync']);
        $this->fakeTelegram($answer);

        $order = $this->pay();

        $this->assertNotEmpty($this->requestsTo('/sendMessage'));
        $this->assertSame([OrderStatus::Completed, null], [$order->status, $order->failure_reason]);
        $this->assertSame([null, null], [$order->telegram_notified_at, $order->telegram_fulfillment_notified_at]);
        $this->assertSame(TransactionStatus::Verified, $order->transactions()->sole()->status);
        $this->assertSame(FulfillmentAttemptStatus::Success, $order->fulfillmentAttempts()->sole()->status);
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function outages(): array
    {
        return [
            'server error' => [Factory::response('', 500)],
            'no connection' => [Factory::failedConnection()],
            'too many requests' => [Factory::response(['parameters' => ['retry_after' => 17]], 429)],
        ];
    }

    public function test_a_broken_queue_stops_neither_the_payment_nor_the_delivery(): void
    {
        Bus::fake([FulfillOrderJob::class]);
        config(['queue.default' => 'missing']);

        $order = $this->pay();

        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame(TransactionStatus::Verified, $order->transactions()->sole()->status);
        Bus::assertDispatchedTimes(FulfillOrderJob::class, 1);

        $this->app->make(FulfillmentService::class)->fulfill($order);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);

        $failed = $this->createOrder(['status' => OrderStatus::Processing]);
        $this->app->make(FulfillmentService::class)->markSupplierFailed($failed);
        $this->assertSame(OrderStatus::ManualReview, $failed->fresh()->status);
    }

    public function test_a_payment_that_is_rolled_back_is_not_reported(): void
    {
        // Unlike the queue in the database, this one is not rolled back too. Nor is Redis on the server.
        Queue::fake();
        $this->fakeAnajakPay($this->paymentIs('success'));
        $order = $this->anajakPayOrder();

        try {
            DB::transaction(function (): never {
                $this->sendAnajakPayWebhook()->assertStatus(200);

                throw new RuntimeException('The database is gone.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertNotPushed(SendOrderTelegramNotificationJob::class);
    }

    public function test_without_order_alerts_only_a_failed_delivery_is_reported(): void
    {
        $this->fakeTelegram();
        config(['services.telegram.order_alerts' => false]);

        $paid = $this->pay();
        $this->work('high');
        $this->assertSame(OrderStatus::Completed, $paid->fresh()->status);
        $this->assertSame([], $this->chat());

        $this->sentOrder();
        $this->report('successful');
        $this->assertSame([], $this->chat());

        $this->sentOrder(['fulfillment_request_ref' => 'REF-2']);
        $this->report('error', reference: 'REF-2');
        $this->assertSame(['❌ [TopUpKH] FAILED'], array_column($this->chat(), 0));
    }

    #[WithEnvironmentVariable('TELEGRAM_ORDER_ALERTS_ENABLED', 'false')]
    public function test_order_alerts_are_on_until_the_env_file_turns_them_off(): void
    {
        $isOn = fn (): bool => (require config_path('services.php'))['telegram']['order_alerts'];

        $this->assertFalse($isOn());

        // PHPUnit puts the variable back.
        unset($_ENV['TELEGRAM_ORDER_ALERTS_ENABLED']);
        putenv('TELEGRAM_ORDER_ALERTS_ENABLED');
        $this->assertTrue($isOn());
    }

    /**
     * The log driver writes the whole message into the log, so this looks at both.
     */
    public function test_the_code_of_a_gift_card_is_in_no_message_and_in_no_log(): void
    {
        $this->useTopix();
        Bus::fake([NotifyAdminJob::class]);
        config(['services.telegram.driver' => 'log']);
        $this->fakeTopix(['/track_order' => $this->tracked('successful', extra: ['voucher' => 'ABCD-1234-5678'])]);
        $order = $this->createOrder([
            'player_id' => 'Builder_KH',
            'zone_id' => null,
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
            // Older orders have their code here.
            'delivered_pin' => 'WXYZ-8765-4321',
        ], $this->topixPackage('RBX-PIN-50 Robux'));
        $logs = $this->recordLogs();

        $this->deliver($order);
        $this->work('default');

        $this->assertSame('ABCD-1234-5678', $order->pinCode->code);
        $this->assertNotNull($order->fresh()->telegram_fulfillment_notified_at);
        $logs = implode("\n", (array) $logs);
        $this->assertStringContainsString('DELIVERED', $logs);
        foreach (['1234-5678', '8765-4321', $order->public_token] as $secret) {
            $this->assertStringNotContainsString($secret, $logs);
        }
    }

    /**
     * No test may reach the real Telegram. Call this before anything is sent, because Http::fake() forgets the requests that
     * were recorded before.
     */
    private function fakeTelegram(PromiseInterface|ResponseSequence|callable|null $answer = null): void
    {
        config([
            'app.name' => 'TopUpKH',
            'services.telegram.driver' => 'real',
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.admin_chat_id' => '42',
        ]);
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => $answer ?? Http::response(['ok' => true])]);
    }

    /**
     * Sends what is waiting in the queue, and reads the whole chat.
     *
     * @return list<array<int|string, string>> see readMessage()
     */
    private function chat(): array
    {
        $this->work('default');

        return $this->sentMessages();
    }

    /**
     * @return list<array<int|string, string>> see readMessage()
     */
    private function sentMessages(): array
    {
        return array_map(function (Request $request): array {
            $this->assertSame(['42', 'HTML'], [$request['chat_id'], $request['parse_mode']]);

            return $this->readMessage($request['text']);
        }, $this->requestsTo('/sendMessage'));
    }

    /**
     * A customer pays, and AnajakPay sends its webhook.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function pay(array $attributes = []): Order
    {
        $this->fakeAnajakPay($this->paymentIs('success'));
        $order = $this->anajakPayOrder(attributes: $attributes);
        $this->sendAnajakPayWebhook()->assertStatus(200);

        return $order->refresh();
    }

    /**
     * An order that Topix has accepted.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function sentOrder(array $attributes = []): Order
    {
        $this->useTopix();
        // useTopix() also fakes the job of this test.
        Bus::fake([NotifyAdminJob::class]);

        return $this->createOrder([
            'status' => OrderStatus::Processing,
            'paid_at' => now(),
            'fulfillment_supplier' => 'topix',
            'fulfillment_ref' => 'TPX-1',
            'fulfillment_request_ref' => 'REF-1',
            ...$attributes,
        ], $this->topixPackage());
    }

    private function report(string $status, string $message = 'Order processed', string $reference = 'REF-1'): void
    {
        $this->sendTopixWebhook(['order_reference' => $reference, 'order_status' => $status, 'message' => $message])->assertStatus(200);
    }

    /**
     * Topix does not say in time what became of the order, so an admin has to look at it.
     */
    private function waitTooLong(): void
    {
        $this->fakeTopix(['/track_order' => $this->tracked('pending')]);
        $this->travel(21)->minutes();
        $this->artisan('topix:poll-pending')->assertSuccessful();
    }
}
