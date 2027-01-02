<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Orders\FulfillmentService;
use Closure;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesGameCore;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesRoblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\Support\RunsTwoWorkers;
use Tests\TestCase;

/**
 * Instant Transfer comes from Limblox. While Limblox cannot send it, Nexus sends the same amount to the username.
 */
class RobuxFallbackTest extends TestCase
{
    use CreatesOrders, FakesGameCore, FakesLimblox, FakesRoblox, FakesTopix, RefreshDatabase, RunsDeliveries, RunsTwoWorkers;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox(['api_key' => self::LIMBLOX_SANDBOX_KEY]);
        $this->useGameCore();
        config(['services.bakong.mock_paid' => true, 'inventory.guard' => 'enforce']);
        $this->package = $this->topixPackage('robux_viaid:400', '3.99');
    }

    public function test_gamecore_delivers_an_order_while_limblox_has_no_robux(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox();
        $this->fakeGameCore();
        $this->start();
        $this->setLimbloxPool(0);

        // The customer types the name in another way, and gets no question about anything else.
        $created = $this->order('builder_kh')->assertStatus(201)->assertJsonPath('takes_minutes', true);
        $order = Order::sole();
        $this->assertSame(['Builder_KH', 156], [$order->player_id, $order->roblox_user_id]);
        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        $this->deliver($order);

        $this->assertSame(
            [OrderStatus::Completed, 'gamecore', self::GAMECORE_ORDER, self::GAMECORE_ORDER],
            [$order->status, $order->fulfillment_supplier, $order->fulfillment_ref, $order->supplier_ref],
        );
        $this->assertSame('3.31', (string) $order->fulfillmentAttempts()->sole()->cost_usd);
        [$request] = $this->gameCoreOrders();
        $this->assertEquals([
            'product' => 'roblox:robux-username:400',
            'deliveryData' => ['playerId' => 'Builder_KH'],
            'externalId' => $order->idempotencyKey(),
            'amount' => 1,
            'maxTotalPrice' => 3.99,
        ], $request->data());
        $this->assertSame(['Shop '.self::GAMECORE_TOKEN], $request->header('Authorization'));
        foreach (['X-Api-Key', 'X-Idempotency-Key', 'Idempotency-Key', 'Origin'] as $header) {
            $this->assertFalse($request->hasHeader($header), $header);
        }
        // Nobody has asked Limblox to send anything.
        $this->assertSame([], $this->requestsTo('/orders/smart'));
        Bus::assertDispatched(SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->notification === OrderNotification::Delivery);

        // Neither the customer nor the shop page ever reads the name of a supplier.
        $answers = $created->getContent()
            .$this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'completed')->getContent()
            .$this->getJson('/api/packages?game=roblox')->getContent()
            .$this->getJson('/api/stock/roblox')->getContent()
            .$this->getJson('/api/games')->getContent();
        $this->assertDoesNotMatchRegularExpression('/gamecore|nexus|limblox/i', $answers);
    }

    public function test_limblox_delivers_while_it_has_enough(): void
    {
        $this->fakeGameCore();
        $this->fakeLimblox();
        $this->start();
        $this->setLimbloxPool(400);

        $order = $this->paidOrder();
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.robux_route', 'instant_transfer')->assertJsonMissingPath('data.takes_minutes');
        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, 'limblox'], [$order->status, $order->fulfillment_supplier]);
        $this->assertSame([], $this->gameCoreOrders());
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[TestWith([399, []])]
    #[TestWith([5000, ['max_per_order' => 399]])]
    #[TestWith([5000, ['stock_status' => 'API_ERROR']])]
    #[TestWith([5000, ['observed_at' => '2026-01-01 00:00:00']])]
    public function test_gamecore_steps_in_for_a_pool_that_is_too_small_or_not_known(int $robux, array $changes): void
    {
        $this->fakeGameCore();
        $this->start();
        $this->setLimbloxPool($robux, $changes);

        $this->deliver($order = $this->paidOrder());

        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    /**
     * The last check of the pool can be a minute old, or our wallet at Limblox is empty.
     */
    #[TestWith(['NoEligibleRoute', 409])]
    #[TestWith(['InsufficientBalance', 402])]
    #[TestWith(['PriceAboveMaxRate', 409])]
    #[TestWith(['Unauthorized', 401])]
    public function test_gamecore_gets_an_order_that_limblox_has_clearly_refused(string $tag, int $status): void
    {
        $this->fakeGameCore();
        $this->fakeLimblox(['/orders/smart' => $this->limbloxError($tag, $status)]);
        $this->start();
        $this->setLimbloxPool(5000);

        $this->deliver($order = $this->paidOrder());

        $this->assertSame([OrderStatus::Completed, 'gamecore', self::GAMECORE_ORDER], [$order->status, $order->fulfillment_supplier, $order->supplier_ref]);
        $this->assertNull($order->failure_reason);
        $this->assertCount(1, $this->requestsTo('/orders/smart'));
        $this->assertCount(1, $this->gameCoreOrders());
        // An admin can read what has happened.
        $this->assertSame(['failed', 'success'], $order->fulfillmentAttempts()->orderBy('id')->get()->map(fn ($attempt): string => $attempt->status->value)->all());
    }

    /**
     * The old API of Nexus can change the name of a field at any time. Whoever has paid must not wait for the next load of the catalog.
     *
     * @param  bool  $isRefused  Limblox has refused the order first, so the reference with the old name is already saved
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_new_name_of_the_field_reaches_nexus_and_every_repeat_sends_the_same(bool $isRefused): void
    {
        $field = fn (string $id): PromiseInterface => Factory::response(self::gameCoreProduct([
            'deliveryData' => [['id' => $id, 'label' => 'Roblox username', 'required' => true, 'type' => 'text']],
        ]));
        $this->fakeGameCore([
            '/api/v1/products/'.self::GAMECORE_TOP_UP => Http::sequence()->pushResponse($field('userId'))->whenEmpty($field('another')),
            self::GAMECORE_ORDERS_PATH => Http::sequence()->pushFailedConnection()->pushResponse(Factory::response(self::gameCoreOrder('pending'), 201)),
        ]);
        $this->fakeLimblox(['/orders/smart' => $this->limbloxError('NoEligibleRoute', 409)]);
        $this->start();
        $this->setLimbloxPool($isRefused ? 5000 : 0);

        $this->deliver($order = $this->paidOrder());

        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->assertSame("gamecore:{$order->order_number}:".self::GAMECORE_TOP_UP.':userId', $order->fulfillment_request_ref);
        [$first, $second] = $this->gameCoreOrders();
        $this->assertSame(['userId' => 'Builder_KH'], $first['deliveryData']);
        $this->assertSame($first->body(), $second->body());
    }

    /**
     * Limblox may have these orders, or the account cannot receive Robux. A second supplier could deliver them twice.
     */
    #[DataProvider('answersThatKeepTheOrder')]
    public function test_an_order_that_limblox_may_have_never_moves(PromiseInterface|Closure $answer): void
    {
        $this->fakeGameCore();
        $this->fakeLimblox(['/orders/smart' => $answer]);
        $this->start();
        $this->setLimbloxPool(5000);

        $this->deliver($order = $this->paidOrder());

        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame('limblox', $order->boundSupplier());
        $this->assertSame([], $this->gameCoreOrders());

        // Also not when the pool is empty by now and somebody starts the delivery again.
        $this->setLimbloxPool(0);
        $order->update(['status' => OrderStatus::Processing]);
        $this->deliver($order);
        $this->assertSame([], $this->gameCoreOrders());
    }

    /**
     * @return array<string, array{PromiseInterface|Closure}>
     */
    public static function answersThatKeepTheOrder(): array
    {
        return [
            'no answer' => [Factory::failedConnection('cURL error 28: Operation timed out')],
            'server error' => [Factory::response(['_tag' => 'UnexpectedFailure'], 500)],
            'another order with this key' => [Factory::response(['_tag' => 'IdempotencyConflict'], 409)],
            'the account cannot receive more' => [Factory::response(['_tag' => 'OrderRefused', 'reason' => 'receive_limit_exceeded'], 422)],
            'unknown recipient' => [Factory::response(['_tag' => 'RecipientNotFound'], 404)],
        ];
    }

    /**
     * After the first try without an answer, a refusal of the second one proves nothing.
     */
    public function test_a_refusal_after_a_try_without_an_answer_does_not_move_the_order(): void
    {
        $this->fakeGameCore();
        $this->fakeLimblox(['/orders/smart' => Http::sequence()->pushFailedConnection()->pushResponse($this->limbloxError('NoEligibleRoute', 409))]);
        $this->start();
        $this->setLimbloxPool(5000);

        $this->deliver($order = $this->paidOrder());

        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear', 'limblox'], [$order->status, $order->failure_reason, $order->fulfillment_supplier]);
        $this->assertSame([], $this->gameCoreOrders());
    }

    /**
     * The lock of the job is lost. Limblox refuses the first worker, but the request of the second one is still open.
     */
    public function test_an_order_does_not_move_while_another_worker_has_sent_it_to_limblox(): void
    {
        $this->fakeGameCore();
        $this->fakeLimblox(['/orders/smart' => $this->openRequest()]);
        $this->start();
        $this->setLimbloxPool(5000);
        $order = $this->paidOrder();
        $work = fn () => $this->app->make(FulfillmentService::class)->fulfill(Order::findOrFail($order->id));

        $this->answerInTurn($work, $this->limbloxError('NoEligibleRoute', 409), $work, $this->limbloxAccepted());

        $this->assertSame('limblox', $order->refresh()->fulfillment_supplier);
        $this->assertSame(self::LIMBLOX_ORDER_ID, $order->fulfillment_ref);
        $this->assertSame([], $this->gameCoreOrders());
    }

    public function test_an_order_of_gamecore_stays_there_when_limblox_has_robux_again(): void
    {
        $this->fakeGameCore([self::GAMECORE_ORDERS_PATH => Http::sequence()->pushFailedConnection()->pushResponse(Factory::response(self::gameCoreOrder('pending'), 201))]);
        $this->fakeLimblox();
        $this->start();
        $this->setLimbloxPool(0);
        $order = $this->paidOrder();
        Http::fake(function (Request $request): void {
            // As soon as the first request to Nexus was made.
            if (str_ends_with($request->url(), self::GAMECORE_TOP_UPS_PATH)) {
                $this->setLimbloxPool(5000);
            }
        });

        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
        [$first, $second] = $this->gameCoreOrders();
        $this->assertSame($first->body(), $second->body());
    }

    /**
     * Before the payment, the live quote of Limblox can say more than the saved pool.
     */
    #[DataProvider('problemsOfLimblox')]
    public function test_a_customer_can_order_when_only_gamecore_can_deliver(array $answers): void
    {
        Exceptions::fake();
        $this->fakeRoblox();
        $this->fakeLimblox($answers);
        $this->fakeGameCore();
        $this->start();
        $this->setLimbloxPool(5000);

        $this->order()->assertStatus(201);
    }

    /**
     * @return array<string, array{array<string, PromiseInterface|Closure>}>
     */
    public static function problemsOfLimblox(): array
    {
        return [
            'sold out since the last check' => [['/instant/quote' => Factory::response(['kind' => 'unavailable', 'reason' => 'no_stock'])]],
            'the quote does not answer' => [['/instant/quote' => Factory::failedConnection()]],
            'our wallet is empty' => [['/balance' => Factory::response(['balanceUsd' => '0.10', 'dailyRemainingUsd' => '25.00'])]],
        ];
    }

    public function test_an_account_that_roblox_refuses_gets_no_other_supplier(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox(['/instant/quote' => Factory::response(['kind' => 'not_eligible', 'reason' => 'age_check_required'])]);
        $this->fakeGameCore();
        $this->start();
        $this->setLimbloxPool(5000);

        $this->order()->assertStatus(422)->assertJsonPath('error.code', 'ACCOUNT_NOT_ELIGIBLE');
    }

    /**
     * @param  callable(self, SupplierProduct): mixed  $change
     */
    #[DataProvider('reasonsAgainstGameCore')]
    public function test_without_a_good_offer_of_gamecore_the_package_stays_sold_out(callable $change): void
    {
        Exceptions::fake();
        $this->fakeRoblox();
        $this->fakeLimblox(['/instant/quote' => Http::response($this->limbloxQuote('unavailable'))]);
        $this->fakeGameCore();
        $product = $this->start();
        $this->setLimbloxPool(0);
        $change($this, $product);

        $this->order()->assertStatus(409)->assertJsonPath('error.code', 'OUT_OF_STOCK');
        $this->assertSame([], $this->getJson('/api/stock/roblox')->assertJsonPath('status', 'out_of_stock')->json('also_available'));
        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * @return array<string, array{callable(self, SupplierProduct): mixed}>
     */
    public static function reasonsAgainstGameCore(): array
    {
        return [
            'paused' => [fn (self $test, SupplierProduct $product) => $product->update(['is_paused' => true])],
            'not verified' => [fn (self $test, SupplierProduct $product) => $product->mappings()->update(['state' => 'unverified'])],
            'sold out there too' => [fn (self $test, SupplierProduct $product) => $product->update(['stock_status' => 'OUT_OF_STOCK'])],
            'an old stock check' => [fn (self $test, SupplierProduct $product) => $product->update(['observed_at' => now()->subMinutes(6)])],
            'more expensive than our price' => [fn (self $test, SupplierProduct $product) => $product->update(['cost_usd' => 4.00])],
            'another amount' => [fn (self $test, SupplierProduct $product) => $product->update(['details' => [...$product->details, 'amount' => '80 ROBUX']])],
            'switched off' => [fn () => config(['services.gamecore.enabled' => false])],
        ];
    }

    public function test_the_shop_shows_which_amounts_are_left(): void
    {
        $this->fakeGameCore();
        $this->topixPackage('robux_viaid:1000', '8.99');
        $this->start();
        $this->setLimbloxPool(0);

        $this->getJson('/api/stock/roblox')->assertStatus(200)
            ->assertJsonPath('status', 'low_stock')
            ->assertJsonPath('also_available', [400])
            ->assertJsonPath('routes.instant_transfer.also_available', [400])
            ->assertJsonMissingPath('routes.group_payout.also_available');
        // Limblox promises seconds, and GameCore does not.
        $times = collect($this->getJson('/api/packages?game=roblox')->json('packages'))->pluck('delivery_time', 'sku');
        $this->assertSame(['A few minutes', '5-60 seconds'], [$times['robux_viaid:400'], $times['robux_viaid:1000']]);

        $this->setLimbloxPool(9000);
        $this->app['cache']->flush();
        $this->getJson('/api/stock/roblox')->assertJsonPath('status', 'in_stock')->assertJsonPath('also_available', []);
    }

    public function test_group_payout_and_gamepass_stay_with_limblox(): void
    {
        $group = $this->topixPackage('robux_group:400', '3.99');
        $this->fakeGameCore();
        $this->start();
        $group->update(['backup_sku' => 'gamecore:'.self::GAMECORE_TOP_UP]);
        $this->setLimbloxPool(0);

        $this->artisan('inventory:map-packages');

        $this->assertSame(['limblox'], $group->supplierMappings()->with('supplier')->get()->pluck('supplier.code')->all());
    }

    /**
     * The mapping of Limblox is verified too, because the guard wants that.
     */
    private function start(): SupplierProduct
    {
        $product = $this->startAtGameCore($this->package, self::GAMECORE_TOP_UP);
        $this->package->supplierMappings()->update(['state' => 'verified']);

        return $product;
    }

    private function paidOrder(): Order
    {
        return $this->createOrder([
            'player_id' => 'Builder_KH', 'zone_id' => null, 'player_name' => 'Builder', 'roblox_user_id' => 156,
            'status' => OrderStatus::Paid, 'paid_at' => now(),
        ], $this->package);
    }

    private function order(string $username = 'Builder_KH'): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'roblox', 'package_id' => $this->package->id, 'player_id' => $username, 'age_verified' => true,
        ]);
    }
}
