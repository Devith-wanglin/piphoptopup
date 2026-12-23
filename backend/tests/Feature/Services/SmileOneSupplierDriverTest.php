<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderStatus;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Smile.one publishes no documentation for resellers. So these tests do not prove that the real server answers like
 * this. They prove that an order is sent only once, whatever it answers.
 */
class SmileOneSupplierDriverTest extends TestCase
{
    use CreatesOrders, RefreshDatabase, RunsDeliveries;

    private const string URL = 'https://smile-one.test/br/smilecoin/api/createorder';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.supplier.driver' => 'smileone',
            'services.smileone' => [
                'base_url' => 'https://smile-one.test/br',
                'uid' => '100',
                'email' => 'shop@example.com',
                'api_key' => 'test-key',
            ],
            'services.mlbb.lookup_driver' => 'mock',
            'services.bakong.driver' => 'mock',
        ]);
        Http::preventStrayRequests();
        Bus::fake([NotifyAdminJob::class]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
        Package::where('primary_sku', 'MLBB-DIA-56')->update(['primary_sku' => '13']);
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('successes')]
    public function test_an_order_is_sent_as_a_signed_form(array $answer): void
    {
        $logs = $this->recordLogs();
        Http::fake([self::URL => Http::response($answer)]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame('20250101', $order->supplier_ref);
        $this->assertSame('smileone', $order->fulfillment_supplier);
        $this->assertSame('20250101', $order->fulfillment_ref);
        $this->assertSame(FulfillmentAttemptStatus::Success, $order->fulfillmentAttempts()->sole()->status);

        Http::assertSentCount(1);
        [$request] = $this->requestsTo('/createorder');
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::URL, $request->url());
        $this->assertTrue($request->isForm());
        // The signature was calculated without the code of this app.
        $this->assertEquals([
            'email' => 'shop@example.com',
            'product' => 'mobilelegends',
            'productid' => '13',
            'time' => '1735732800',
            'uid' => '100',
            'userid' => '123456789',
            'zoneid' => '1234',
            'sign' => '61562bb3c2c66f1d2b191ccc102d001a',
        ], $request->data());

        $this->assertStringContainsString('supplier.fulfill', implode("\n", (array) $logs));
        $this->assertNoSecretsIn(implode("\n", (array) $logs));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function successes(): array
    {
        return [
            'numbers' => [['status' => 200, 'message' => 'success', 'order_id' => 20250101]],
            'texts' => [['status' => '200', 'message' => 'success', 'order_id' => '20250101']],
        ];
    }

    /**
     * Everything but a clear success may still be a delivery, because we do not know what the answers mean.
     */
    #[DataProvider('unclearAnswers')]
    public function test_an_order_is_never_sent_again(PromiseInterface|callable $answer, string $error): void
    {
        $logs = $this->recordLogs();
        Http::fake([self::URL => $answer]);
        $order = $this->paidOrder();

        $this->assertSame(0, $this->deliver($order));

        $this->assertCount(1, $this->requestsTo('/createorder'));
        $this->assertManualReview($order, 'delivery_unclear');
        $this->assertSame('smileone', $order->fulfillment_supplier);
        $this->assertNull($order->supplier_ref);
        $this->assertSame($error, $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertNoSecretsIn(implode("\n", (array) $logs));
        $this->assertNoSecretsIn(DB::table('failed_jobs')->sole()->exception);
    }

    /**
     * @return array<string, array{PromiseInterface|callable, string}>
     */
    public static function unclearAnswers(): array
    {
        $unconfirmed = 'UNKNOWN: smileone did not confirm the order';

        return [
            'timeout' => [Factory::failedConnection('cURL error 28: Operation timed out'), 'TIMEOUT: smileone did not answer.'],
            'server error' => [Factory::response('', 502), 'UNKNOWN: smileone answered with status 502 (not readable).'],
            'not readable' => [Factory::response('<html>Login</html>'), 'UNKNOWN: smileone answered with status 200 (not readable).'],
            'redirect' => [
                Factory::response('', 302, ['Location' => 'https://example.com']),
                'UNKNOWN: smileone answered with status 302 (not readable).',
            ],
            'invalid key' => [
                Factory::response(['status' => 401, 'message' => 'The key test-key is wrong'], 401),
                'INVALID_KEY: smileone answered with status 401 (401: The key *** is wrong).',
            ],
            'bad request' => [
                Factory::response(['status' => 400, 'message' => 'Sorry'], 400),
                'UNKNOWN: smileone answered with status 400 (400: Sorry).',
            ],
            'too many requests' => [Factory::response(['message' => 'Slow down'], 429), 'UNKNOWN: smileone answered with status 429 (Slow down).'],
            'other status' => [Factory::response(['status' => 201, 'message' => 'Out of stock']), "{$unconfirmed} (201: Out of stock)."],
            'other status with an order' => [Factory::response(['status' => 500, 'order_id' => 'S-1']), "{$unconfirmed} (500)."],
            'success without an order' => [Factory::response(['status' => 200, 'message' => 'success']), "{$unconfirmed} (200: success)."],
            'success with an empty order' => [Factory::response(['status' => 200, 'order_id' => '']), "{$unconfirmed} (200)."],
            'status is not a number' => [Factory::response(['status' => true, 'order_id' => 'S-1']), "{$unconfirmed} (1)."],
        ];
    }

    public function test_an_invalid_key_alerts_the_admin(): void
    {
        Http::fake([self::URL => Http::response(['message' => 'Sorry'], 403)]);

        $this->deliver($this->paidOrder());

        Bus::assertDispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::SupplierAccessDenied
            && $job->details === ['supplier' => 'smileone', 'problem' => 'smileone answered with status 403 (Sorry)']);
    }

    /**
     * The first worker was stopped after it had sent the order and before it could save the answer.
     */
    public function test_an_order_that_may_have_been_sent_is_not_sent_by_another_worker(): void
    {
        $order = $this->paidOrder(['status' => OrderStatus::Processing, 'fulfillment_supplier' => 'smileone']);

        $this->deliver($order);

        Http::assertNothingSent();
        $this->assertManualReview($order, 'delivery_unclear');
    }

    /**
     * The first worker was stopped after it had saved the order number of Smile.one.
     */
    public function test_an_order_that_smile_one_has_confirmed_is_completed_without_another_request(): void
    {
        $order = $this->paidOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => 'smileone',
            'fulfillment_ref' => '20250101',
        ]);

        $this->deliver($order);

        Http::assertNothingSent();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame('20250101', $order->supplier_ref);
    }

    public function test_nobody_can_pay_for_a_package_without_a_product_id_of_smile_one(): void
    {
        $order = fn (string $sku) => $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', $sku)->firstOrFail()->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
        ]);

        $order('13')->assertStatus(201);
        $order('MLBB-DIA-11')->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 1);
        Http::assertNothingSent();
    }

    /**
     * Nothing was sent, so an admin can deliver this order by hand at once.
     */
    public function test_a_package_that_has_lost_its_product_id_goes_to_an_admin(): void
    {
        $order = $this->paidOrder();
        $order->package->update(['primary_sku' => 'MLBB-DIA-56']);

        $this->deliver($order);

        Http::assertNothingSent();
        $this->assertManualReview($order, 'supplier_failed');
        $this->assertNull($order->fulfillment_supplier);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function paidOrder(array $attributes = []): Order
    {
        return $this->createOrder(
            ['status' => OrderStatus::Paid, 'paid_at' => now(), ...$attributes],
            Package::where('primary_sku', '13')->firstOrFail(),
        );
    }

    private function assertManualReview(Order $order, string $reason): void
    {
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame($reason, $order->failure_reason);
        Bus::assertDispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::ManualReview
            && $job->details === ['order_number' => $order->order_number, 'reason' => $reason]);
    }

    private function assertNoSecretsIn(string $logs): void
    {
        $this->assertStringNotContainsString('test-key', $logs);
        // The start of the signature, because stack traces cut long arguments.
        $this->assertStringNotContainsString('61562bb3c2', $logs);
    }
}
