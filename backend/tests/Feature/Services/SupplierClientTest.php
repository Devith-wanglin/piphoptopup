<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Orders\FulfillmentService;
use App\Services\Supplier\SupplierClient;
use Closure;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\RunsLiveCode;
use Tests\Support\RunsTwoWorkers;
use Tests\TestCase;

/**
 * What the tests of the adapters cannot see from the outside.
 */
class SupplierClientTest extends TestCase
{
    use CreatesOrders, RefreshDatabase, RunsLiveCode, RunsTwoWorkers;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.nexus.api_key' => 'test-key',
            'services.fazercards.api_key' => 'test-key',
            'services.topix.api_key' => 'test-key',
            'services.smileone' => [
                'base_url' => 'https://smile-one.test/br',
                'uid' => '100',
                'email' => 'shop@example.com',
                'api_key' => 'test-key',
            ],
        ]);
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * FulfillOrderJob may run for 60 seconds, so all requests of one try must fit into that time.
     */
    public function test_an_order_gets_more_time_than_a_question_and_no_redirect_is_followed(): void
    {
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen): PromiseInterface {
            $seen[$request->method()] = [$options['connect_timeout'], $options['timeout'], $options['allow_redirects']];

            return Http::response(['id' => 'REF-1']);
        });

        $this->client()->get('nexus', '/products');
        $this->send('nexus', $this->processingOrder());

        $this->assertSame(['GET' => [5, 10, false], 'POST' => [5, 25, false]], $seen);
    }

    /**
     * Both workers have read the order before one of them sends it.
     */
    #[DataProvider('claims')]
    public function test_a_second_worker_does_not_send_an_order_twice(string $firstSupplier, string $secondSupplier): void
    {
        $order = $this->processingOrder();
        Order::whereKey($order->id)->update(['fulfillment_supplier' => $firstSupplier]);
        $this->assertNull($order->fulfillment_supplier);

        try {
            $this->send($secondSupplier, $order);
            $this->fail('The order was sent.');
        } catch (PermanentSupplierException $e) {
            $this->assertSame("UNKNOWN: this order was already sent to {$firstSupplier}, so it is not sent again.", $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame($firstSupplier, $order->fresh()->fulfillment_supplier);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function claims(): array
    {
        return [
            'no idempotency key' => ['smileone', 'smileone'],
            'another supplier' => ['nexus', 'smileone'],
            'another supplier with idempotency keys' => ['smileone', 'nexus'],
        ];
    }

    public function test_the_claim_is_saved_before_the_request(): void
    {
        $order = $this->processingOrder();
        Http::fake(function () use ($order): PromiseInterface {
            $this->assertSame('nexus', $order->fresh()->fulfillment_supplier);

            return Http::response(['id' => 'REF-1']);
        });

        $this->send('nexus', $order);

        $this->assertSame('REF-1', $order->fresh()->fulfillment_ref);
        Http::assertSentCount(1);
    }

    /**
     * No other worker and no admin may wait for the answer of a supplier.
     */
    public function test_no_database_lock_is_open_during_the_request(): void
    {
        $order = $this->processingOrder();
        $before = DB::transactionLevel();
        Http::fake(function () use ($before): PromiseInterface {
            $this->assertSame($before, DB::transactionLevel());

            return Http::response(['id' => 'REF-1']);
        });

        $this->send('nexus', $order);

        Http::assertSentCount(1);
    }

    /**
     * An admin may be delivering the order by hand, or may have paid the money back.
     */
    #[DataProvider('lateWorkers')]
    public function test_a_late_worker_never_sends_an_order_that_is_settled(string $supplier, OrderStatus $status, ?string $claim): void
    {
        $order = $this->processingOrder();
        Order::whereKey($order->id)->update(['status' => $status, 'fulfillment_supplier' => $claim]);

        try {
            $this->send($supplier, $order);
            $this->fail('The order was sent.');
        } catch (PermanentSupplierException $e) {
            $this->assertSame(
                "UNKNOWN: order {$order->order_number} is already {$status->value}, so it is not sent to {$supplier}.",
                $e->getMessage(),
            );
        }

        Http::assertNothingSent();
        $this->assertSame([$status, $claim], [$order->fresh()->status, $order->fresh()->fulfillment_supplier]);
    }

    /**
     * @return iterable<string, array{string, OrderStatus, string|null}>
     */
    public static function lateWorkers(): iterable
    {
        foreach (['nexus', 'fazercards', 'smileone', 'topix'] as $supplier) {
            foreach ([OrderStatus::ManualReview, OrderStatus::Completed, OrderStatus::Failed] as $status) {
                yield "{$supplier}, {$status->value}" => [$supplier, $status, null];
                yield "{$supplier}, {$status->value}, sent before" => [$supplier, $status, $supplier];
            }
        }
    }

    #[DataProvider('suppliersWithKeys')]
    public function test_a_late_refusal_keeps_the_claim_of_an_accepted_order(string $supplier): void
    {
        $order = $this->processingOrder();
        Http::fake(function () use ($order): PromiseInterface {
            Order::whereKey($order->id)->update(['fulfillment_ref' => 'REF-1']);

            return Http::response(['code' => 'refused'], 422);
        });

        try {
            $this->send($supplier, $order);
            $this->fail('The refusal was ignored.');
        } catch (PermanentSupplierException) {
        }

        $this->assertSame([$supplier, 'REF-1'], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_ref]);
    }

    #[DataProvider('suppliersWithKeys')]
    public function test_an_order_that_another_worker_got_accepted_is_not_sent_again(string $supplier): void
    {
        $order = $this->processingOrder();
        Order::whereKey($order->id)->update(['fulfillment_supplier' => $supplier, 'fulfillment_ref' => 'REF-1']);

        try {
            $this->send($supplier, $order);
            $this->fail('The order was sent.');
        } catch (DeliveryPendingException) {
        }

        Http::assertNothingSent();
        // With the reference, the next try asks for the status.
        $this->assertSame('REF-1', $order->fulfillment_ref);
    }

    /**
     * The first request is refused and removes the claim, while the same order of the second worker is accepted.
     */
    #[DataProvider('suppliersWithKeys')]
    public function test_an_order_that_is_accepted_after_a_refusal_keeps_its_supplier(string $supplier): void
    {
        $order = $this->processingOrder();

        $this->sendTwice($supplier, $order, Http::response(['id' => 'REF-1']));

        $order->refresh();
        $this->assertSame([$supplier, 'REF-1', OrderStatus::Processing], [$order->fulfillment_supplier, $order->fulfillment_ref, $order->status]);
        $keys = Http::recorded()->map(fn (array $pair): array => $pair[0]->header('Idempotency-Key'));
        $this->assertCount(2, $keys);
        $this->assertCount(1, $keys->unique());
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    /**
     * The job of the first worker ends while the second request is still open. The admin must not read that nobody has
     * the order.
     */
    #[DataProvider('suppliersWithKeys')]
    public function test_a_refused_order_is_unclear_while_a_repeat_is_open(string $supplier): void
    {
        $order = $this->processingOrder();

        $this->sendTwice($supplier, $order, Http::response(['id' => 'REF-1']), function () use ($order): void {
            $this->app->make(FulfillmentService::class)->markSupplierFailed($order);
            $this->assertSame('delivery_unclear', $order->fresh()->failure_reason);
            Bus::assertDispatchedTimes(SendOrderTelegramNotificationJob::class, 1);
        });

        $order->refresh();
        $this->assertSame([$supplier, 'REF-1'], [$order->fulfillment_supplier, $order->fulfillment_ref]);
        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->status, $order->failure_reason]);
        // That message was already right.
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    #[DataProvider('settledStatuses')]
    public function test_the_admin_hears_when_a_settled_order_is_accepted_after_all(OrderStatus $status): void
    {
        $order = $this->processingOrder();

        $this->sendTwice('nexus', $order, Http::response(['id' => 'REF-1']), fn () => Order::whereKey($order->id)->update(['status' => $status]));

        $order->refresh();
        $this->assertSame([$status, 'nexus', 'REF-1'], [$order->status, $order->fulfillment_supplier, $order->fulfillment_ref]);
        $this->assertAlertedOnce('nexus', 'REF-1');
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function settledStatuses(): array
    {
        return ['completed by hand' => [OrderStatus::Completed], 'money paid back' => [OrderStatus::Failed]];
    }

    /**
     * Nobody knows whether the second request has arrived, so the order must not look as if nobody had it.
     */
    #[DataProvider('suppliersWithKeys')]
    public function test_a_repeat_without_an_answer_brings_the_claim_back(string $supplier): void
    {
        $order = $this->processingOrder();

        $this->sendTwice($supplier, $order, Http::failedConnection());

        $this->assertSame([$supplier, null], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_ref]);
    }

    /**
     * The other way round: the repeat ends first, and the refusal of the first request comes after it.
     */
    #[DataProvider('unclearAnswers')]
    public function test_a_refusal_keeps_the_claim_after_an_unclear_repeat(string $supplier, Closure $unclear): void
    {
        $order = $this->processingOrder();
        Http::fake($this->openRequest());
        $send = fn () => $this->send($supplier, Order::findOrFail($order->id));

        [, $refusal] = $this->answerInTurn($send, $unclear, $send, Http::response(['code' => 'refused'], 422), firstEndsLast: true);
        $this->app->make(FulfillmentService::class)->markSupplierFailed($order, $refusal);

        $order->refresh();
        $this->assertInstanceOf(PermanentSupplierException::class, $refusal);
        $this->assertSame(
            [OrderStatus::ManualReview, 'delivery_unclear', $supplier, null],
            [$order->status, $order->failure_reason, $order->fulfillment_supplier, $order->fulfillment_ref],
        );
    }

    /**
     * @return iterable<string, array{string, Closure}>
     */
    public static function unclearAnswers(): iterable
    {
        foreach (['nexus', 'fazercards'] as $supplier) {
            yield "{$supplier}, no answer" => [$supplier, Factory::failedConnection()];
            yield "{$supplier}, status 500" => [$supplier, fn (): PromiseInterface => Factory::response([], 500)];
            yield "{$supplier}, no number" => [$supplier, fn (): PromiseInterface => Factory::response(['status' => 'ok'])];
        }
    }

    #[DataProvider('suppliersWithKeys')]
    public function test_a_refusal_keeps_the_claim_after_an_accepted_repeat(string $supplier): void
    {
        $order = $this->processingOrder();
        Http::fake($this->openRequest());
        $send = fn () => $this->send($supplier, Order::findOrFail($order->id));

        $this->answerInTurn($send, Http::response(['id' => 'REF-1']), $send, Http::response(['code' => 'refused'], 422), firstEndsLast: true);

        $this->assertSame([$supplier, 'REF-1'], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_ref]);
    }

    public function test_two_different_numbers_keep_the_first_one(): void
    {
        $order = $this->processingOrder();
        Bus::fake([NotifyAdminJob::class]);
        Http::fake($this->openRequest());
        $send = fn () => $this->send('nexus', Order::findOrFail($order->id));

        [, $error] = $this->answerInTurn($send, Http::response(['id' => 'REF-1']), $send, Http::response(['id' => 'REF-2']));

        $this->assertInstanceOf(PermanentSupplierException::class, $error);
        $this->assertSame(['nexus', 'REF-1'], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_ref]);
        $this->assertAlertedOnce('nexus', 'REF-2');
    }

    /**
     * Each worker knows only its own answer, so nobody can say that both were refused. An admin has to look.
     */
    #[DataProvider('suppliersWithKeys')]
    public function test_two_refusals_at_the_same_time_are_unclear(string $supplier): void
    {
        $order = $this->processingOrder();

        [, $refusal] = $this->sendTwice($supplier, $order, Http::response(['code' => 'refused'], 422));
        $this->app->make(FulfillmentService::class)->markSupplierFailed($order, $refusal);

        $order->refresh();
        $this->assertSame(
            [OrderStatus::ManualReview, 'delivery_unclear', $supplier],
            [$order->status, $order->failure_reason, $order->fulfillment_supplier],
        );
    }

    #[DataProvider('suppliersWithKeys')]
    public function test_two_refusals_one_after_the_other_leave_no_claim(string $supplier): void
    {
        $order = $this->processingOrder();
        Http::fake(fn (): PromiseInterface => Http::response(['code' => 'refused'], 422));

        foreach (range(1, 2) as $ignored) {
            try {
                $this->send($supplier, Order::findOrFail($order->id));
                $this->fail('The refusal was ignored.');
            } catch (PermanentSupplierException) {
                $this->assertSame([null, null], [$order->fresh()->fulfillment_supplier, $order->fresh()->failure_reason]);
            }
        }
    }

    /**
     * A repeat marks the order as unclear only until it is delivered.
     */
    public function test_a_delivered_repeat_leaves_no_reason(): void
    {
        $order = $this->processingOrder(['fulfillment_supplier' => 'nexus']);
        $this->client()->claim('nexus', $order);
        $this->assertSame('delivery_unclear', $order->failure_reason);

        $this->assertTrue($this->app->make(FulfillmentService::class)->completeReported($order));

        $this->assertSame([OrderStatus::Completed, null], [$order->fresh()->status, $order->fresh()->failure_reason]);
    }

    /**
     * The order already has a PIN from our stock. That record stays, and the admin hears about the second delivery.
     */
    public function test_a_late_acceptance_does_not_replace_another_delivery(): void
    {
        $order = $this->processingOrder();

        [, $error] = $this->sendTwice('fazercards', $order, Http::response(['id' => 'REF-1']), fn () => Order::whereKey($order->id)->update([
            'status' => OrderStatus::Completed, 'fulfillment_supplier' => 'stock', 'fulfillment_ref' => 'PIN-5',
        ]));

        $this->assertInstanceOf(PermanentSupplierException::class, $error);
        $order->refresh();
        $this->assertSame(['stock', 'PIN-5', OrderStatus::Completed], [$order->fulfillment_supplier, $order->fulfillment_ref, $order->status]);
        $this->assertAlertedOnce('fazercards', 'REF-1');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function suppliersWithKeys(): array
    {
        return ['The Nexus' => ['nexus'], 'FazerCards' => ['fazercards']];
    }

    #[DataProvider('claimsToRelease')]
    public function test_only_the_supplier_itself_can_release_a_claim_without_a_reference(string $supplier, ?string $reference, ?string $expected): void
    {
        $order = $this->processingOrder(['fulfillment_supplier' => 'nexus', 'fulfillment_ref' => $reference]);

        $this->client()->releaseClaim($supplier, $order);

        $this->assertSame([$expected, $reference], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_ref]);
    }

    /**
     * @return array<string, array{string, string|null, string|null}>
     */
    public static function claimsToRelease(): array
    {
        return [
            'its own claim' => ['nexus', null, null],
            'the claim of another supplier' => ['topix', null, 'nexus'],
            'an accepted order' => ['nexus', 'REF-1', 'nexus'],
        ];
    }

    /**
     * Nobody has verified that Topix recognizes a repeat in every case.
     */
    public function test_topix_gets_an_order_only_once(): void
    {
        $order = $this->processingOrder();
        $this->assertTrue($this->client()->claim('topix', $order, ['fulfillment_request_ref' => 'REF-1']));

        try {
            $this->client()->claim('topix', $order);
            $this->fail('The order was claimed again.');
        } catch (PermanentSupplierException) {
            $this->assertSame(['topix', 'REF-1'], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_request_ref]);
        }

        // With the number, the worker only asks for the status.
        $order->update(['fulfillment_ref' => 'TPX-1']);
        $this->assertFalse($this->client()->claim('topix', $order));
    }

    #[DataProvider('claimsInReview')]
    public function test_no_order_can_be_claimed_during_a_review(string $sku, string $supplier, ?string $claim): void
    {
        $order = $this->createOrder(
            ['status' => OrderStatus::ManualReview, 'fulfillment_supplier' => $claim, 'fulfillment_request_ref' => 'REF-1'],
            Package::where('primary_sku', $sku)->firstOrFail(),
        );

        $this->expectException(PermanentSupplierException::class);

        $this->client()->claim($supplier, $order);
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function claimsInReview(): array
    {
        return [
            'a gift card that Topix has' => ['RBX-PIN-10', 'topix', 'topix'],
            'a gift card that Topix has refused' => ['RBX-PIN-10', 'topix', null],
            'a gift card of another supplier' => ['RBX-PIN-10', 'fazercards', 'fazercards'],
            'a top-up that Topix has' => ['MLBB-DIA-56', 'topix', 'topix'],
        ];
    }

    /**
     * For example after a refusal.
     */
    public function test_a_new_claim_keeps_the_saved_reference(): void
    {
        $key = '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7e';
        $order = $this->processingOrder(['fulfillment_request_ref' => $key]);

        $this->assertTrue($this->client()->claim('limblox', $order, ['fulfillment_request_ref' => 'NEW-1']));

        $this->assertSame(['limblox', $key], [$order->fulfillment_supplier, $order->fulfillment_request_ref]);
    }

    /**
     * The settings may have changed since the first supplier has refused the order.
     */
    #[DataProvider('referencesOfAnotherSupplier')]
    public function test_a_refused_order_is_never_claimed_for_another_supplier(string $supplier, string $reference): void
    {
        $order = $this->processingOrder(['fulfillment_request_ref' => $reference]);

        try {
            $this->client()->claim($supplier, $order, ['fulfillment_request_ref' => 'NEW-1']);
            $this->fail('The order was claimed.');
        } catch (PermanentSupplierException) {
            $this->assertSame([null, $reference], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_request_ref]);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function referencesOfAnotherSupplier(): array
    {
        return [
            'from topix to limblox' => ['limblox', 'TOPUKH-TKH-20250101-0001-0123456789ab'],
            'from limblox to topix' => ['topix', '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7e'],
        ];
    }

    public function test_topix_does_not_get_an_order_again_that_it_has_refused(): void
    {
        $order = $this->processingOrder();
        $this->client()->claim('topix', $order, ['fulfillment_request_ref' => 'REF-1']);
        $this->client()->releaseClaim('topix', $order);

        try {
            $this->client()->claim('topix', $order, ['fulfillment_request_ref' => 'REF-2']);
            $this->fail('The order was claimed again.');
        } catch (PermanentSupplierException) {
            $this->assertSame([null, 'REF-1'], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_request_ref]);
        }
    }

    public function test_the_idempotency_key_never_changes_and_belongs_to_one_order(): void
    {
        $token = (string) Str::uuid();
        $order = $this->createOrder(['order_number' => 'TKH-20250101-0001', 'public_token' => $token]);
        $key = $order->idempotencyKey();

        // The Nexus accepts 8 to 100 of these characters.
        $this->assertMatchesRegularExpression('/^TKH-20250101-0001-[0-9a-f]{12}$/', $key);
        $this->assertStringNotContainsString(substr($key, -12), $token);
        $this->assertSame($key, Order::sole()->idempotencyKey());

        // The same number in another database, for example on a test server with the same account at the supplier.
        $order->delete();
        $this->assertNotSame($key, $this->createOrder(['order_number' => 'TKH-20250101-0001'])->idempotencyKey());
    }

    /**
     * A worker that has read the order before the review must not buy the card: the admin may be delivering it by hand.
     */
    public function test_a_late_worker_does_not_claim_a_gift_card_during_a_review(): void
    {
        $order = $this->createOrder(
            ['status' => OrderStatus::Processing, 'fulfillment_supplier' => 'topix'],
            Package::where('primary_sku', 'RBX-PIN-10')->firstOrFail(),
        );
        Order::whereKey($order->id)->update(['status' => OrderStatus::ManualReview]);

        $this->expectException(PermanentSupplierException::class);

        $this->client()->claim('topix', $order);
    }

    /**
     * The first worker is refused, then the second one gets this answer.
     *
     * @return array{SupplierException|null, SupplierException|null}
     */
    private function sendTwice(string $supplier, Order $order, PromiseInterface|Closure $answer, ?Closure $between = null): array
    {
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
        Http::fake($this->openRequest());

        return $this->answerInTurn(
            fn () => $this->send($supplier, Order::findOrFail($order->id)),
            Http::response(['code' => 'refused'], 422),
            fn () => $this->send($supplier, Order::findOrFail($order->id)),
            $answer,
            $between,
        );
    }

    private function assertAlertedOnce(string $supplier, string $reference): void
    {
        $job = Bus::dispatched(NotifyAdminJob::class)->sole();
        $this->assertSame(
            [AdminAlert::DeliveryUnclear, $supplier, $reference],
            [$job->alert, $job->details['supplier'], $job->details['supplier_ref']],
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function processingOrder(array $attributes = []): Order
    {
        return $this->createOrder(['status' => OrderStatus::Processing, ...$attributes]);
    }

    /**
     * @return array<mixed>
     */
    private function send(string $supplier, Order $order): array
    {
        return $this->client()->order($supplier, '/orders', $order, ['quantity' => 1], fn (array $answer): mixed => $answer['id'] ?? null);
    }

    private function client(): SupplierClient
    {
        return $this->app->make(SupplierClient::class);
    }
}
