<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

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
use App\Services\Payment\PaymentConfirmationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/**
 * What happens to an order when a gateway confirms a payment. The polling and the webhook of AnajakPay both end here.
 */
class PaymentConfirmationServiceTest extends TestCase
{
    use RefreshDatabase;

    private const string ORDER_NUMBER = 'TKH-20250101-0001';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.supplier.driver' => 'mock', 'services.telegram.driver' => 'log']);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:01:30');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('cases')]
    public function test_it_reports_the_case_it_handled(OrderStatus $orderStatus, array $overrides, string $status, string $case): void
    {
        Queue::fake();
        $this->createOrder($orderStatus);

        $this->assertSame(['status' => $status, 'handled_case' => $case], $this->confirm($overrides));
        // Every other case has its own alert, or is not a payment for an order.
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, $case === 'paid' ? 1 : 0);
    }

    /**
     * @return array<string, array{OrderStatus, array<string, mixed>, string, string}>
     */
    public static function cases(): array
    {
        return [
            'paid' => [OrderStatus::PendingPayment, [], 'ok', 'paid'],
            'wrong amount' => [OrderStatus::PendingPayment, ['amount' => '0.01'], 'ok', 'amount_mismatch'],
            'late' => [OrderStatus::Failed, [], 'ok', 'late_payment'],
            'settled order' => [OrderStatus::Completed, [], 'ok', 'duplicate_payment'],
            'unknown order' => [OrderStatus::PendingPayment, ['external_ref' => 'TKH-20250101-9999'], 'not_found', 'unknown_order'],
            'no amount' => [OrderStatus::PendingPayment, ['amount' => null], 'invalid', 'invalid_payload'],
            'zero amount' => [OrderStatus::PendingPayment, ['amount' => 0], 'invalid', 'invalid_payload'],
            'other currency' => [OrderStatus::PendingPayment, ['currency' => 'THB'], 'invalid', 'invalid_payload'],
            'empty transaction hash' => [OrderStatus::PendingPayment, ['transaction_hash' => ''], 'invalid', 'invalid_payload'],
        ];
    }

    public function test_it_tells_a_repeated_confirmation_from_a_second_payment(): void
    {
        Queue::fake();
        $this->createOrder(OrderStatus::PendingPayment);
        $this->confirm();

        $this->assertSame('already_processed', $this->confirm()['handled_case']);
        $this->assertSame('duplicate_payment', $this->confirm(['transaction_hash' => 'second'])['handled_case']);
        $this->assertSame('already_processed', $this->confirm(['transaction_hash' => 'second'])['handled_case']);
        $this->assertDatabaseCount('transactions', 2);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
    }

    #[DataProvider('validAmounts')]
    public function test_a_valid_payment_marks_the_order_paid_and_queues_delivery(int|float $amount, string $currency, string $stored): void
    {
        Queue::fake();
        $order = $this->createOrder(OrderStatus::PendingPayment);

        $this->confirm(['amount' => $amount, 'currency' => $currency]);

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
        $this->assertSame(md5('qr'), $transaction->md5_hash);
        $this->assertEquals($amount, $transaction->raw_payload['amount']);
        $this->assertSame('first', $transaction->raw_payload['transaction_hash']);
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

    public function test_a_paid_order_is_delivered_by_the_queue(): void
    {
        $order = $this->createOrder(OrderStatus::PendingPayment);

        $this->confirm();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame('MOCK-SMLE-TKH-20250101-0001', $order->fresh()->supplier_ref);
    }

    public function test_a_repeated_confirmation_changes_nothing(): void
    {
        Queue::fake();
        $order = $this->createOrder(OrderStatus::PendingPayment);

        $this->confirm();
        $this->travel(1)->minutes();
        $this->confirm();

        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame('2025-01-01T12:01:30Z', $order->fresh()->paid_at->toIso8601ZuluString());
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
        Queue::assertCount(2);
    }

    public function test_an_unknown_order_stores_nothing_and_alerts_the_admin(): void
    {
        Queue::fake();

        $this->confirm(['external_ref' => 'TKH-20250101-9999']);

        $this->assertDatabaseCount('transactions', 0);
        $this->assertAlerted(AdminAlert::UnknownOrder, 'TKH-20250101-9999');
    }

    public function test_a_late_payment_on_an_expired_order_goes_to_manual_review(): void
    {
        Queue::fake();
        $order = $this->createOrder(OrderStatus::Failed, ['failure_reason' => 'payment_expired']);
        $this->travel(31)->minutes();

        $this->assertSame('late_payment', $this->confirm()['handled_case']);
        $this->assertSame('already_processed', $this->confirm()['handled_case']);

        $order->refresh();
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame('late_payment', $order->failure_reason);
        $this->assertSame('2025-01-01T12:32:30Z', $order->paid_at->toIso8601ZuluString());
        $this->assertSame(TransactionStatus::LatePayment, Transaction::sole()->status);
        $this->assertAlerted(AdminAlert::LatePayment);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    /**
     * The customer paid in time, and only we heard about it late.
     */
    public function test_a_payment_made_before_the_expiry_is_delivered_after_it(): void
    {
        Queue::fake();
        $order = $this->createOrder(OrderStatus::Failed, ['failure_reason' => 'payment_expired']);
        $this->travel(31)->minutes();

        $this->assertSame('paid', $this->confirm(['paid_at' => Carbon::parse('2025-01-01 12:20:00')])['handled_case']);

        $this->assertSame([OrderStatus::Paid, null], [$order->fresh()->status, $order->fresh()->failure_reason]);
        $this->assertSame(TransactionStatus::Verified, Transaction::sole()->status);
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    public function test_a_late_payment_keeps_the_reason_of_an_order_already_in_review(): void
    {
        Queue::fake();
        $order = $this->createOrder(OrderStatus::ManualReview, ['failure_reason' => 'supplier_failed']);

        $this->confirm();

        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
        $this->assertSame('supplier_failed', $order->fresh()->failure_reason);
        $this->assertSame(TransactionStatus::LatePayment, Transaction::sole()->status);
        $this->assertAlerted(AdminAlert::LatePayment);
    }

    #[DataProvider('settledStatuses')]
    public function test_a_first_payment_record_on_a_settled_order_is_a_duplicate(OrderStatus $status): void
    {
        Queue::fake();
        $order = $this->createOrder($status);

        $this->confirm();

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
        $order = $this->createOrder(OrderStatus::PendingPayment);
        $this->confirm();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        Queue::fake();

        $this->confirm(['transaction_hash' => 'second-payment']);
        $this->confirm(['transaction_hash' => 'second-payment']);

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
        $order = $this->createOrder(OrderStatus::PendingPayment);

        $this->confirm(['amount' => $amount, 'currency' => $currency]);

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
        $order = $this->createOrder(OrderStatus::PendingPayment);
        config(['queue.default' => 'missing']);
        $error = null;

        try {
            $this->confirm();
        } catch (Throwable $e) {
            $error = $e;
        }

        $this->assertStringContainsString('missing', (string) $error?->getMessage());
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 0);
    }

    private function assertAlerted(AdminAlert $alert, string $orderNumber = self::ORDER_NUMBER): void
    {
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushedOn('default', NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === $alert
            && $job->details['order_number'] === $orderNumber);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{status: string, handled_case: string}
     */
    private function confirm(array $overrides = []): array
    {
        $payload = [
            'external_ref' => self::ORDER_NUMBER,
            'amount' => '0.99',
            'currency' => 'USD',
            'transaction_hash' => 'first',
            'md5_hash' => md5('qr'),
            ...$overrides,
        ];

        return $this->app->make(PaymentConfirmationService::class)->confirm($payload, $payload);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(OrderStatus $status, array $overrides = []): Order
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
            'status' => $status,
            ...$overrides,
        ]);
    }
}
