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
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Orders\FulfillmentService;
use Closure;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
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
 * A gift card `RBX-PIN-*` that an admin has linked to GameCore and started is bought there for the order.
 */
class GameCoreGiftCardTest extends TestCase
{
    use CreatesRobloxOrders, FakesGameCore, FakesTopix, RefreshDatabase, RunsDeliveries, RunsTwoWorkers;

    private const int PRODUCT = 170452999;

    private const string CODE = 'ABCD-1234-EFGH';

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
        $this->fakeGameCore([
            '/b2b/orders' => self::gameCoreAccepted(9.97),
            '/b2b/orders/'.self::GAMECORE_ORDER => Http::sequence()
                ->pushResponse(self::gameCoreAnswer(self::gameCoreOrder('processing')))
                ->whenEmpty($this->delivered()),
        ]);
        $this->startAtGameCore($this->card, self::PRODUCT);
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
            ->assertDontSee('gamecore');
        $pin = PinCode::sole();
        $this->assertSame([PinCodeStatus::Used, $order->id, null], [$pin->status, $pin->order_id, $pin->value_usd]);
        $this->assertSame('9.97', (string) $order->fulfillmentAttempts()->sole()->cost_usd);
        Bus::assertDispatched(SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->notification === OrderNotification::Delivery);

        // `{}` and not `[]`, or GameCore refuses the order.
        [$request] = $this->requestsTo('/b2b/orders');
        $this->assertSame(
            '{"items":[{"productId":'.self::PRODUCT.',"quantity":1,"deliveryData":{}}],"externalOrderId":"'.$order->order_number.'","callbackUrl":"https://api.shop.test/api/webhooks/gamecore"}',
            str_replace('\\/', '/', $request->body()),
        );

