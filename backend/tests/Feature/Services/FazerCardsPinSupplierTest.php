<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Enums\PinCodeStatus;
use App\Exceptions\PermanentSupplierException;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use App\Models\User;
use App\Services\Roblox\Suppliers\FazerCardsPinSupplier;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\RunsDeliveries;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

/**
 * The answers have the shape of the public OpenAPI description of FazerCards.
 */
class FazerCardsPinSupplierTest extends TestCase
{
    use CreatesRobloxOrders, RefreshDatabase, RunsDeliveries, RunsLiveCode;

    private const string URL = 'https://api.fzr.cards/api/v2';

    private const string CODE = 'ABCD-1234-5678';

    private const array OFFER = [
        'card_id' => 'card_10usd',
        'name' => '800 Robux',
        'price_usd' => '8.1500',
        'stock' => 12,
        'min_order_quantity' => 1,
        'max_order_quantity' => 10,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.roblox.pin_driver' => 'stock',
            'services.roblox.pin_supplier' => 'fazercards',
            'services.fazercards.api_key' => 'test-key',
            'services.bakong.driver' => 'mock',
        ]);
        Http::preventStrayRequests();
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
        $this->seed(DatabaseSeeder::class);
        Package::where('primary_sku', 'RBX-PIN-10')->update(['backup_sku' => 'gc_roblox_1:card_10usd']);
    }

    public function test_a_missing_pin_is_bought_for_the_order(): void
    {
        $logs = $this->recordLogs();
        $this->fakeFazerCards([$this->purchase('completed', [self::CODE])]);
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        $pin = PinCode::sole();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame("PIN-{$pin->id}", $order->supplier_ref);
        $this->assertSame('fazercards', $order->fulfillment_supplier);
        $this->assertSame('ord-437891', $order->fulfillment_ref);
        $this->assertSame('8.15', $order->fulfillmentAttempts()->sole()->cost_usd);
        $this->assertTrue($order->pinCode->is($pin));
        $this->assertSame(self::CODE, $pin->code);
        $this->assertSame('10.00', $pin->value_usd);
        $this->assertSame(PinCodeStatus::Used, $pin->status);
        $this->assertStringNotContainsString(self::CODE, DB::table('pin_codes')->value('code'));

        [$request] = $this->requestsTo('/giftcards/order');
        $this->assertCount(1, $this->requestsTo('/giftcards/order'));
        $this->assertSame(self::URL.'/giftcards/order', $request->url());
        $this->assertSame(['test-key'], $request->header('X-API-Key'));
        $this->assertSame([$order->idempotencyKey()], $request->header('Idempotency-Key'));
        $this->assertSame(['category_id' => 'gc_roblox_1', 'card_id' => 'card_10usd', 'quantity' => 1], $request->data());

        $this->assertStringContainsString('****5678', implode("\n", (array) $logs));
        $this->assertStringNotContainsString('1234', implode("\n", (array) $logs));
        $this->assertStringNotContainsString('test-key', implode("\n", (array) $logs));
        // An empty stock is normal for a shop that buys missing PINs.
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    public function test_a_pin_from_our_own_stock_is_sold_first(): void
    {
        $pin = PinCode::factory()->create();
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        $this->assertTrue($order->pinCode->is($pin));
        $this->assertSame('stock', $order->fulfillment_supplier);
        Http::assertNothingSent();
    }

    public function test_the_mock_never_spends_money(): void
    {
        config(['services.roblox.pin_driver' => 'mock']);
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        $this->assertManualReview($order, 'out_of_stock');
        Http::assertNothingSent();
    }

    public function test_a_purchase_that_takes_longer_is_asked_about_and_not_repeated(): void
    {
        $this->fakeFazerCards(
            [$this->purchase('created')],
            [$this->purchase('processing'), Http::response('', 503), $this->purchase('completed', [self::CODE])],
        );
        $order = $this->createRobloxOrder();

        $this->assertSame(180, $this->deliver($order));

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(self::CODE, $order->pinCode->code);
        $this->assertCount(1, $this->requestsTo('/giftcards/order'));
        $this->assertCount(3, $this->requestsTo('/orders/ord-437891'));
        $this->assertCount(1, $order->fulfillmentAttempts);
    }

    /**
     * After an unclear answer, the card can be sold out because we have bought the last one. So this must not stop the
     * second try.
     */
    #[DataProvider('unclearAnswers')]
    public function test_after_an_unclear_answer_the_same_order_is_sent_with_the_same_key(PromiseInterface|callable $answer): void
    {
        $this->fakeFazerCards(
            [$answer, $this->purchase('completed', [self::CODE])],
            offers: [self::offers(), self::offers(['stock' => 0])],
        );
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        [$first, $second] = $this->requestsTo('/giftcards/order');
        $this->assertCount(2, $this->requestsTo('/giftcards/order'));
        $this->assertStringStartsWith($order->order_number.'-', $first->header('Idempotency-Key')[0]);
        $this->assertSame($first->header('Idempotency-Key'), $second->header('Idempotency-Key'));
        $this->assertSame($first->body(), $second->body());
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(1, PinCode::count());
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function unclearAnswers(): array
    {
        return [
            'timeout' => [Factory::failedConnection('cURL error 28: Operation timed out')],
            'server error' => [Factory::response(['ok' => false, 'error' => 'Unavailable'], 503)],
            'not readable' => [Factory::response('<html>Bad gateway</html>')],
            'no order' => [Factory::response(['ok' => true])],
        ];
    }

    /**
     * An admin may add codes while a purchase is unclear. A second code would then cost the shop money.
     */
    public function test_a_purchase_that_was_started_is_finished_even_when_the_stock_was_refilled(): void
    {
        $this->fakeFazerCards([
            function (): PromiseInterface {
                PinCode::factory()->create();

                return Http::response('', 500);
            },
            $this->purchase('completed', [self::CODE]),
        ]);
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        $this->assertSame(self::CODE, $order->pinCode->code);
        $this->assertSame(1, PinCode::where('status', PinCodeStatus::Available)->count());
    }

    #[DataProvider('refusals')]
    public function test_a_refused_purchase_goes_to_an_admin_without_another_try(int $status, string $error): void
    {
        $this->fakeFazerCards([Http::response(['ok' => false, 'error' => 'Sorry'], $status)]);
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo('/giftcards/order'));
        $this->assertManualReview($order, 'supplier_failed');
        $this->assertSame(
            "{$error}: fazercards answered with status {$status} (Sorry).",
            $order->fulfillmentAttempts()->sole()->error_message,
        );
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function refusals(): array
    {
        return [
            'invalid key' => [401, 'INVALID_KEY'],
            'no subscription' => [403, 'INVALID_KEY'],
            'no money left' => [400, 'UNKNOWN'],
            'unknown card' => [404, 'UNKNOWN'],
        ];
    }

    /**
     * The card can be sold out between the order and the payment.
     */
    public function test_nothing_is_ordered_when_the_card_is_sold_out(): void
    {
        $this->fakeFazerCards(offers: [self::offers(['stock' => 0])]);
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        $this->assertManualReview($order, 'out_of_stock');
        $this->assertStringStartsWith('OUT_OF_STOCK', $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertCount(0, $this->requestsTo('/giftcards/order'));
    }

    #[DataProvider('failedStatuses')]
    public function test_a_failed_purchase_goes_to_an_admin(string $status): void
    {
        $this->fakeFazerCards([$this->purchase('processing')], [$this->purchase($status)]);
        $order = $this->createRobloxOrder();

        $this->deliver($order);

        $this->assertManualReview($order, 'supplier_failed');
        $this->assertSame(
            "UNKNOWN: FazerCards could not deliver ord-437891 ({$status}).",
            $order->fulfillmentAttempts()->sole()->error_message,
        );
    }

    /**
     * While we ask about the purchase, an admin gives the customer a PIN from our stock.
     */
    public function test_a_failed_purchase_does_not_remove_another_delivery(): void
    {
        $order = $this->createRobloxOrder([
            'status' => OrderStatus::Processing, 'fulfillment_supplier' => 'fazercards', 'fulfillment_ref' => 'ord-437891',
        ]);
        Http::fake([self::URL.'/orders/ord-437891' => function () use ($order): PromiseInterface {
            Order::whereKey($order->id)->update(['fulfillment_supplier' => 'stock', 'fulfillment_ref' => 'PIN-5']);

            return $this->purchase('failed');
        }]);

        try {
            $this->app->make(FazerCardsPinSupplier::class)->buyPin($order);
            $this->fail('The failure was ignored.');
        } catch (PermanentSupplierException $e) {
            $this->assertStringContainsString('ord-437891', $e->getMessage());
        }

        $this->assertSame(['stock', 'PIN-5'], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_ref]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function failedStatuses(): array
    {
        return ['failed' => ['failed'], 'refund' => ['refund']];
    }

    #[DataProvider('purchasesWithoutOneCode')]
    public function test_a_purchase_without_exactly_one_code_is_unclear(string $status, array $cards): void
    {
        $this->fakeFazerCards([$this->purchase($status, $cards)], array_fill(0, 7, $this->purchase($status, $cards)));
        $order = $this->createRobloxOrder();

        $this->assertSame(1200, $this->deliver($order));

        $this->assertManualReview($order, 'delivery_unclear', 'fazercards', 'ord-437891');
        $this->assertDatabaseCount('pin_codes', 0);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function purchasesWithoutOneCode(): array
    {
        return [
            'still processing' => ['processing', []],
            'completed without a code' => ['completed', []],
            'completed with an empty code' => ['completed', [' ']],
            'completed with two codes' => ['completed', ['AAAA-1111-2222', 'BBBB-1111-2222']],
        ];
    }

    public function test_a_code_that_we_already_have_is_not_given_to_a_second_customer(): void
    {
        PinCode::factory()->create(['code' => self::CODE, 'status' => PinCodeStatus::Used]);
        $this->fakeFazerCards([$this->purchase('completed', [self::CODE])]);
        $order = $this->createRobloxOrder();
        $this->showArgumentsInStackTraces();

        $this->deliver($order);

        $this->assertManualReview($order, 'delivery_unclear', 'fazercards', 'ord-437891');
        $this->assertNull($order->pinCode);
        $this->assertStringNotContainsString(self::CODE, $order->fulfillmentAttempts()->sole()->error_message);
        $trace = DB::table('failed_jobs')->sole()->exception;
        $this->assertStringContainsString('->addBought(10, ', $trace);
        $this->assertStringNotContainsString(self::CODE, $trace);
    }

    /**
     * The worker was stopped after it had saved the code and before the order was completed.
     */
    public function test_a_code_that_was_saved_for_the_order_is_delivered_without_another_request(): void
    {
        $order = $this->createRobloxOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => 'fazercards',
            'fulfillment_ref' => 'ord-437891',
        ]);
        $pin = PinCode::factory()->reservedFor($order)->create();
        PinCode::factory()->create();

        $this->deliver($order);

        Http::assertNothingSent();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertTrue($order->pinCode->is($pin));
        $this->assertSame('ord-437891', $order->fulfillment_ref);
    }

    /**
     * An admin completes the order inside a database transaction, so this must never buy anything.
     */
    public function test_an_admin_completes_an_unclear_order_from_our_own_stock(): void
    {
        $this->fakeFazerCards([$this->purchase('processing')], array_fill(0, 7, $this->purchase('processing')));
        $order = $this->createRobloxOrder();
        $this->deliver($order);
        $this->assertManualReview($order, 'delivery_unclear', 'fazercards', 'ord-437891');
        Http::assertSentCount(9);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $settle = fn (): TestResponse => $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'completed', 'note' => 'Not at the supplier']);

        $settle()->assertStatus(422)->assertJsonPath('error.code', 'PIN_OUT_OF_STOCK');
        $this->assertSame('ord-437891', $order->fresh()->fulfillment_ref);
        $pin = PinCode::factory()->create();
        $settle()->assertStatus(200);

        $order->refresh();
        $this->assertTrue($order->pinCode->is($pin));
        $this->assertSame('stock', $order->fulfillment_supplier);
        $this->assertSame("PIN-{$pin->id}", $order->fulfillment_ref);
        Http::assertSentCount(9);
    }

    public function test_a_customer_can_order_a_card_that_we_can_buy(): void
    {
        $this->fakeFazerCards();

        $this->createOrderAsGuest()->assertStatus(201);
        $this->createOrderAsGuest()->assertStatus(201);

        // FazerCards asks to keep the list for at least 5 minutes.
        $this->assertCount(1, $this->requestsTo('/giftcards/cards'));
        $this->assertSame('gc_roblox_1', $this->requestsTo('/giftcards/cards')[0]['category_id']);
        $this->assertCount(1, $this->requestsTo('/balance'));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('cardsThatCannotBeBought')]
    public function test_nobody_can_pay_for_a_card_that_we_cannot_buy(string $problem, array $changes = [], ?string $sku = 'gc_roblox_1:card_10usd', string $balance = '100.0000'): void
    {
        Exceptions::fake();
        Package::where('primary_sku', 'RBX-PIN-10')->update(['backup_sku' => $sku]);
        $this->fakeFazerCards(offers: [self::offers($changes)], balance: $balance);

        $this->createOrderAsGuest()
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
        $this->assertStringContainsString($problem, Exceptions::reported()[0]->getMessage());
    }

    /**
     * @return array<string, array{0: string, 1?: array<string, mixed>, 2?: string|null, 3?: string}>
     */
    public static function cardsThatCannotBeBought(): array
    {
        return [
            'package without a card' => ['must be category_id:card_id', [], null],
            'category without a card' => ['must be category_id:card_id', [], 'gc_roblox_1:'],
            'unknown card' => ['does not offer the card card_1', [], 'gc_roblox_1:card_1'],
            'costs more than our price' => ['asks 10.8000 USD', ['price_usd' => '10.8000']],
            'only sold in twos' => ['one by one', ['min_order_quantity' => 2]],
            'without a price' => ['has no stock or price', ['price_usd' => null]],
            'our balance is too low' => ['balance at FazerCards (8.1499 USD) is too low', [], 'gc_roblox_1:card_10usd', '8.1499'],
        ];
    }

    public function test_a_card_that_is_sold_out_has_its_own_error(): void
    {
        $this->fakeFazerCards(offers: [self::offers(['stock' => 0])]);

        $this->createOrderAsGuest()
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PIN_OUT_OF_STOCK');

        $this->assertDatabaseCount('orders', 0);
    }

    #[DataProvider('unclearAnswers')]
    public function test_nobody_can_pay_while_the_list_of_cards_cannot_be_read(PromiseInterface|callable $answer): void
    {
        $this->fakeFazerCards(offers: [$answer]);

        $this->createOrderAsGuest()
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_it_reads_the_balance_and_a_purchase(): void
    {
        $this->fakeFazerCards(questions: [$this->purchase('completed', [self::CODE]), $this->purchase('processing', [self::CODE])]);
        $supplier = $this->app->make(FazerCardsPinSupplier::class);

        $this->assertSame('100.0000', $supplier->checkBalance());
        $this->assertSame(
            ['status' => 'completed', 'code' => self::CODE, 'cost_usd' => '8.1500'],
            $supplier->getOrderStatus('ord-437891'),
        );
        $this->assertSame(
            ['status' => 'processing', 'code' => null, 'cost_usd' => '8.1500'],
            $supplier->getOrderStatus('ord-437891'),
        );
    }

    /**
     * @param  list<PromiseInterface|callable>  $purchases  the answers to POST /giftcards/order, one after the other
     * @param  list<PromiseInterface|callable>  $questions  the answers to GET /orders/{orderId}
     * @param  list<PromiseInterface|callable>|null  $offers  the answers to GET /giftcards/cards
     */
    private function fakeFazerCards(array $purchases = [], array $questions = [], ?array $offers = null, string $balance = '100.0000'): void
    {
        Http::fake([
            self::URL.'/giftcards/cards*' => Http::sequence($offers ?? [self::offers()]),
            self::URL.'/giftcards/order' => Http::sequence($purchases),
            self::URL.'/orders/ord-437891' => Http::sequence($questions),
            self::URL.'/balance' => Http::response(['ok' => true, 'balance' => $balance, 'currency' => 'USD']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private static function offers(array $changes = []): PromiseInterface
    {
        return Factory::response([
            'ok' => true,
            'kind' => 'gift_card',
            'category_id' => 'gc_roblox_1',
            'name' => 'Roblox',
            'offers' => [
                [...self::OFFER, 'card_id' => null, 'name' => 'Not for sale'],
                [...self::OFFER, 'card_id' => 'card_25usd', 'price_usd' => '20.0000'],
                [...self::OFFER, ...$changes],
            ],
        ]);
    }

    /**
     * @param  list<string>  $cards
     */
    private function purchase(string $status, array $cards = []): PromiseInterface
    {
        return Http::response([
            'ok' => true,
            'order' => [
                'id' => 'ord-437891',
                'kind' => 'gift_card',
                'status' => $status,
                'price_usd_per_unit' => '8.1500',
                'total_usd' => '8.1500',
                'cards' => $cards,
            ],
        ]);
    }

    private function createOrderAsGuest(): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'roblox',
            'package_id' => Package::where('primary_sku', 'RBX-PIN-10')->firstOrFail()->id,
            'player_id' => 'Builder_KH',
            'age_verified' => true,
        ]);
    }
}
