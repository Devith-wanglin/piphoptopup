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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * The answers have the shape of the public OpenAPI description of The Nexus.
 */
class TheNexusSupplierDriverTest extends TestCase
{
    use CreatesOrders, RefreshDatabase, RunsDeliveries;

    private const string URL = 'https://thenexus.store/api/reseller/v1';

    private const string PRODUCT_ID = '3f2c0d4e-1111-4222-8333-444455556666';

    private const array PRODUCT = [
        'id' => self::PRODUCT_ID,
        'title' => '56 Diamonds',
        'game_slug' => 'mobile-legends',
        'region' => '',
        'server' => '',
        'section' => 'order',
        'delivery_kind' => 'id',
        'player_field' => 'game_id',
        'min_qty' => 1,
        'fields' => [
            ['key' => 'game_id', 'label' => 'Player ID', 'required' => true, 'type' => 'text', 'hint' => ''],
            ['key' => 'zone_id', 'label' => 'Zone ID', 'required' => true, 'type' => 'text', 'hint' => ''],
        ],
        'reseller_price_usd' => 0.81,
        'stock' => null,
        'manual_fulfilment' => false,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.supplier.driver' => 'nexus',
            'services.nexus.api_key' => 'test-key',
            'services.mlbb.lookup_driver' => 'mock',
            'services.bakong.driver' => 'mock',
        ]);
        Http::preventStrayRequests();
        Bus::fake([NotifyAdminJob::class]);
        $this->seed(DatabaseSeeder::class);
        Package::where('primary_sku', 'MLBB-DIA-56')->update(['primary_sku' => self::PRODUCT_ID]);
    }

    public function test_an_order_is_sent_once_and_completed_when_it_is_delivered(): void
    {
        $this->fakeNexus(
            [$this->batch('processing')],
            [$this->batch('processing'), $this->batch('delivered')],
        );
        $order = $this->paidOrder();

        $waited = $this->deliver($order);

        $this->assertSame(120, $waited);
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame('NX-1', $order->supplier_ref);
        $this->assertSame('nexus', $order->fulfillment_supplier);
        $this->assertSame('NXB-A1B2C3D4E5', $order->fulfillment_ref);
        $this->assertSame(FulfillmentAttemptStatus::Success, $order->fulfillmentAttempts()->sole()->status);
        $this->assertCount(2, $this->requestsTo('/batches/NXB-A1B2C3D4E5'));

        [$request] = $this->requestsTo('/batches');
        $this->assertCount(1, $this->requestsTo('/batches'));
        $this->assertSame(self::URL.'/batches', $request->url());
        $this->assertSame(['test-key'], $request->header('X-Nexus-API-Key'));
        $this->assertSame([$order->idempotencyKey()], $request->header('Idempotency-Key'));
        $this->assertSame([
            'expected_total_usd' => 0.99,
            'items' => [[
                'client_ref' => $order->order_number,
                'product_id' => self::PRODUCT_ID,
                'quantity' => 1,
                'delivery' => ['game_id' => '123456789', 'provider_fields' => ['zone_id' => '1234']],
            ]],
        ], $request->data());
    }

    /**
     * The answer to a repeated request has no items, as their documentation says.
     */
    #[DataProvider('unclearAnswers')]
    public function test_after_an_unclear_answer_the_same_order_is_sent_with_the_same_key(PromiseInterface|callable $answer): void
    {
        $this->fakeNexus(
            [$answer, Http::response(['batch_code' => 'NXB-A1B2C3D4E5', 'status' => 'processing', 'item_count' => 1])],
            [$this->batch('delivered')],
        );
        $order = $this->paidOrder();

        $this->deliver($order);

        [$first, $second] = $this->requestsTo('/batches');
        $this->assertCount(2, $this->requestsTo('/batches'));
        $this->assertStringStartsWith($order->order_number.'-', $first->header('Idempotency-Key')[0]);
        $this->assertSame($first->header('Idempotency-Key'), $second->header('Idempotency-Key'));
        $this->assertSame($first->body(), $second->body());
        $this->assertSame(OrderStatus::Completed, $order->status);
    }

    #[DataProvider('unclearAnswers')]
    public function test_an_order_without_any_clear_answer_must_not_be_delivered_by_hand_at_once(PromiseInterface|callable $answer): void
    {
        $this->fakeNexus([$answer, $answer, $answer]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(3, $this->requestsTo('/batches'));
        $this->assertManualReview($order, 'delivery_unclear');
        $this->assertSame('nexus', $order->fulfillment_supplier);
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function unclearAnswers(): array
    {
        return [
            'timeout' => [Factory::failedConnection('cURL error 28: Operation timed out')],
            'server error' => [Factory::response(['error' => 'Internal', 'code' => 'internal_error'], 500)],
            'not readable' => [Factory::response('<html>Bad gateway</html>')],
            'no batch code' => [Factory::response(['status' => 'processing'], 201)],
            'redirect' => [Factory::response('', 302, ['Location' => 'https://example.com'])],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_order_goes_to_an_admin_without_another_try(int $status, string $code, string $reason, string $error): void
    {
        $this->fakeNexus([Http::response(['error' => 'Sorry', 'code' => $code, 'request_id' => 'r-1'], $status)]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo('/batches'));
        $this->assertManualReview($order, $reason);
        $this->assertNull($order->fulfillment_supplier);
        $this->assertSame(
            "{$error}: nexus answered with status {$status} ({$code}: Sorry).",
            $order->fulfillmentAttempts()->sole()->error_message,
        );
    }

    /**
     * @return array<string, array{int, string, string, string}>
     */
    public static function refusals(): array
    {
        return [
            'out of stock' => [409, 'insufficient_stock', 'out_of_stock', 'OUT_OF_STOCK'],
            'invalid key' => [401, 'invalid_api_key', 'supplier_failed', 'INVALID_KEY'],
            'scope is off' => [403, 'scope_denied', 'supplier_failed', 'INVALID_KEY'],
            'no money left' => [400, 'insufficient_balance', 'supplier_failed', 'UNKNOWN'],
            'price went up' => [409, 'price_changed', 'supplier_failed', 'UNKNOWN'],
            'wrong player' => [422, 'invalid_delivery', 'supplier_failed', 'UNKNOWN'],
        ];
    }

    public function test_a_refusal_after_an_unclear_answer_is_still_unclear(): void
    {
        $this->fakeNexus([
            Http::failedConnection(),
            Http::response(['error' => 'Sorry', 'code' => 'insufficient_stock'], 409),
        ]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertManualReview($order, 'delivery_unclear');
    }

    public function test_a_key_that_was_used_for_something_else_is_unclear(): void
    {
        $this->fakeNexus([Http::response(['error' => 'Sorry', 'code' => 'idempotency_key_mismatch'], 422)]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertManualReview($order, 'delivery_unclear');
    }

    #[DataProvider('temporaryRefusals')]
    public function test_an_order_is_sent_again_when_the_nexus_is_busy(int $status, string $code): void
    {
        $this->fakeNexus(
            [Http::response(['error' => 'Busy', 'code' => $code], $status), $this->batch('delivered')],
        );
        $order = $this->paidOrder();

        $this->assertSame(10, $this->deliver($order));

        $this->assertSame(OrderStatus::Completed, $order->status);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function temporaryRefusals(): array
    {
        return [
            'too many requests' => [429, 'rate_limited'],
            'another change' => [409, 'busy_retry'],
            'exchange rate' => [409, 'fx_stale'],
        ];
    }

    #[DataProvider('failedItems')]
    public function test_a_failed_delivery_goes_to_an_admin(string $state, string $error, string $reason): void
    {
        $this->fakeNexus([$this->batch('processing')], [$this->batch($state, $error)]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertManualReview($order, $reason);
        $this->assertNull($order->fulfillment_supplier);
        $this->assertStringContainsString('NXB-A1B2C3D4E5', $order->fulfillmentAttempts()->sole()->error_message);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function failedItems(): array
    {
        return [
            'out of stock' => ['failed', 'out_of_stock', 'out_of_stock'],
            'wrong player' => ['failed', 'invalid_player_id', 'supplier_failed'],
            'refunded' => ['refunded', 'fulfilment_failed', 'supplier_failed'],
        ];
    }

    /**
     * The supplier has the order, so a problem with a question about it must not end the delivery.
     */
    #[DataProvider('problemsWithAQuestion')]
    public function test_a_problem_while_waiting_only_means_waiting_longer(PromiseInterface|callable $problem): void
    {
        $this->fakeNexus([$this->batch('processing')], [$problem, $problem, $problem, $this->batch('delivered')]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertCount(1, $this->requestsTo('/batches'));
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function problemsWithAQuestion(): array
    {
        return [
            'timeout' => [Factory::failedConnection()],
            'server error' => [Factory::response('', 503)],
            'invalid key' => [Factory::response(['error' => 'Revoked', 'code' => 'invalid_api_key'], 401)],
            'no items' => [Factory::response(['batch_code' => 'NXB-A1B2C3D4E5'])],
            'checked by their team' => [Factory::response(['items' => [['state' => 'failed', 'error_code' => 'manual_review']]])],
        ];
    }

    public function test_an_admin_takes_over_when_nothing_is_delivered_within_twenty_minutes(): void
    {
        $this->fakeNexus([$this->batch('processing')], array_fill(0, 7, $this->batch('processing')));
        $order = $this->paidOrder();

        $this->assertSame(1200, $this->deliver($order));

        $this->assertManualReview($order, 'delivery_unclear');
        $this->assertSame('nexus', $order->fulfillment_supplier);
        $this->assertSame('NXB-A1B2C3D4E5', $order->fulfillment_ref);
        $this->assertSame(
            'TIMEOUT: The Nexus has not delivered NXB-A1B2C3D4E5 yet (state processing).',
            $order->fulfillmentAttempts()->sole()->error_message,
        );
    }

    public function test_the_key_is_in_no_log_and_in_no_error(): void
    {
        $logs = $this->recordLogs();
        $this->fakeNexus([Http::response(['error' => 'The key test-key is revoked', 'code' => 'invalid_api_key'], 401)]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertStringContainsString('The key *** is revoked', $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertStringContainsString('supplier.access_denied', implode("\n", (array) $logs));
        $this->assertStringNotContainsString('test-key', implode("\n", (array) $logs));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $delivery
     */
    #[DataProvider('productsWithOtherFields')]
    public function test_the_player_details_have_the_form_that_the_product_asks_for(array $changes, string $sku, array $delivery): void
    {
        Package::where('primary_sku', self::PRODUCT_ID)->update(['primary_sku' => $sku]);
        $this->fakeNexus([$this->batch('delivered')], product: [...self::PRODUCT, ...$changes]);

        $this->deliver($this->paidOrder($sku));

        $this->assertSame($delivery, $this->requestsTo('/batches')[0]->data()['items'][0]['delivery']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, array<string, mixed>}>
     */
    public static function productsWithOtherFields(): array
    {
        $zoneInServer = [
            ['key' => 'user_id', 'label' => 'User ID', 'required' => true],
            ['key' => 'server', 'label' => 'Zone ID', 'required' => true],
            ['key' => 'email', 'label' => 'Email', 'required' => false],
        ];

        return [
            'zone in the field "server"' => [
                ['player_field' => 'user_id', 'fields' => $zoneInServer],
                self::PRODUCT_ID,
                ['server' => '1234', 'provider_fields' => ['user_id' => '123456789']],
            ],
            'product for one server' => [
                ['server' => 'Indonesia'],
                self::PRODUCT_ID,
                ['server' => 'Indonesia', 'game_id' => '123456789', 'provider_fields' => ['zone_id' => '1234']],
            ],
            'product with several servers' => [
                ['servers' => [
                    self::server('Brazil', ['player_field' => 'other']),
                    self::server('Indonesia'),
                ]],
                self::PRODUCT_ID.':Indonesia',
                ['server' => 'Indonesia', 'game_id' => '123456789', 'provider_fields' => ['zone_id' => '1234']],
            ],
        ];
    }

    public function test_a_customer_can_order_a_product_that_can_be_delivered(): void
    {
        $this->fakeNexus();

        $this->createOrderAsGuest()->assertStatus(201);
        $this->createOrderAsGuest()->assertStatus(201);

        // The list is read only once in 10 minutes, because a key allows only 120 requests per hour.
        $this->assertCount(1, $this->requestsTo('/products'));
        $this->travel(11)->minutes();
        $this->createOrderAsGuest()->assertStatus(201);
        $this->assertCount(2, $this->requestsTo('/products'));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('productsThatCannotBeDelivered')]
    public function test_nobody_can_pay_for_a_product_that_cannot_be_delivered(string $problem, array $changes, string $sku = self::PRODUCT_ID): void
    {
        Exceptions::fake();
        Package::where('primary_sku', self::PRODUCT_ID)->update(['primary_sku' => $sku]);
        $this->fakeNexus(product: [...self::PRODUCT, ...$changes]);

        $this->createOrderAsGuest($sku)
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
        $this->assertStringContainsString($problem, Exceptions::reported()[0]->getMessage());
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2?: string}>
     */
    public static function productsThatCannotBeDelivered(): array
    {
        $playerId = ['key' => 'game_id', 'label' => 'Player ID', 'required' => true];

        return [
            'placeholder SKU of the seeder' => ['MLBB-DIA-56 is not a product id', [], 'MLBB-DIA-56'],
            'not in their list' => ['does not offer', [], '00000000-1111-4222-8333-444455556666'],
            'out of stock' => ['OUT_OF_STOCK', ['stock' => 0]],
            'costs more than our price' => ['asks 1 USD', ['reseller_price_usd' => 1.00]],
            'without a price' => ['is not a top-up with a price', ['reseller_price_usd' => null]],
            'only sold in twos' => ['one by one', ['min_qty' => 2]],
            'gift card' => ['is not a top-up with a price', ['delivery_kind' => 'code']],
            'no field for the zone' => ['cannot fill in (game_id)', ['fields' => [$playerId]]],
            'two fields for the zone' => ['cannot fill in (game_id, zone_id, zone_name)', ['fields' => [
                ...self::PRODUCT['fields'],
                ['key' => 'zone_name', 'label' => 'Zone name', 'required' => true],
            ]]],
            'unknown field' => ['cannot fill in (game_id, zone_id, password)', ['fields' => [
                ...self::PRODUCT['fields'],
                ['key' => 'password', 'label' => 'Password', 'required' => true],
            ]]],
            'SKU without the server' => ['must name one of the servers of this product (Indonesia)', ['servers' => [self::server('Indonesia')]]],
            'server is not available' => [
                'OUT_OF_STOCK',
                ['servers' => [self::server('Indonesia', ['available' => false])]],
                self::PRODUCT_ID.':Indonesia',
            ],
            'server that does not exist' => ['must name one of the servers of this product ()', [], self::PRODUCT_ID.':Indonesia'],
        ];
    }

    #[DataProvider('unclearAnswers')]
    public function test_nobody_can_pay_while_the_list_of_products_cannot_be_read(PromiseInterface|callable $answer): void
    {
        Http::fake([self::URL.'/products*' => $answer]);

        $this->createOrderAsGuest()
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_every_page_of_every_part_of_the_store_is_searched(): void
    {
        $other = [...self::PRODUCT, 'id' => '00000000-1111-4222-8333-444455556666'];
        Http::fake(fn (Request $request) => match (Arr::only($request->data(), ['game', 'page'])) {
            ['game' => 'mobile-legends', 'page' => 1] => Http::response(['products' => [$other], 'has_more' => false]),
            ['game' => 'mobile-legends-exclusive', 'page' => 1] => Http::response(['products' => [$other], 'has_more' => true]),
            ['game' => 'mobile-legends-exclusive', 'page' => 2] => Http::response(['products' => [self::PRODUCT], 'has_more' => false]),
        });

        $this->createOrderAsGuest()->assertStatus(201);

        Http::assertSentCount(3);
    }

    /**
     * @param  list<PromiseInterface|callable>  $orders  the answers to POST /batches, one after the other
     * @param  list<PromiseInterface|callable>  $questions  the answers to GET /batches/{batch_code}
     * @param  array<string, mixed>  $product
     */
    private function fakeNexus(array $orders = [], array $questions = [], array $product = self::PRODUCT): void
    {
        Http::fake([
            self::URL.'/products*' => Http::response(['products' => [$product], 'page' => 1, 'per_page' => 100, 'has_more' => false]),
            self::URL.'/batches' => Http::sequence($orders),
            self::URL.'/batches/NXB-A1B2C3D4E5' => Http::sequence($questions),
        ]);
    }

    private function batch(string $state, ?string $error = null): PromiseInterface
    {
        return Http::response([
            'batch_code' => 'NXB-A1B2C3D4E5',
            'status' => 'completed',
            'item_count' => 1,
            'items' => [[
                'client_ref' => 'TKH-20250101-0001',
                'order_code' => 'NX-1',
                'state' => $state,
                'manual_fulfilment' => false,
                ...($error === null ? [] : ['error_code' => $error, 'error_message' => 'Sorry']),
            ]],
        ], 201);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function server(string $name, array $changes = []): array
    {
        return [
            'name' => $name,
            'region' => $name,
            'delivery_kind' => 'id',
            'reseller_price_usd' => 0.81,
            'available' => true,
            'fields' => self::PRODUCT['fields'],
            'player_field' => 'game_id',
            ...$changes,
        ];
    }

    private function paidOrder(string $sku = self::PRODUCT_ID): Order
    {
        return $this->createOrder(
            ['status' => OrderStatus::Paid, 'paid_at' => now()],
            Package::where('primary_sku', $sku)->firstOrFail(),
        );
    }

    private function createOrderAsGuest(string $sku = self::PRODUCT_ID): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', $sku)->firstOrFail()->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
        ]);
    }

    private function assertManualReview(Order $order, string $reason): void
    {
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame($reason, $order->failure_reason);
        Bus::assertDispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::ManualReview
            && $job->details === ['order_number' => $order->order_number, 'reason' => $reason]);
    }
}
