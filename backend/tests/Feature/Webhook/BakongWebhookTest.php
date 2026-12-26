<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\AdminAlert;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Enums\TransactionStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\Transaction;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BakongWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const string URL = '/webhook/bakong';

    private const string ORDER_NUMBER = 'TKH-20250101-0001';

    private const string SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.bakong.webhook_secret' => self::SECRET,
            'services.supplier.driver' => 'mock',
            'services.telegram.driver' => 'log',
        ]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:01:30');
    }

    #[DataProvider('validAmounts')]
    public function test_a_valid_payment_marks_the_order_paid_and_queues_delivery(int|float $amount, string $currency, string $stored): void
    {
        Queue::fake();
        $order = $this->createOrder();
        $payload = $this->payload(['amount' => $amount, 'currency' => $currency]);

        $this->post(self::URL, $payload)->assertStatus(200)->assertExactJson(['ok' => true]);

        $order->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame('2025-01-01T12:01:30Z', $order->paid_at->toIso8601ZuluString());
        $transaction = Transaction::sole();
        $this->assertTrue($transaction->order->is($order));
        $this->assertSame(TransactionStatus::Verified, $transaction->status);
        $this->assertSame('bakong', $transaction->gateway);
        $this->assertSame(self::ORDER_NUMBER, $transaction->external_ref);
        $this->assertSame($stored, $transaction->amount);
        $this->assertSame($currency, $transaction->currency);
        $this->assertSame($payload['md5_hash'], $transaction->md5_hash);
        $this->assertEquals($payload, $transaction->raw_payload);
        Queue::assertPushedOn('high', FulfillOrderJob::class, fn (FulfillOrderJob $job): bool => $job->order->is($order));
        Queue::assertPushedOn('default', SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->order->is($order)
            && $job->notification === OrderNotification::Payment);
        Queue::assertCount(2);
    }

    /**
     * @return array<string, array{int|float, string, string}>
     */
    public static function validAmounts(): array
    {
        return [
            'USD' => [0.99, 'USD', '0.99'],
            'KHR' => [4000, 'KHR', '4000.00'],
        ];
    }

    public function test_the_signature_is_the_documented_md5(): void
    {
        Queue::fake();
        $this->createOrder();

        $this->postJson(self::URL, [
            ...$this->payload(),
            'md5_hash' => md5('TKH-20250101-0001|0.99|USD|test-webhook-secret'),
        ])->assertStatus(200);
    }

    public function test_a_paid_order_is_delivered_by_the_queue(): void
    {
        $order = $this->createOrder();

        $this->postJson(self::URL, $this->payload())->assertStatus(200);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame('MOCK-SMLE-TKH-20250101-0001', $order->fresh()->supplier_ref);
    }

    public function test_a_repeated_webhook_changes_nothing(): void
    {
        Queue::fake();
        $order = $this->createOrder();

        $this->postJson(self::URL, $this->payload())->assertStatus(200);
        $this->travel(1)->minutes();
        $this->postJson(self::URL, $this->payload())->assertStatus(200)->assertExactJson(['ok' => true]);

        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame('2025-01-01T12:01:30Z', $order->fresh()->paid_at->toIso8601ZuluString());
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
        Queue::assertCount(2);
    }

    public function test_a_bad_signature_is_rejected_and_alerts_the_admin_once_per_minute(): void
    {
        Queue::fake();
        $order = $this->createOrder();
        $payload = $this->payload();
        $tampered = [
            [...$payload, 'md5_hash' => 'def456'],
            [...$payload, 'amount' => 0.01],
            [...$payload, 'currency' => 'KHR'],
        ];

        foreach ($tampered as $body) {
            $this->post(self::URL, $body)
                ->assertStatus(401)
                ->assertExactJson([
                    'error' => ['code' => 'WEBHOOK_INVALID_SIGNATURE', 'message' => 'Invalid webhook signature'],
                ]);
        }

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertAlerted(AdminAlert::InvalidSignature);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    public function test_every_webhook_is_rejected_when_no_secret_is_configured(): void
    {
        Queue::fake();
        $order = $this->createOrder();
        config(['services.bakong.webhook_secret' => null]);

        $this->postJson(self::URL, [...$this->payload(), 'md5_hash' => md5('TKH-20250101-0001|0.99|USD|')])
            ->assertStatus(401);

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
    }

    public function test_an_unknown_order_returns_404_and_alerts_the_admin(): void
    {
        Queue::fake();

        $this->postJson(self::URL, $this->payload(['external_ref' => 'TKH-20250101-9999']))
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'ORDER_NOT_FOUND');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertAlerted(AdminAlert::UnknownOrder, 'TKH-20250101-9999');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidPayloads')]
    public function test_it_returns_400_when_the_payload_shape_is_wrong(array $overrides, string $field): void
    {
        Queue::fake();
        $this->createOrder();

        $this->post(self::URL, array_filter([...$this->payload(), ...$overrides], fn (mixed $value): bool => $value !== null))
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => [$field]]]);

        $this->assertDatabaseCount('transactions', 0);
        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'missing external_ref' => [['external_ref' => null], 'external_ref'],
            'missing amount' => [['amount' => null], 'amount'],
            'zero amount' => [['amount' => 0], 'amount'],
            'too many decimals' => [['amount' => 0.994], 'amount'],
            'other currency' => [['currency' => 'THB'], 'currency'],
            'missing transaction_hash' => [['transaction_hash' => null], 'transaction_hash'],
            'missing md5_hash' => [['md5_hash' => null], 'md5_hash'],
            'bad timestamp' => [['timestamp' => 'not a date'], 'timestamp'],
        ];
    }

    public function test_a_late_payment_on_an_expired_order_goes_to_manual_review(): void
    {
        Queue::fake();
        $order = $this->createOrder();
        $this->travel(31)->minutes();
        $this->getJson('/api/orders/'.self::ORDER_NUMBER)->assertJsonPath('data.failure_reason', 'payment_expired');

        $this->postJson(self::URL, $this->payload())->assertStatus(200)->assertExactJson(['ok' => true]);
        $this->postJson(self::URL, $this->payload())->assertStatus(200);

        $order->refresh();
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame('late_payment', $order->failure_reason);
        $this->assertSame('2025-01-01T12:32:30Z', $order->paid_at->toIso8601ZuluString());
        $this->assertSame(TransactionStatus::LatePayment, Transaction::sole()->status);
        $this->assertAlerted(AdminAlert::LatePayment);
        Queue::assertNotPushed(FulfillOrderJob::class);
        $this->getJson('/api/orders/'.self::ORDER_NUMBER)->assertJsonPath('data.status', 'manual_review');
    }

    public function test_a_late_payment_keeps_the_reason_of_an_order_already_in_review(): void
    {
        Queue::fake();
        $order = $this->createOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed']);

        $this->postJson(self::URL, $this->payload())->assertStatus(200);

        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
        $this->assertSame('supplier_failed', $order->fresh()->failure_reason);
        $this->assertSame(TransactionStatus::LatePayment, Transaction::sole()->status);
        $this->assertAlerted(AdminAlert::LatePayment);
    }

    #[DataProvider('settledStatuses')]
    public function test_a_first_payment_record_on_a_settled_order_is_a_duplicate(OrderStatus $status): void
    {
        Queue::fake();
        $order = $this->createOrder(['status' => $status]);

        $this->postJson(self::URL, $this->payload())->assertStatus(200)->assertExactJson(['ok' => true]);

        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame(TransactionStatus::DuplicatePayment, Transaction::sole()->status);
        $this->assertAlerted(AdminAlert::DuplicatePayment);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function settledStatuses(): array
    {
        return [
            'paid' => [OrderStatus::Paid],
            'processing' => [OrderStatus::Processing],
            'completed' => [OrderStatus::Completed],
        ];
    }

    public function test_paying_the_same_qr_twice_records_the_second_payment(): void
    {
        $order = $this->createOrder();
        $this->postJson(self::URL, $this->payload())->assertStatus(200);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        Queue::fake();
        $second = $this->payload(['transaction_hash' => 'second-payment']);

        $this->postJson(self::URL, $second)->assertStatus(200);
        $this->postJson(self::URL, $second)->assertStatus(200);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseHas('transactions', [
            'external_ref' => self::ORDER_NUMBER.':second-payment',
            'status' => 'duplicate_payment',
        ]);
        $this->assertAlerted(AdminAlert::DuplicatePayment);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    #[DataProvider('wrongAmounts')]
    public function test_a_wrong_amount_is_never_delivered_and_goes_to_manual_review(int|float $amount, string $currency): void
    {
        Queue::fake();
        $order = $this->createOrder();

        $this->postJson(self::URL, $this->payload(['amount' => $amount, 'currency' => $currency]))->assertStatus(200);

        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
        $this->assertSame('amount_mismatch', $order->fresh()->failure_reason);
        $this->assertSame(TransactionStatus::AmountMismatch, Transaction::sole()->status);
        $this->assertAlerted(AdminAlert::AmountMismatch);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    /**
     * @return array<string, array{int|float, string}>
     */
    public static function wrongAmounts(): array
    {
        return [
            'underpaid in USD' => [0.01, 'USD'],
            'USD amount sent as KHR' => [0.99, 'KHR'],
            'overpaid in KHR' => [4100, 'KHR'],
        ];
    }

    public function test_nothing_is_saved_when_the_delivery_cannot_be_queued(): void
    {
        $order = $this->createOrder();
        config(['queue.default' => 'missing']);

        $this->postJson(self::URL, $this->payload())->assertStatus(500);

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_the_route_skips_the_session_and_csrf_middleware(): void
    {
        // Building the kernel registers the middleware groups and aliases on the router.
        $this->app->make(Kernel::class);
        $router = $this->app->make(Router::class);
        $middlewareFor = fn (string $method, string $url): array => $router->gatherRouteMiddleware(
            $router->getRoutes()->match(Request::create($url, $method)),
        );

        $this->assertContains(StartSession::class, $middlewareFor('GET', '/'));
        $this->assertSame([ThrottleRequests::class.':300,1'], $middlewareFor('POST', self::URL));
    }

    private function assertAlerted(AdminAlert $alert, string $orderNumber = self::ORDER_NUMBER): void
    {
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushedOn('default', NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === $alert
            && $job->details['order_number'] === $orderNumber);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        $payload = [
            'external_ref' => self::ORDER_NUMBER,
            'amount' => 0.99,
            'currency' => 'USD',
            'transaction_hash' => 'first-payment',
            'timestamp' => '2025-01-01T12:01:30Z',
            ...$overrides,
        ];
        $payload['md5_hash'] = md5(implode('|', [
            $payload['external_ref'],
            number_format((float) $payload['amount'], 2, '.', ''),
            $payload['currency'],
            self::SECRET,
        ]));

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(array $overrides = []): Order
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail();

        return Order::create([
            'order_number' => self::ORDER_NUMBER,
            'game_id' => $package->game_id,
            'package_id' => $package->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            'player_name' => 'Player6789',
            'amount_usd' => '0.99',
            'amount_khr' => 4000,
            'payment_method' => 'bakong',
            'expires_at' => now()->addMinutes(30),
            'status' => OrderStatus::PendingPayment,
            ...$overrides,
        ]);
    }
}