        // The code is only in the encrypted column and in the answer to the customer.
        $this->assertStringNotContainsString(self::CODE, implode("\n", $logs->getArrayCopy()));
        $this->assertStringNotContainsString(self::CODE, json_encode([DB::table('pin_codes')->get(), DB::table('orders')->get(), DB::table('fulfillment_attempts')->get()]));
    }

    public function test_our_own_codes_are_sold_first(): void
    {
        $this->fakeGameCore();
        $card = Package::where('primary_sku', 'RBX-PIN-10')->sole();
        $this->startAtGameCore($card, 170452111);
        $pin = PinCode::factory()->create();

        $this->deliver($order = $this->createRobloxOrder());

        $this->assertSame([OrderStatus::Completed, $order->id], [$order->status, $pin->fresh()->order_id]);
        $this->assertSame([], $this->requestsTo('/b2b/orders'));
        // Nobody has to refill a stock that GameCore stands behind.
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    /**
     * Two workers, a lost answer or a second click must never buy a second card.
     */
    public function test_a_repeat_sends_the_same_key_and_buys_nothing_again(): void
    {
        $this->fakeGameCore([
            '/b2b/orders' => Http::sequence()->pushFailedConnection()->pushResponse(self::gameCoreError('Internal server error', 500))->pushResponse(self::gameCoreAccepted(9.97)),
            '/b2b/orders/'.self::GAMECORE_ORDER => $this->delivered(),
        ]);
        $this->startAtGameCore($this->card, self::PRODUCT);
        $order = $this->paidCard();
        // An admin links another product while the order is open.
        $this->deliverWhile($order, fn () => $this->card->update(['backup_sku' => 'gamecore:170452955']));

        $requests = $this->requestsTo('/b2b/orders');
        $this->assertCount(3, $requests);
        $this->assertCount(1, array_unique(array_map(fn ($request): string => $request->body().$request->header('X-Idempotency-Key')[0], $requests)));
        $this->assertSame([OrderStatus::Completed, null], [$order->status, $order->failure_reason]);

        $this->app->make(FulfillmentService::class)->fulfill($order);
        $this->deliver($order);
        $this->assertCount(3, $this->requestsTo('/b2b/orders'));
        $this->assertSame(1, PinCode::count());
        $this->assertSame('40.0300', Supplier::where('code', 'gamecore')->value('balance_usd'));
    }

    /**
     * The lock of the job is lost, and both requests are open at the same time.
     */
    public function test_two_workers_at_once_buy_one_card(): void
    {
        $this->fakeGameCore(['/b2b/orders' => $this->openRequest(), '/b2b/orders/'.self::GAMECORE_ORDER => $this->delivered()]);
        $this->startAtGameCore($this->card, self::PRODUCT);
        $order = $this->paidCard();
        $work = fn () => $this->app->make(FulfillmentService::class)->fulfill(Order::findOrFail($order->id));

        $this->answerInTurn($work, self::gameCoreAccepted(9.97), $work, self::gameCoreAccepted(9.97));

        [$first, $second] = $this->requestsTo('/b2b/orders');
        $this->assertSame($first->header('X-Idempotency-Key'), $second->header('X-Idempotency-Key'));
        $this->assertSame([OrderStatus::Completed, self::GAMECORE_ORDER], [$order->refresh()->status, $order->fulfillment_ref]);
        $this->assertSame(1, PinCode::count());
        $this->assertSame('40.0300', Supplier::where('code', 'gamecore')->value('balance_usd'));
    }

    /**
     * GameCore has clearly created nothing, so nobody has the order.
     */
    #[DataProvider('refusals')]
    public function test_a_refused_order_waits_for_an_admin(string $error, int $status, int $tries): void
    {
        $this->fakeGameCore(['/b2b/orders' => self::gameCoreError($error, $status)]);
        $this->startAtGameCore($this->card, self::PRODUCT);

        $this->deliver($order = $this->paidCard());

        $this->assertManualReview($order, 'supplier_failed');
        $this->assertCount($tries, $this->requestsTo('/b2b/orders'));
        // It still never goes to somebody else.
        $this->assertSame('gamecore', $order->boundSupplier());
        $this->assertSame('50.0000', Supplier::where('code', 'gamecore')->value('balance_usd'));
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function refusals(): array
    {
        return [
            'product is gone' => ['Product 170452999 not found or unavailable', 400, 1],
            'region' => ["region_not_allowed: product 170452999 is not available in your site's allowed regions", 400, 1],
            'schema' => ['Expected string', 422, 1],
            // These work later, so the job tries again.
            'parallel order' => ['Concurrent balance modification', 402, 3],
            'wallet of GameCore' => ['platform_wallet_unavailable: Temporarily unavailable, try again later', 503, 3],
            'their timeout' => ['order_create_timeout: this attempt timed out and was rolled back', 503, 3],
            'too many requests' => ['Too many requests. Please try again later.', 429, 3],
        ];
    }

    /**
     * An order may exist, so the admin has to look at GameCore first.
     */
    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_never_looks_like_a_refusal(PromiseInterface|Closure $answer): void
    {
        $this->fakeGameCore(['/b2b/orders' => $answer]);
        $this->startAtGameCore($this->card, self::PRODUCT);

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
            'server error' => [self::gameCoreError('Internal server error', 500)],
            'proxy' => [Factory::response('<html>', 502)],
            'still running' => [self::gameCoreError('order_create_in_progress: retry later', 409)],
            'key with other items' => [self::gameCoreError('idempotency_key_reused_with_different_body: x', 409)],
            'no order number' => [self::gameCoreAnswer(['orders' => []])],
        ];
    }

    public function test_an_empty_wallet_is_reported_with_the_balance_that_gamecore_names(): void
    {
        $this->fakeGameCore(['/b2b/orders' => self::gameCoreError('insufficient_balance: Insufficient balance (available: 4.5)', 402)]);
        $this->startAtGameCore($this->card, self::PRODUCT);

        $this->deliver($order = $this->paidCard());

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->status, $order->failure_reason]);
        $this->assertSame('4.5000', Supplier::where('code', 'gamecore')->value('balance_usd'));
        Bus::assertDispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->details === ['supplier' => 'gamecore', 'balance' => '4.5 USD', 'needed' => '9.97 USD']);
        Bus::assertDispatched(CheckSupplierBalanceJob::class, fn (CheckSupplierBalanceJob $job): bool => $job->supplier === 'gamecore');
        // The next customer cannot pay for something that we cannot buy.
        Exceptions::fake();
        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
    }

    public function test_a_card_that_gamecore_could_not_deliver(): void
    {
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => self::gameCoreAnswer(
            self::gameCoreOrder('failed', item: ['errorCode' => 'OUT_OF_STOCK', 'errorMessage' => 'No codes left']),
        )]);
        $this->startAtGameCore($this->card, self::PRODUCT);

        $this->deliver($order = $this->paidCard());

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed', null], [$order->status, $order->failure_reason, $order->fulfillment_supplier]);
        $this->assertStringContainsString('OUT_OF_STOCK: No codes left', $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertSame(0, PinCode::count());
    }

    /**
     * @param  list<array<string, string>>  $keys
     */
    #[DataProvider('unreadableKeys')]
    public function test_a_card_without_a_readable_code_is_never_bought_again(array $keys): void
    {
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => self::gameCoreAnswer(self::gameCoreOrder(item: ['cdKeys' => $keys]))]);
        $this->startAtGameCore($this->card, self::PRODUCT);

        $this->deliver($order = $this->paidCard());

        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear', 'gamecore'], [$order->status, $order->failure_reason, $order->fulfillment_supplier]);
        $this->assertCount(1, $this->requestsTo('/b2b/orders'));
    }

    /**
     * @return array<string, array{list<array<string, string>>}>
     */
    public static function unreadableKeys(): array
    {
        return ['none' => [[]], 'empty' => [[['code' => ' ']]], 'another field' => [[['pin' => 'X']]], 'two' => [[['code' => 'A'], ['code' => 'B']]]];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('wrongMoney')]
    public function test_test_orders_and_real_money_never_mix(array $settings, string $key): void
    {
        Exceptions::fake();
        $this->fakeGameCore();
        $this->startAtGameCore($this->card, self::PRODUCT);
        config(['services.gamecore.api_key' => $key, ...$settings]);

        $this->deliver($order = $this->paidCard(['payment_method' => 'bakong']));

        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame([], $this->requestsTo('/b2b/orders'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function wrongMoney(): array
    {
        return [
            'invented codes for real money' => [['services.bakong.driver' => 'real'], 'gc_test_0000'],
            'real codes for a mock payment' => [[], 'gc_live_0000'],
        ];
    }

    public function test_a_customer_who_has_really_paid_never_gets_the_code_of_a_test_order(): void
    {
        $this->fakeGameCore(['/b2b/orders' => Factory::response([...json_decode((string) self::gameCoreAccepted()->wait()->getBody(), true), 'isTest' => true])]);
        $this->startAtGameCore($this->card, self::PRODUCT);
        config(['services.gamecore.api_key' => 'gc_live_0000', 'services.bakong.driver' => 'real']);

        $this->deliver($order = $this->paidCard());

        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->status, $order->failure_reason]);
        $this->assertSame(0, PinCode::count());
    }

    /**
     * The price list is up to a minute old.
     */
    public function test_a_product_that_has_changed_is_not_bought(): void
    {
        Exceptions::fake();
        $this->fakeGameCore(['/b2b/catalog/products/'.self::PRODUCT => Http::sequence()
            ->pushResponse(self::gameCoreAnswer(self::gameCoreCard(['name' => '800 Robux', 'wholesalePrice' => 11.00])))
            ->pushResponse(self::gameCoreAnswer(self::gameCoreCard(['name' => '80 Robux', 'wholesalePrice' => 1.00])))
            ->pushResponse(self::gameCoreError('Product not found', 404)),
        ]);
        $this->startAtGameCore($this->card, self::PRODUCT);

        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
        $this->order()->assertStatus(422)->assertJsonPath('error.code', 'PIN_OUT_OF_STOCK');
        $this->assertSame([], $this->requestsTo('/b2b/orders'));
    }

    public function test_before_its_start_a_linked_card_is_sold_like_before(): void
    {
        $this->fakeGameCore();
        $this->startAtGameCore($this->card, self::PRODUCT)->update(['is_paused' => true]);
        $aud = $this->topixPackage('RBX-PIN-800 Robux');
        $aud->update(['primary_sku' => 'RBX-PIN-30 AUD', 'backup_sku' => 'gamecore:170452955']);

        // A card in Robux still comes from Topix. Nobody else has a card in AUD.
        $skus = collect($this->getJson('/api/packages?game=roblox')->json('packages'))->pluck('sku');
        $this->assertContains('RBX-PIN-800 Robux', $skus);
        $this->assertNotContains('RBX-PIN-30 AUD', $skus);
        $this->startAtGameCore($aud, 170452955);
        $aud->update(['sell_price' => '22.99']);
        $this->assertContains('RBX-PIN-30 AUD', collect($this->getJson('/api/packages?game=roblox')->json('packages'))->pluck('sku'));

        SupplierProduct::where('product_code', 'roblox:170452955')->update(['stock_status' => 'OUT_OF_STOCK']);
        $this->assertNotContains('RBX-PIN-30 AUD', collect($this->getJson('/api/packages?game=roblox')->json('packages'))->pluck('sku'));
    }

    private function delivered(): PromiseInterface
    {
        return self::gameCoreAnswer(self::gameCoreOrder(changes: ['totalAmount' => 9.97], item: ['productId' => self::PRODUCT, 'cdKeys' => [['code' => self::CODE]]]));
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
