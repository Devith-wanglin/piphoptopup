<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Enums\PinCodeStatus;
use App\Jobs\CheckSupplierBalanceJob;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use App\Models\SupplierProduct;
use App\Services\Orders\FulfillmentService;
use Closure;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesGameCore;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\Support\RunsTwoWorkers;
use Tests\TestCase;

/**
 * A gift card `RBX-PIN-*` that an admin has linked to Nexus and started is bought there for the order.
 */
class GameCoreGiftCardTest extends TestCase
{
    use CreatesRobloxOrders, FakesGameCore, FakesTopix, RefreshDatabase, RunsDeliveries, RunsTwoWorkers;

    private const string CODE = 'ABCD-1234-EFGH';

    private const string ORDER_PATH = self::GAMECORE_ORDERS_PATH.'/'.self::GAMECORE_ORDER;

    private const string SEARCH_PATH = self::GAMECORE_ORDERS_PATH.'/external/*';

    private Package $card;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->seed(DatabaseSeeder::class);
        config(['services.roblox.pin_driver' => 'stock', 'services.bakong.mock_paid' => true, 'inventory.guard' => 'enforce', 'app.url' => 'https://api.shop.test']);
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class, CheckSupplierBalanceJob::class]);
        $this->useGameCore();
        $this->card = $this->topixPackage('RBX-PIN-800 Robux', '10.99');
    }

    public function test_a_customer_buys_a_card_and_reads_its_code(): void
    {
        $logs = $this->recordLogs();
        $this->fakeGameCore([self::ORDER_PATH => Http::sequence()
            ->pushResponse(Factory::response(self::gameCoreOrder('pending', ['product' => self::GAMECORE_CARD])))
            ->whenEmpty($this->delivered())]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);
        $listed = collect($this->getJson('/api/packages?game=roblox')->json('packages'))->firstWhere('sku', 'RBX-PIN-800 Robux');
        $this->assertSame(['pin_stock', '1-3 minutes'], [$listed['delivery_type'], $listed['delivery_time']]);

        $this->order()->assertStatus(201);
        $order = Order::sole();
        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        $seconds = $this->deliver($order);

        $this->assertSame(60, $seconds);
        $this->assertSame([OrderStatus::Completed, 'gamecore', self::GAMECORE_ORDER], [$order->status, $order->fulfillment_supplier, $order->fulfillment_ref]);
        $this->getJson("/api/orders/t/{$order->public_token}")->assertStatus(200)
            ->assertJsonPath('data.delivered_pin', self::CODE)
            ->assertDontSee('gamecore')
            ->assertDontSee('nexus');
        $pin = PinCode::sole();
        $this->assertSame([PinCodeStatus::Used, $order->id, null], [$pin->status, $pin->order_id, $pin->value_usd]);
        $this->assertSame('9.97', (string) $order->fulfillmentAttempts()->sole()->cost_usd);
        Bus::assertDispatched(SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->notification === OrderNotification::Delivery);

        [$request] = $this->gameCoreOrders();
        // `{}` and not `[]`. The body never names an address or allows two orders.
        $this->assertStringContainsString('"deliveryData":{}', $request->body());
        $this->assertEqualsCanonicalizing(['product', 'deliveryData', 'externalId', 'amount', 'maxTotalPrice'], array_keys($request->data()));
        $this->assertSame([self::GAMECORE_CARD, $order->idempotencyKey(), 1, 10.99], [$request['product'], $request['externalId'], $request['amount'], (float) $request['maxTotalPrice']]);
        // The order was clear at once, so nobody had to search for it.
        $this->assertSame(['POST ', 'GET /42', 'GET /42'], $this->gameCoreOrderPaths());

        // The code is only in the encrypted column and in the answer to the customer. The token is nowhere.
        $saved = json_encode([DB::table('pin_codes')->get(), DB::table('orders')->get(), DB::table('fulfillment_attempts')->get()]);
        foreach ([implode("\n", $logs->getArrayCopy()), $saved] as $text) {
            $this->assertStringNotContainsString(self::CODE, $text);
            $this->assertStringNotContainsString(self::GAMECORE_TOKEN, $text);
        }
    }

    /**
     * Nexus can deliver within the first request. The code in that answer is the same as in the order.
     */
    public function test_a_card_that_is_delivered_at_once(): void
    {
        $this->fakeGameCore([self::GAMECORE_ORDERS_PATH => $this->delivered(201), self::ORDER_PATH => $this->delivered()]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->assertSame(0, $this->deliver($order = $this->paidCard()));

        $this->assertSame([OrderStatus::Completed, self::CODE], [$order->status, $order->pinCode->code]);
        $this->assertCount(1, $this->gameCoreOrders());
    }

    public function test_our_own_codes_are_sold_first(): void
    {
        $this->fakeGameCore();
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);
        $pin = PinCode::factory()->create();

        $this->deliver($order = $this->createRobloxOrder());

        $this->assertSame([OrderStatus::Completed, $order->id], [$order->status, $pin->fresh()->order_id]);
        $this->assertSame([], $this->gameCoreOrders());
    }

    /**
     * Two workers, a lost answer or a second click must never buy a second card. Nexus knows none of the lost requests, so they are
     * sent again as they were.
     */
    public function test_a_repeat_asks_first_and_then_sends_the_same_order(): void
    {
        $this->fakeGameCore([
            self::GAMECORE_ORDERS_PATH => Http::sequence()->pushFailedConnection()->pushResponse(self::gameCoreError('SERVER_ERROR', 500))->whenEmpty($this->delivered(201)),
            self::ORDER_PATH => $this->delivered(),
        ]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);
        $order = $this->paidCard();
        // An admin links another product while the order is open.
        $this->deliverWhile($order, fn () => $this->card->update(['backup_sku' => 'gamecore:roblox:robux-code:2000']));

        $search = 'GET /external/'.$order->idempotencyKey();
        $this->assertSame(['POST ', $search, 'POST ', $search, 'POST ', 'GET /42'], $this->gameCoreOrderPaths());
        $this->assertCount(1, array_unique(array_map(fn (Request $request): string => $request->body(), $this->gameCoreOrders())));
        $this->assertSame([OrderStatus::Completed, null], [$order->status, $order->failure_reason]);

        $this->app->make(FulfillmentService::class)->fulfill($order);
        $this->deliver($order);
        $this->assertCount(3, $this->gameCoreOrders());
        $this->assertSame(1, PinCode::count());
    }

    /**
     * The first request has arrived, but its answer got lost.
     */
    #[DataProvider('foundOrders')]
    public function test_an_order_that_nexus_already_has_is_not_sent_again(Closure $found): void
    {
        $this->fakeGameCore([
            self::GAMECORE_ORDERS_PATH => Factory::failedConnection(),
            self::SEARCH_PATH => $found,
            self::ORDER_PATH => $this->delivered(),
        ]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertSame([OrderStatus::Completed, self::GAMECORE_ORDER, null], [$order->status, $order->fulfillment_ref, $order->failure_reason]);
        $this->assertSame(self::CODE, $order->pinCode->code);
        $this->assertCount(1, $this->gameCoreOrders());
    }

    /**
     * The documentation has no example of this answer.
     *
     * @return array<string, array{Closure}>
     */
    public static function foundOrders(): array
    {
        $order = ['product' => self::GAMECORE_CARD];

        return [
            'one order' => [self::gameCoreFound(false, $order)],
            'a list' => [self::gameCoreFound(true, $order)],
            'a failed one before it' => [self::gameCoreFound(true, [...$order, 'id' => 41, 'status' => 'failed'], $order)],
            'a failed one after it' => [self::gameCoreFound(true, $order, [...$order, 'id' => 43, 'status' => 'failed'])],
        ];
    }

    /**
     * The answer got lost, and nobody can say whether the card was delivered. This order is `failed` at Nexus, so the same request would
     * buy a second card.
     */
    public function test_a_delivery_that_nobody_can_confirm_is_never_bought_again(): void
    {
        $failed = ['product' => self::GAMECORE_CARD, 'status' => 'failed', 'errorCode' => 'DELIVERY_UNCONFIRMED'];
        $this->fakeGameCore([
            self::GAMECORE_ORDERS_PATH => Factory::failedConnection(),
            self::SEARCH_PATH => self::gameCoreFound(false, $failed),
            self::ORDER_PATH => Factory::response(self::gameCoreOrder(changes: $failed)),
        ]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertManualReview($order, 'delivery_unclear', 'gamecore', self::GAMECORE_ORDER);
        $this->assertCount(1, $this->gameCoreOrders());
        // Somebody starts the delivery once more.
        $order->update(['status' => OrderStatus::Processing]);
        $this->deliver($order);
        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->status, $order->failure_reason]);
        $this->assertCount(1, $this->gameCoreOrders());
    }

    /**
     * Nexus says it in the answer to the order. Its search may leave out orders that have failed, so "not found" would prove nothing. The
     * documentation says: do not order again for the same account before the support has checked.
     */
    public function test_a_delivery_that_nobody_can_confirm_and_nobody_can_find_is_never_bought_again(): void
    {
        $this->fakeGameCore([self::GAMECORE_ORDERS_PATH => self::gameCoreError('DELIVERY_UNCONFIRMED', 500, ['errorId' => '019473a2-7c3f-7000-8000-000000000001'])]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertManualReview($order, 'delivery_unclear', 'gamecore');
        $this->assertSame(['POST '], $this->gameCoreOrderPaths());
    }

    /**
     * The same, but Nexus says it only after it has accepted the order.
     */
    public function test_an_accepted_order_that_nobody_can_confirm_waits_for_an_admin_at_once(): void
    {
        $this->fakeGameCore([self::ORDER_PATH => Factory::response(self::gameCoreOrder('failed', ['product' => self::GAMECORE_CARD, 'errorCode' => 'DELIVERY_UNCONFIRMED']))]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->assertSame(0, $this->deliver($order = $this->paidCard()));

        $this->assertManualReview($order, 'delivery_unclear', 'gamecore', self::GAMECORE_ORDER);
        $this->assertCount(1, $this->gameCoreOrders());
    }

    /**
     * Without a clear answer to the search, nothing is sent.
     */
    #[DataProvider('unclearSearches')]
    public function test_nothing_is_sent_again_while_nobody_knows_about_the_first_request(PromiseInterface|Closure $answer): void
    {
        $this->fakeGameCore([self::GAMECORE_ORDERS_PATH => Factory::failedConnection(), self::SEARCH_PATH => $answer]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertManualReview($order, 'delivery_unclear', 'gamecore');
        $this->assertCount(1, $this->gameCoreOrders());
    }

    /**
     * @return array<string, array{PromiseInterface|Closure}>
     */
    public static function unclearSearches(): array
    {
        return [
            'no answer' => [Factory::failedConnection()],
            'server error' => [self::gameCoreError('SERVER_ERROR', 500)],
            'proxy' => [Factory::response('<html>', 502)],
            'rejected token' => [self::gameCoreError('UNAUTHORIZED', 401)],
            'another product' => [self::gameCoreFound(false, ['product' => 'roblox:robux-code:2000'])],
            'another number' => [self::gameCoreFound(false, ['product' => self::GAMECORE_CARD, 'externalId' => 'TKH-20250101-0001-0123456789ab'])],
            'not an order' => [Factory::response(['ok' => true])],
        ];
    }

    public function test_an_empty_list_means_that_nexus_has_no_order(): void
    {
        $this->fakeGameCore([
            self::GAMECORE_ORDERS_PATH => Http::sequence()->pushFailedConnection()->whenEmpty($this->delivered(201)),
            self::SEARCH_PATH => Factory::response([]),
            self::ORDER_PATH => $this->delivered(),
        ]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertCount(2, $this->gameCoreOrders());
    }

    /**
     * The lock of the job is lost, and both requests are open at the same time.
     */
    public function test_two_workers_at_once_buy_one_card(): void
    {
        $this->fakeGameCore([self::GAMECORE_ORDERS_PATH => $this->openRequest(), self::ORDER_PATH => $this->delivered()]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);
        $order = $this->paidCard();
        $work = fn () => $this->app->make(FulfillmentService::class)->fulfill(Order::findOrFail($order->id));

        $this->answerInTurn($work, $this->delivered(201), $work, $this->delivered(201));

        [$first, $second] = $this->gameCoreOrders();
        $this->assertSame([$first['externalId'], $first->body()], [$second['externalId'], $second->body()]);
        $this->assertSame([OrderStatus::Completed, self::GAMECORE_ORDER], [$order->refresh()->status, $order->fulfillment_ref]);
        $this->assertSame(1, PinCode::count());
    }

    /**
     * Nexus can report the result before we have the answer to our request.
     */
    public function test_an_event_that_is_faster_than_the_answer_changes_nothing(): void
    {
        $order = $this->paidCard();
        $delivered = self::gameCoreOrder(changes: ['product' => self::GAMECORE_CARD, 'externalId' => $order->idempotencyKey(), 'cdKeys' => [['code' => self::CODE]]]);
        $this->fakeGameCore([
            self::GAMECORE_ORDERS_PATH => function () use ($delivered): PromiseInterface {
                $this->sendGameCoreWebhook(['type' => 'statusChange', 'order' => $delivered])->assertStatus(200);

                return Factory::response($delivered, 201);
            },
            self::ORDER_PATH => Factory::response($delivered),
        ]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, self::GAMECORE_ORDER, null], [$order->status, $order->fulfillment_ref, $order->failure_reason]);
        $this->assertSame(self::CODE, PinCode::sole()->code);
        $this->assertCount(1, $this->gameCoreOrders());
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    /**
     * Nexus has clearly created nothing, so nobody has the order.
     */
    #[DataProvider('refusals')]
    public function test_a_refused_order_waits_for_an_admin(string $code, int $status, int $tries, string $reason = 'supplier_failed'): void
    {
        $this->fakeGameCore([self::GAMECORE_ORDERS_PATH => self::gameCoreError($code, $status)]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        // Nobody had to search for it, because every one of these tries was a first one.
        $this->assertSame(array_fill(0, $tries, 'POST '), $this->gameCoreOrderPaths());
        $this->assertSame([OrderStatus::ManualReview, $reason, null], [$order->status, $order->failure_reason, $order->fulfillment_supplier]);
        $this->assertStringContainsString($code, $order->fulfillmentAttempts()->latest('id')->first()->error_message);
        // It still never goes to somebody else.
        $this->assertSame('gamecore', $order->boundSupplier());
    }

    /**
     * Every code of the documentation with which Nexus refuses a request.
     *
     * @return array<string, array{0: string, 1: int, 2: int, 3?: string}>
     */
    public static function refusals(): array
    {
        return [
            'INVALID_CREDENTIALS' => ['INVALID_CREDENTIALS', 400, 1],
            'INVALID_AMOUNT' => ['INVALID_AMOUNT', 400, 1],
            'PRODUCT_NOT_FOUND' => ['PRODUCT_NOT_FOUND', 400, 1, 'out_of_stock'],
            'NOT_ENOUGH_SHOP_BALANCE' => ['NOT_ENOUGH_SHOP_BALANCE', 400, 1],
            'NOT_ENOUGH_STOCK' => ['NOT_ENOUGH_STOCK', 400, 1, 'out_of_stock'],
            'USER_REACH_LIMIT' => ['USER_REACH_LIMIT', 400, 1],
            'REGION_RESTRICTED' => ['REGION_RESTRICTED', 400, 1],
            'PRODUCT_ALREADY_BOUGHT' => ['PRODUCT_ALREADY_BOUGHT', 400, 1],
            'BAD_REQUEST' => ['BAD_REQUEST', 400, 1],
            'UNAUTHORIZED' => ['UNAUTHORIZED', 401, 1],
            'SHOP_DISABLED' => ['SHOP_DISABLED', 403, 1],
            'PRICE_CHANGED' => ['PRICE_CHANGED', 409, 1],
            // These work later, so the job tries again.
            'PROVIDER_ERROR' => ['PROVIDER_ERROR', 503, 3],
            'PROVIDER_CANCELLED' => ['PROVIDER_CANCELLED', 503, 3],
            'ROBLOX_SUPERPASS_UNAVAILABLE' => ['ROBLOX_SUPERPASS_UNAVAILABLE', 503, 3],
            'too many requests' => ['rate_limited', 429, 3],
        ];
    }

    /**
     * An order may exist, so the admin has to look at Nexus first.
     */
    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_never_looks_like_a_refusal(PromiseInterface|Closure $answer): void
    {
        $this->fakeGameCore([self::GAMECORE_ORDERS_PATH => $answer]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertManualReview($order, 'delivery_unclear', 'gamecore');
    }

    /**
     * @return array<string, array{PromiseInterface|Closure}>
     */
    public static function unclearAnswers(): array
    {
        return [
            'no answer' => [Factory::failedConnection()],
            'DUPLICATE_EXTERNAL_ID' => [self::gameCoreError('DUPLICATE_EXTERNAL_ID', 409)],
            'SERVER_ERROR' => [self::gameCoreError('SERVER_ERROR', 500)],
            'UNKNOWN_ERROR' => [self::gameCoreError('UNKNOWN_ERROR', 500)],
            'a new code with 503' => [self::gameCoreError('SOMETHING_NEW', 503)],
            'PROVIDER_ERROR with another status' => [self::gameCoreError('PROVIDER_ERROR', 500)],
            'proxy' => [Factory::response('<html>', 502)],
            'proxy that is busy' => [Factory::response('<html>', 503)],
            'a page instead of an answer' => [Factory::response('<html>', 400)],
            'no order number' => [Factory::response(['status' => 'pending'], 201)],
        ];
    }

    public function test_an_empty_wallet_is_reported(): void
    {
        $this->fakeGameCore([
            self::GAMECORE_ORDERS_PATH => self::gameCoreError('NOT_ENOUGH_SHOP_BALANCE', 400),
            '/api/v2/shops/my/balance' => Http::sequence()->pushResponse(Factory::response(['balance' => 4.5]))->whenEmpty(Factory::response(['balance' => 50])),
        ]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);
        Exceptions::fake();

        // The balance is asked before the customer pays, so nobody pays for something that we cannot buy.
        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
        $this->assertDatabaseCount('orders', 0);
        $isLow = fn (NotifyAdminJob $job): bool => ($job->details['supplier'] ?? null) === 'gamecore' && ($job->details['needed'] ?? null) === '9.97 USD';
        Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
        Bus::assertDispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $isLow($job) && $job->details['balance'] === '4.5 USD');

        // Another order has used the money after the payment.
        $this->app['cache']->flush();
        $this->deliver($order = $this->paidCard());
        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->status, $order->failure_reason]);
        $this->assertCount(2, Bus::dispatched(NotifyAdminJob::class, $isLow));
        Bus::assertDispatched(CheckSupplierBalanceJob::class, fn (CheckSupplierBalanceJob $job): bool => $job->supplier === 'gamecore');
    }

    public function test_without_an_answer_about_the_balance_nobody_can_pay(): void
    {
        Exceptions::fake();
        $this->fakeGameCore(['/api/v2/shops/my/balance' => self::gameCoreError('SERVER_ERROR', 500)]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->order()->assertStatus(503);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_card_that_nexus_could_not_deliver(): void
    {
        $this->fakeGameCore([self::ORDER_PATH => Factory::response(self::gameCoreOrder('failed', ['product' => self::GAMECORE_CARD, 'errorCode' => 'PROVIDER_CANCELLED']))]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed', null], [$order->status, $order->failure_reason, $order->fulfillment_supplier]);
        $this->assertStringContainsString('PROVIDER_CANCELLED', $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertSame(0, PinCode::count());
        $this->assertCount(1, $this->gameCoreOrders());
    }

    /**
     * @param  list<array<string, string>>|null  $keys
     */
    #[DataProvider('unreadableKeys')]
    public function test_a_card_without_a_readable_code_is_never_bought_again(?array $keys): void
    {
        $this->fakeGameCore([self::ORDER_PATH => Factory::response(self::gameCoreOrder(changes: ['product' => self::GAMECORE_CARD, 'cdKeys' => $keys]))]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear', 'gamecore'], [$order->status, $order->failure_reason, $order->fulfillment_supplier]);
        $this->assertCount(1, $this->gameCoreOrders());
    }

    /**
     * @return array<string, array{list<array<string, string>>|null}>
     */
    public static function unreadableKeys(): array
    {
        return [
            'null' => [null], 'none' => [[]], 'empty' => [[['code' => ' ']]], 'another field' => [[['url' => 'https://redeem.test']]],
            'two' => [[['code' => 'A'], ['code' => 'B']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('wrongMoney')]
    public function test_the_sandbox_and_real_money_never_mix(array $settings): void
    {
        Exceptions::fake();
        $this->fakeGameCore();
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);
        Http::fake([self::GAMECORE_LIVE_URL.'/*' => Factory::response([], 500)]);
        config($settings);

        $this->deliver($order = $this->paidCard(['payment_method' => 'bakong']));

        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame([], $this->gameCoreOrders());
        $this->order()->assertStatus(503);
        $this->assertDatabaseCount('orders', 1);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function wrongMoney(): array
    {
        return [
            'invented codes for real money' => [['services.bakong.driver' => 'real']],
            'real codes for a mock payment' => [['services.gamecore.base_url' => self::GAMECORE_LIVE_URL]],
        ];
    }

    public function test_real_money_buys_from_the_real_shop(): void
    {
        $this->useGameCore(['base_url' => self::GAMECORE_LIVE_URL]);
        config(['services.bakong.driver' => 'real']);
        $this->fakeGameCore([self::ORDER_PATH => $this->delivered()]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertSame([OrderStatus::Completed, self::CODE], [$order->status, $order->pinCode->code]);
        $this->assertSame(self::GAMECORE_LIVE_URL.self::GAMECORE_ORDERS_PATH, $this->gameCoreOrders()[0]->url());
    }

    /**
     * The price list is up to a minute old.
     *
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('changedProducts')]
    public function test_a_product_that_has_changed_is_not_bought(array $changes, string $error): void
    {
        Exceptions::fake();
        $this->fakeGameCore(['/api/v3/products/'.self::GAMECORE_CARD => Factory::response(self::gameCoreCard($changes))]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->assertSame($error, $this->order()->json('error.code'));
        $this->assertDatabaseCount('orders', 0);
        // The customer has paid before the change.
        $this->deliver($order = $this->paidCard());
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame([], $this->gameCoreOrders());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function changedProducts(): array
    {
        return [
            'more expensive than our price' => [['price' => 11.00], 'DELIVERY_UNAVAILABLE'],
            'not for sale' => [['price' => 0], 'PIN_OUT_OF_STOCK'],
            'wants something from the customer' => [['deliveryData' => self::gameCoreProduct()['deliveryData']], 'DELIVERY_UNAVAILABLE'],
            'only in large numbers' => [['amountType' => ['type' => 'multiple', 'min' => 50, 'step' => 1]], 'DELIVERY_UNAVAILABLE'],
        ];
    }

    public function test_a_product_that_is_gone_is_sold_out(): void
    {
        // The real answer has no JSON.
        $this->fakeGameCore(['/api/v3/products/'.self::GAMECORE_CARD => Factory::response('404 Not Found', 404)]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->order()->assertStatus(422)->assertJsonPath('error.code', 'PIN_OUT_OF_STOCK');
        $this->assertSame([], $this->gameCoreOrders());
    }

    /**
     * More orders than usual fail or are late. New customers do not see such a product, but whoever has paid gets it.
     */
    public function test_a_paid_order_for_a_product_with_trouble_is_still_sent(): void
    {
        $this->fakeGameCore([
            '/api/v3/products/'.self::GAMECORE_CARD => Factory::response(self::gameCoreCard(['status' => 'degraded'])),
            self::ORDER_PATH => $this->delivered(),
        ]);
        $this->startAtGameCore($this->card, self::GAMECORE_CARD);

        $this->deliver($order = $this->paidCard());

        $this->assertSame(OrderStatus::Completed, $order->status);
    }

    public function test_before_its_start_a_linked_card_is_sold_like_before(): void
    {
        $this->fakeGameCore();
        $this->startAtGameCore($this->card, self::GAMECORE_CARD)->update(['is_paused' => true]);
        $skus = fn (): array => collect($this->getJson('/api/packages?game=roblox')->json('packages'))->pluck('sku')->all();

        // A card in Robux still comes from Topix, unless Topix does not have it.
        $this->assertContains('RBX-PIN-800 Robux', $skus());
        $atTopix = $this->card->supplierMappings()->whereRelation('supplier', 'code', 'topix')->sole()->product;
        $atTopix->update(['stock_status' => 'OUT_OF_STOCK']);
        $this->assertNotContains('RBX-PIN-800 Robux', $skus());

        SupplierProduct::where('product_code', self::GAMECORE_CARD)->update(['is_paused' => false]);
        $this->assertContains('RBX-PIN-800 Robux', $skus());
        SupplierProduct::where('product_code', self::GAMECORE_CARD)->update(['stock_status' => 'OUT_OF_STOCK']);
        $this->assertNotContains('RBX-PIN-800 Robux', $skus());
    }

    private function delivered(int $status = 200): PromiseInterface
    {
        return Factory::response(self::gameCoreOrder(changes: [
            'product' => self::GAMECORE_CARD, 'totalPrice' => 9.97, 'deliveryData' => [], 'cdKeys' => [['code' => self::CODE, 'expireAt' => '2028-01-01T00:00:00.000Z']],
        ]), $status);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function paidCard(array $attributes = []): Order
    {
        return $this->createRobloxOrder($attributes, 'RBX-PIN-800 Robux');
    }

    /**
     * Something happens after the first try.
     */
    private function deliverWhile(Order $order, callable $change): void
    {
        config(['queue.default' => 'database']);
        FulfillOrderJob::dispatch($order);
        $this->workOnce('high');
        $change();
        $this->work('high');
        $order->refresh();
    }

    private function order(): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'roblox', 'package_id' => $this->card->id, 'player_id' => 'Builder_KH', 'age_verified' => true,
        ]);
    }
}
