<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryReportedLaterException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Orders\FulfillmentService;
use App\Services\Suppliers\TopixSupplierDriver;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

class TopixSupplierDriverTest extends TestCase
{
    use CreatesOrders, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string TOP_UP = '/topix_reseller_topup_api';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
    }

    /**
     * @param  array<string, string|null>  $player
     * @param  array<string, string>  $body
     */
    #[DataProvider('orders')]
    public function test_a_paid_order_is_sent_once_and_waits_for_the_report(string $sku, array $player, array $body): void
    {
        $this->fakeTopix();
        $order = $this->paidOrder($sku, $player);

        $this->assertSame(0, $this->deliver($order));
        $this->deliver($order);

        [$request] = $this->requestsTo(self::TOP_UP);
        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
        $reference = "TOPUKH-{$order->idempotencyKey()}";
        $this->assertSame([...$body, 'reference' => $reference, 'api_key' => 'test-key'], $request->data());
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame(
            ['topix', 'TPX-1', $reference],
            [$order->fulfillment_supplier, $order->fulfillment_ref, $order->fulfillment_request_ref],
        );
        $this->assertDatabaseCount('fulfillment_attempts', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        Bus::assertNothingDispatched();
    }

    /**
     * @return array<string, array{string, array<string, string|null>, array<string, string>}>
     */
    public static function orders(): array
    {
        return [
            'Mobile Legends' => [
                'mlbb:55',
                ['player_id' => '123456789', 'zone_id' => '1234'],
                ['game' => 'mlbb', 'userid' => '123456789', 'serverid' => '1234', 'denom' => '55'],
            ],
            'a pass' => [
                'mlbb:Weekly Elite Pack',
                ['player_id' => '123456789', 'zone_id' => '1234'],
                ['game' => 'mlbb', 'userid' => '123456789', 'serverid' => '1234', 'denom' => 'Weekly Elite Pack'],
            ],
            'Free Fire' => [
                'freefire_sg:100',
                ['player_id' => '1234567890', 'zone_id' => null],
                ['game' => 'freefire_sg', 'userid' => '1234567890', 'denom' => '100'],
            ],
            'Robux' => [
                'robux_viaid:100',
                ['player_id' => 'Builder_KH', 'zone_id' => null],
                ['game' => 'robux_viaid', 'userid' => 'Builder_KH', 'denom' => '100'],
            ],
        ];
    }

    public function test_the_order_is_claimed_before_topix_gets_it(): void
    {
        $order = $this->paidOrder();
        $this->fakeTopix([self::TOP_UP => function () use ($order): PromiseInterface {
            $saved = $order->fresh();
            $this->assertSame('topix', $saved->fulfillment_supplier);
            $this->assertSame("TOPUKH-{$order->idempotencyKey()}", $saved->fulfillment_request_ref);

            return $this->accepted();
        }]);

        $this->deliver($order);

        $this->assertSame('TPX-1', $order->fulfillment_ref);
    }

    /**
     * Only the webhook of Topix or an admin settles it.
     */
    #[DataProvider('unclearAnswers')]
    public function test_after_an_unclear_answer_the_order_is_never_sent_again(PromiseInterface|callable $answer): void
    {
        $this->fakeTopix([self::TOP_UP => $answer]);
        $order = $this->paidOrder();

        $this->assertSame(0, $this->deliver($order));
        $this->assertManualReview($order, 'delivery_unclear', 'topix');
        $this->deliver($order);
        $this->artisan('topix:poll-pending')->expectsOutput('Checked: 0, settled: 0, errors: 0');
        $this->sendTopixWebhook(['order_reference' => $order->fulfillment_request_ref, 'order_status' => 'successful'])->assertStatus(200);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    /**
     * The worker has stopped after the claim, or the answer could not be saved. Topix may have the order.
     */
    public function test_after_a_crash_the_order_is_never_sent_again(): void
    {
        $this->fakeTopix();
        $order = $this->paidOrder();
        $order->update(['status' => OrderStatus::Processing, 'fulfillment_supplier' => 'topix', 'fulfillment_request_ref' => 'REF-1']);

        $this->deliver($order);

        $this->assertSame([], $this->requestsTo(self::TOP_UP));
        $this->assertManualReview($order, 'delivery_unclear', 'topix');
    }

    public function test_an_order_whose_number_could_not_be_saved_is_never_sent_again(): void
    {
        $order = $this->paidOrder();
        $this->fakeTopix();
        Order::updating(fn (Order $changed) => $changed->isDirty('fulfillment_ref') && $changed->fulfillment_ref === 'TPX-1'
            ? throw new \RuntimeException('The database is gone.')
            : null);

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
        $this->assertManualReview($order, 'delivery_unclear', 'topix');
    }

    /**
     * Topix names an order for our reference, but it does not confirm that this order is ours.
     */
    #[DataProvider('unconfirmedOrders')]
    public function test_the_order_of_somebody_else_never_completes_ours(PromiseInterface|callable $tracking): void
    {
        $this->fakeTopix([self::TOP_UP => $this->duplicate(), '/track_order' => $tracking]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
        $this->assertManualReview($order, 'delivery_unclear', 'topix');
        $this->assertStringContainsString('topix names TPX-1', $order->fulfillmentAttempts()->sole()->error_message);
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function unconfirmedOrders(): array
    {
        return [
            'another reference' => [Factory::response(['order_status' => 'successful', 'reference' => 'SOMEBODY-ELSE'])],
            'no reference' => [Factory::response(['order_status' => 'successful'])],
            'no answer' => [Factory::failedConnection()],
        ];
    }

    public function test_a_duplicate_that_is_ours_is_completed(): void
    {
        $this->fakeTopix([self::TOP_UP => $this->duplicate(), '/track_order' => $this->trackedAsOurs('successful')]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, 'TPX-1', 'TPX-1'], [$order->status, $order->supplier_ref, $order->fulfillment_ref]);
    }

    #[DataProvider('unclearAnswers')]
    public function test_an_order_without_any_clear_answer_must_not_be_delivered_by_hand_at_once(PromiseInterface|callable $answer): void
    {
        $this->fakeTopix([self::TOP_UP => $answer]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->status, $order->failure_reason]);
        // Topix has given us no number, so the admin has to look for our reference there.
        $message = $this->messageOf(Bus::dispatched(SendOrderTelegramNotificationJob::class)->sole());
        $this->assertSame(
            [AdminAlert::DeliveryUnclear->title(), $order->order_number, 'delivery_unclear', 'topix', $order->fulfillment_request_ref],
            [$message[1], $message['Order'], $message['Reason'], $message['Supplier'], $message['Supplier ref']],
        );
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function unclearAnswers(): array
    {
        return [
            'timeout' => [Factory::failedConnection('cURL error 28: Operation timed out')],
            'temporary problem' => [Factory::response(['code' => '502', 'message' => 'Try again'], 502)],
            'too many requests' => [Factory::response(['code' => '429', 'message' => 'Slow down'], 429)],
            'status 408' => [Factory::response(['message' => 'Request timeout'], 408)],
            'status 425' => [Factory::response(['message' => 'Too early'], 425)],
            'duplicate without an order' => [Factory::response(['code' => '409', 'message' => 'Duplicate reference'], 409)],
            'not readable' => [Factory::response('<html>Bad gateway</html>')],
            'success without an order' => [Factory::response(['status' => 'success'])],
        ];
    }

    /**
     * Topix had refused the order, and the worker stopped before the order went to an admin. The next job may have another
     * TOPIX_PREFIX, but a late report still has the first reference.
     */
    public function test_after_a_refusal_and_a_crash_the_order_is_never_sent_again(): void
    {
        $this->fakeTopix();
        $order = $this->paidOrder();
        $order->update(['status' => OrderStatus::Processing, 'fulfillment_request_ref' => 'OLD-1']);

        $this->deliver($order);

        $this->assertSame([], $this->requestsTo(self::TOP_UP));
        $this->assertManualReview($order, 'supplier_failed');
        $this->assertSame('OLD-1', $order->fulfillment_request_ref);
    }

    /**
     * Topix refuses the order, and then the database fails once. So the job runs again.
     */
    #[DataProvider('writesAfterARefusal')]
    public function test_after_a_refusal_and_a_database_error_the_order_is_never_sent_again(string $query, string $reason, ?string $supplier): void
    {
        $this->fakeTopix([self::TOP_UP => $this->refusal()]);
        $order = $this->paidOrder();
        $failures = 0;
        DB::connection()->beforeExecuting(function (string $sql) use ($query, &$failures): void {
            if ($failures === 0 && $this->requestsTo(self::TOP_UP) !== [] && str_contains(str_replace(['"', '`'], '', $sql), $query)) {
                $failures++;

                throw new \RuntimeException('The database is gone.');
            }
        });

        $this->deliver($order);

        $this->assertSame(1, $failures);
        [$request] = $this->requestsTo(self::TOP_UP);
        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
        $this->assertSame($request['reference'], $order->fulfillment_request_ref);
        $this->assertManualReview($order, $reason, $supplier);
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function writesAfterARefusal(): array
    {
        return [
            // Nobody has saved the refusal, so an admin has to look at Topix.
            'the claim is not removed' => ['update orders set fulfillment_supplier', 'delivery_unclear', 'topix'],
            'the try is not recorded' => ['insert into fulfillment_attempts', 'supplier_failed', null],
        ];
    }

    /**
     * It is pending or failed at Topix, so the report or the next question settles it.
     */
    #[DataProvider('undeliveredDuplicates')]
    public function test_a_duplicate_that_is_not_delivered_waits_for_the_report(string $status): void
    {
        $this->fakeTopix([self::TOP_UP => $this->duplicate(), '/track_order' => $this->trackedAsOurs($status)]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertSame([OrderStatus::Processing, 'TPX-1'], [$order->status, $order->fulfillment_ref]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function undeliveredDuplicates(): array
    {
        return ['pending' => ['pending'], 'failed' => ['error']];
    }

    public function test_a_refused_order_goes_to_an_admin_without_another_try(): void
    {
        $this->fakeTopix([self::TOP_UP => $this->refusal()]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
        $this->assertManualReview($order, 'supplier_failed');
        $this->assertSame(
            'UNKNOWN: topix answered with status 402 (402: Insufficient balance).',
            $order->fulfillmentAttempts()->sole()->error_message,
        );
    }

    /**
     * The mock reports orders as paid that nobody has paid.
     */
    #[DataProvider('settledStatuses')]
    public function test_a_late_worker_never_sends_an_order_that_is_settled(OrderStatus $status): void
    {
        $this->fakeTopix();
        $order = $this->paidOrder();
        $late = Order::with(['game', 'package'])->findOrFail($order->id);
        $order->update(['status' => $status]);

        $this->assertInstanceOf(PermanentSupplierException::class, $this->tryToFulfill($late));

        $this->assertSame([], $this->requestsTo(self::TOP_UP));
        $this->assertSame([$status, null], [$order->fresh()->status, $order->fresh()->fulfillment_supplier]);
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function settledStatuses(): array
    {
        return [
            'manual review' => [OrderStatus::ManualReview],
            'completed' => [OrderStatus::Completed],
            'failed' => [OrderStatus::Failed],
        ];
    }

    public function test_a_late_worker_does_not_send_an_order_that_topix_has_accepted(): void
    {
        $this->fakeTopix();
        $order = $this->paidOrder();
        $late = Order::with(['game', 'package'])->findOrFail($order->id);

        $this->assertInstanceOf(DeliveryReportedLaterException::class, $this->tryToFulfill($order));
        $this->assertInstanceOf(DeliveryReportedLaterException::class, $this->tryToFulfill($late));

        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
    }

    /**
     * Without the claim, an admin would read that nobody has the order, and would deliver it again.
     */
    public function test_a_late_refusal_keeps_the_claim_of_an_order_that_topix_has_accepted(): void
    {
        $order = $this->paidOrder();
        $this->fakeTopix([self::TOP_UP => function () use ($order): PromiseInterface {
            Order::whereKey($order->id)->update(['fulfillment_ref' => 'TPX-1']);

            return $this->refusal();
        }]);

        $this->assertInstanceOf(PermanentSupplierException::class, $this->tryToFulfill($order));

        $this->assertSame(['topix', 'TPX-1'], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_ref]);
    }

    /**
     * The lock of the job is lost, and a second worker finds the order while the first request is open.
     */
    #[DataProvider('answersToTheFirstWorker')]
    public function test_a_second_worker_never_sends_the_order(bool $isAccepted, ?string $number): void
    {
        $order = $this->paidOrder();
        $this->fakeTopix([self::TOP_UP => function () use ($order, $isAccepted): PromiseInterface {
            $problem = $this->tryToFulfill(Order::with(['game', 'package'])->findOrFail($order->id));
            $this->assertInstanceOf(PermanentSupplierException::class, $problem);
            $this->app->make(FulfillmentService::class)->markSupplierFailed($order, $problem);

            return $isAccepted ? $this->accepted() : $this->refusal();
        }]);

        $this->deliver($order);

        // The admin was told to look at Topix first, and that stays right for both answers.
        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
        $this->assertSame(
            [OrderStatus::ManualReview, 'delivery_unclear', $number],
            [$order->status, $order->failure_reason, $order->fulfillment_ref],
        );
        Bus::assertDispatchedTimes(SendOrderTelegramNotificationJob::class, 1);
    }

    /**
     * @return array<string, array{bool, string|null}>
     */
    public static function answersToTheFirstWorker(): array
    {
        return ['accepted' => [true, 'TPX-1'], 'refused' => [false, null]];
    }

    /**
     * Until our request is answered, a completed order has our own reference instead of the number at Topix.
     */
    public function test_a_report_before_the_answer_is_no_reason_for_an_alert(): void
    {
        $order = $this->paidOrder();
        $this->fakeTopix([self::TOP_UP => function (Request $request): PromiseInterface {
            $this->sendTopixWebhook(['order_reference' => $request['reference'], 'order_status' => 'successful'])->assertStatus(200);

            return $this->accepted();
        }]);

        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, 'topix', 'TPX-1'], [$order->status, $order->fulfillment_supplier, $order->fulfillment_ref]);
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    /**
     * @param  array<string, string>  $payment
     */
    #[DataProvider('mockPayments')]
    public function test_mock_payments_do_not_spend_real_money(array $payment): void
    {
        Exceptions::fake();
        $this->fakeTopix();
        config(['services.topix.allow_mock_payments' => false]);
        $order = $this->paidOrder(player: $payment);

        $this->deliver($order);
        $this->order($order->package)->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertManualReview($order, 'supplier_failed');
        $this->assertStringContainsString('TOPIX_ALLOW_MOCK_PAYMENTS', Exceptions::reported()[0]->getMessage());
        $this->assertSame([], $this->requestsTo(self::TOP_UP));
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function mockPayments(): array
    {
        return [
            'Bakong KHQR' => [[]],
            'ABA Pay' => [['payment_method' => 'aba_khqr', 'qr_string' => 'MOCK-KHQR|TKH-20250101-0001|4000|KHR']],
        ];
    }

    #[TestWith(['anajakpay'])]
    #[TestWith(['aba_khqr'])]
    public function test_an_order_with_a_qr_of_anajakpay_is_delivered_after_a_change_to_the_mock(string $paymentMethod): void
    {
        $this->fakeTopix();
        config(['services.topix.allow_mock_payments' => false]);
        $order = $this->paidOrder(player: ['payment_method' => $paymentMethod]);

        $this->deliver($order);

        $this->assertSame('TPX-1', $order->fresh()->fulfillment_ref);
        $this->assertCount(1, $this->requestsTo(self::TOP_UP));
    }

    public function test_a_customer_can_order_what_topix_offers(): void
    {
        $this->fakeTopix();
        $package = $this->topixPackage();

        $this->order($package)->assertStatus(201);
        $this->order($package)->assertStatus(201);

        // Every customer needs these answers, and Topix allows only 20 of these questions per minute.
        foreach (['/topix_game_fields', '/topix_api_denominations', '/topix_api_balance'] as $path) {
            $this->assertCount(1, $this->requestsTo($path), $path);
        }
        $this->travel(11)->minutes();
        $this->order($package)->assertStatus(201);
        $this->assertCount(2, $this->requestsTo('/topix_api_denominations'));
    }

    /**
     * Redis gives a cached number back as text, and the cache of the tests does not. So the second order of a minute failed
     * only on the real site.
     */
    public function test_a_balance_from_redis_does_not_stop_the_next_order(): void
    {
        $this->fakeTopix();
        Cache::put('topix.balance', '173.14');

        $this->order($this->topixPackage())->assertStatus(201);
    }

    /**
     * @param  array<string, PromiseInterface|callable>  $answers
     */
    #[DataProvider('problemsBeforeThePayment')]
    public function test_nobody_can_pay_for_something_that_topix_cannot_deliver(string $problem, array $answers, string $sku = 'mlbb:55', string $price = '0.99'): void
    {
        Exceptions::fake();
        $this->fakeTopix($answers);
        $package = $this->topixPackage(price: $price);
        $package->update(['primary_sku' => $sku]);

        // A price list that does not answer proves nothing about the product: the customer only learns to try again.
        $code = $problem === 'TIMEOUT' ? 'SUPPLIER_CHECK_UNAVAILABLE' : 'DELIVERY_UNAVAILABLE';

        $this->order($package)->assertStatus(503)->assertJsonPath('error.code', $code);

        $this->assertDatabaseCount('orders', 0);
        $this->assertStringContainsString($problem, Exceptions::reported()[0]->getMessage());
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function problemsBeforeThePayment(): array
    {
        $fields = ['code' => '200', 'info' => ['fields' => ['userid', 'serverid', 'charname'], 'notes' => '']];

        return [
            'placeholder SKU of the seeder' => ['MLBB-DIA-55 is not a product of Topix', [], 'MLBB-DIA-55'],
            'SKU of another game' => ['freefire_sg:100 is not a product of Topix', [], 'freefire_sg:100'],
            'SKU without a denomination' => ['mlbb: is not a product of Topix', [], 'mlbb:'],
            'not offered' => ['does not offer mlbb:56', [], 'mlbb:56'],
            'costs more than our price' => ['asks 0.8 USD', [], 'mlbb:55', '0.79'],
            'needs something that we do not ask for' => ['(charname)', ['/topix_game_fields' => Factory::response($fields)]],
            'no money left' => ['is 0.79 USD', ['/topix_api_balance' => Factory::response(['balance' => 0.79])]],
            'no answer' => ['TIMEOUT', ['/topix_api_denominations' => Factory::failedConnection()]],
        ];
    }

    public function test_the_admin_hears_once_per_hour_that_the_balance_is_too_low(): void
    {
        Exceptions::fake();
        $this->fakeTopix(['/topix_api_balance' => Http::response(['balance' => 0.5])]);
        $package = $this->topixPackage();

        $this->order($package)->assertStatus(503);
        $this->order($package)->assertStatus(503);

        Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::LowSupplierBalance
            && $job->details === ['supplier' => 'topix', 'balance' => '0.5 USD', 'needed' => '0.8 USD']);

        $this->travel(61)->minutes();
        $this->order($package)->assertStatus(503);
        Bus::assertDispatchedTimes(NotifyAdminJob::class, 2);
    }

    /**
     * @param  array<string, string|null>  $player
     */
    private function paidOrder(string $sku = 'mlbb:55', array $player = []): Order
    {
        return $this->createOrder(['status' => OrderStatus::Paid, 'paid_at' => now(), ...$player], $this->topixPackage($sku));
    }

    /**
     * Calls the driver like a worker that has already read the order.
     */
    private function tryToFulfill(Order $order): ?SupplierException
    {
        try {
            $this->app->make(TopixSupplierDriver::class)->fulfill($order);

            return null;
        } catch (SupplierException $e) {
            return $e;
        }
    }

    private function order(Package $package): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => $package->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
        ]);
    }

    private function refusal(): PromiseInterface
    {
        return Http::response(
            ['status' => 'error', 'code' => '402', 'message' => 'Insufficient balance', 'required' => 1.11, 'currency' => 'USD'],
            402,
        );
    }
}
