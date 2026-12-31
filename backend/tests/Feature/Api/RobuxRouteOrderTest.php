<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Games\RobloxService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesRoblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Robux by Group Payout and by Gamepass, from the list of packages to the delivery.
 */
class RobuxRouteOrderTest extends TestCase
{
    use FakesLimblox, FakesRoblox, FakesTopix, RefreshDatabase, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox(['api_key' => self::LIMBLOX_SANDBOX_KEY]);
        config(['services.bakong.mock_paid' => true]);
        $this->start('group_payout', 'gamepass');
        $this->fakeRoblox();
        Http::preventStrayRequests();
    }

    public function test_customers_only_see_the_routes_that_are_on_sale(): void
    {
        $this->topixPackage('robux_viaid:100');
        $this->topixPackage('robux_group:100');
        $this->topixPackage('robux_gamepass:100');
        $routes = fn (): array => $this->getJson('/api/games')->json('games.2.robux_send.routes');
        $skus = fn (): array => array_values(array_filter($this->getJson('/api/packages?game=roblox')->json('packages.*.sku'), fn (string $sku): bool => str_starts_with($sku, 'robux')));

        $this->assertSame(['instant_transfer', 'group_payout', 'gamepass'], $routes());
        $this->assertSame(['robux_viaid:100', 'robux_group:100', 'robux_gamepass:100'], $skus());

        SupplierProduct::where('product_code', 'group_payout')->update(['is_paused' => true]);
        $this->assertSame(['instant_transfer', 'gamepass'], $routes());
        $this->assertSame(['robux_viaid:100', 'robux_gamepass:100'], $skus());

        // Topix only has the Robux of the first route.
        config(['services.roblox.supplier_driver' => 'topix']);
        $this->assertSame(['instant_transfer'], $routes());
    }

    public function test_the_list_says_when_the_robux_arrive_and_what_a_gamepass_must_cost(): void
    {
        $this->topixPackage('robux_group:100');
        $this->topixPackage('robux_gamepass:1700');

        $packages = collect($this->getJson('/api/packages?game=roblox')->json('packages'))->keyBy('sku');

        $this->assertSame('A few minutes', $packages['robux_group:100']['delivery_time']);
        $this->assertArrayNotHasKey('gamepass_price_robux', $packages['robux_group:100']);
        $this->assertSame(['5-7 days', 2429], [$packages['robux_gamepass:1700']['delivery_time'], $packages['robux_gamepass:1700']['gamepass_price_robux']]);
    }

    public function test_a_gamepass_is_checked_bought_and_delivered(): void
    {
        $this->fakeGamepass();
        $this->fakeLimblox(['/orders/smart' => $this->limbloxAccepted(changes: ['route' => 'gamepass', 'robloxUserId' => null, 'gamepassId' => '777'])]);
        $package = $this->topixPackage('robux_gamepass:100', '0.95');

        $created = $this->order($package, ['gamepass_id' => '777'])->assertStatus(201)
            ->assertJsonPath('robux_route', 'gamepass')
            ->assertJsonPath('gamepass', ['id' => '777', 'price_robux' => 143]);

        $order = Order::sole();
        $this->assertSame([156, 777], [$order->roblox_user_id, $order->gamepass_id]);
        $this->assertCount(1, $this->requestsTo('/gamepass/quote'));
        $this->assertSame([], $this->requestsTo('/instant/quote'));

        $this->pay($order);

        // Limblox refuses `gamepassId` for the other routes, and an order never changes its route.
        $this->assertSame([
            'robloxUserId' => '156',
            'robux' => 100,
            'maxRatePer1k' => 9.5,
            'allowedRoutes' => ['gamepass'],
            'gamepassId' => '777',
            'externalId' => $order->order_number,
        ], $this->requestsTo('/orders/smart')[0]->data());
        $this->assertSame([OrderStatus::Completed, 'limblox'], [$order->status, $order->fulfillment_supplier]);
        $this->getJson('/api/orders/t/'.$created->json('public_token'))->assertJsonPath('data.status', 'completed');
    }

    /**
     * @param  array<string, mixed>  $gamepass
     */
    #[DataProvider('wrongGamepasses')]
    public function test_nobody_pays_for_a_gamepass_that_no_seller_would_buy(array $gamepass, int $status, string $code): void
    {
        $this->fakeGamepass($gamepass, $status);
        $this->fakeLimblox();

        $this->order($this->topixPackage('robux_gamepass:100'), ['gamepass_id' => '777'])->assertStatus(422)->assertJsonPath('error.code', $code);

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string}>
     */
    public static function wrongGamepasses(): array
    {
        return [
            'an unknown one' => [[], 404, 'GAMEPASS_NOT_FOUND'],
            'of somebody else' => [['Creator' => ['CreatorType' => 'User', 'CreatorTargetId' => 157]], 200, 'GAMEPASS_NOT_OWNED'],
            // Roblox would pay the group.
            'of a group with the same number' => [['Creator' => ['CreatorType' => 'Group', 'CreatorTargetId' => 156]], 200, 'GAMEPASS_NOT_OWNED'],
            'not for sale' => [['IsForSale' => false], 200, 'GAMEPASS_NOT_FOR_SALE'],
            'without a price' => [['PriceInRobux' => null], 200, 'GAMEPASS_WRONG_PRICE'],
            'too cheap' => [['PriceInRobux' => 142], 200, 'GAMEPASS_WRONG_PRICE'],
            'too expensive' => [['PriceInRobux' => 144], 200, 'GAMEPASS_WRONG_PRICE'],
        ];
    }

    public function test_the_customer_reads_the_right_price_of_the_gamepass(): void
    {
        $this->fakeGamepass(['PriceInRobux' => 100]);
        $this->fakeLimblox();

        $this->order($this->topixPackage('robux_gamepass:100'), ['gamepass_id' => '777'])
            ->assertJsonPath('error.message', 'The price of this gamepass must be exactly 143 Robux');
    }

    #[TestWith([[], 422, 'GAMEPASS_NOT_FOUND'])]
    #[TestWith([['gamepass_id' => null], 400, 'VALIDATION_FAILED'])]
    #[TestWith([['gamepass_id' => '0777'], 400, 'VALIDATION_FAILED'])]
    #[TestWith([['gamepass_id' => '777/../1'], 400, 'VALIDATION_FAILED'])]
    #[TestWith([['gamepass_id' => '9999999999999999999'], 400, 'VALIDATION_FAILED'])]
    public function test_a_gamepass_order_needs_the_number_of_a_gamepass(array $extra, int $status, string $code): void
    {
        $this->fakeLimblox();

        $this->order($this->topixPackage('robux_gamepass:100'), $extra)->assertStatus($status)->assertJsonPath('error.code', $code);

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame([], $this->requestsTo('/product-info'));
    }

    public function test_nobody_pays_while_roblox_does_not_answer(): void
    {
        Exceptions::fake();
        $this->fakeGamepass([], 503);
        $this->fakeLimblox();

        $this->order($this->topixPackage('robux_gamepass:100'), ['gamepass_id' => '777'])->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * Then we would have told the customer a price at which nobody buys.
     */
    public function test_nobody_pays_when_limblox_wants_another_price_for_the_gamepass(): void
    {
        Exceptions::fake();
        $this->fakeGamepass();
        $this->fakeLimblox(['/gamepass/quote' => Factory::response(['kind' => 'buyable', 'robux' => 100, 'gamepassPriceRobux' => 150, 'priceUsd' => '0.71'])]);

        $this->order($this->topixPackage('robux_gamepass:100'), ['gamepass_id' => '777'])->assertStatus(503)->assertJsonPath('error.code', 'SUPPLIER_CHECK_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_the_same_key_with_another_gamepass_is_another_purchase(): void
    {
        $this->fakeGamepass();
        $this->fakeLimblox();
        $package = $this->topixPackage('robux_gamepass:100');
        $key = ['Idempotency-Key' => 'gamepass-order-0001'];

        $this->order($package, ['gamepass_id' => '777'], $key)->assertStatus(201);
        $this->order($package, ['gamepass_id' => '777'], $key)->assertStatus(200);
        $this->order($package, ['gamepass_id' => '778'], $key)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertDatabaseCount('orders', 1);
    }

    /**
     * Roblox sells a gamepass only once to each account, so the same seller could not buy it again.
     */
    public function test_a_gamepass_is_used_for_one_paid_order_only(): void
    {
        $this->fakeGamepass();
        $this->fakeLimblox();
        $package = $this->topixPackage('robux_gamepass:100');

        // The first order was never paid, for example because the customer wanted another way to pay.
        $this->order($package, ['gamepass_id' => '777'])->assertStatus(201);
        $this->order($package, ['gamepass_id' => '777'])->assertStatus(201);

        Order::firstOrFail()->update(['paid_at' => now()]);
        $this->order($package, ['gamepass_id' => '777'])->assertStatus(422)->assertJsonPath('error.code', 'GAMEPASS_USED');
        $this->assertDatabaseCount('orders', 2);
    }

    #[TestWith(['robux_group:99', 'robux_group:100'])]
    #[TestWith(['robux_gamepass:24', 'robux_gamepass:25'])]
    #[TestWith(['robux_viaid:9', 'robux_viaid:10'])]
    public function test_an_amount_below_the_minimum_of_the_route_is_not_sold(string $tooSmall, string $enough): void
    {
        $this->fakeLimblox();
        $package = $this->topixPackage($tooSmall);
        $this->topixPackage($enough);

        $skus = $this->getJson('/api/packages?game=roblox')->json('packages.*.sku');

        $this->assertContains($enough, $skus);
        $this->assertNotContains($tooSmall, $skus);
        $this->order($package, ['gamepass_id' => '777'])->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
    }

    /**
     * Then nobody could tell whose group or gamepass it is.
     */
    #[TestWith(['robux_group:100'])]
    #[TestWith(['robux_gamepass:100'])]
    public function test_nobody_pays_without_the_number_of_the_account(string $sku): void
    {
        $this->mock(RobloxService::class)->shouldReceive('lookupPlayer')->andReturn(['username' => 'Builder_KH', 'display_name' => 'Builder', 'user_id' => null]);
        $this->fakeGamepass();
        $this->fakeLimblox();

        $this->order($this->topixPackage($sku), ['gamepass_id' => '777'])->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_member_of_a_group_gets_the_robux_from_the_group(): void
    {
        $this->fakeLimblox(['/orders/smart' => $this->limbloxAccepted(changes: ['route' => 'group_payout'])]);
        $package = $this->topixPackage('robux_group:100', '0.90');

        // The number of a gamepass means nothing here.
        $this->order($package, ['gamepass_id' => '777'])->assertStatus(201)
            ->assertJsonPath('robux_route', 'group_payout')
            ->assertJsonPath('gamepass', null);

        $order = Order::sole();
        $this->assertNull($order->gamepass_id);
        $this->pay($order);
        $body = $this->requestsTo('/orders/smart')[0]->data();
        $this->assertSame([['group'], '156', 100], [$body['allowedRoutes'], $body['robloxUserId'], $body['robux']]);
        $this->assertArrayNotHasKey('gamepassId', $body);
        $this->assertSame(OrderStatus::Completed, $order->status);
    }

    /**
     * Roblox pays only a member of 3 to 14 days, and the owner does not want anybody to pay before that.
     *
     * @param  array<string, mixed>  $changes
     */
    #[TestWith(['not_eligible', [], 422, 'GROUP_NOT_ELIGIBLE'])]
    #[TestWith(['unavailable', [], 409, 'OUT_OF_STOCK'])]
    #[TestWith(['buyable', ['priceUsd' => '1.00'], 503, 'DELIVERY_UNAVAILABLE'])]
    public function test_nobody_pays_for_a_group_that_cannot_send(string $kind, array $changes, int $status, string $code): void
    {
        Exceptions::fake();
        $this->fakeLimblox(['/quote' => Factory::response($this->limbloxGroupQuote($kind, $changes))]);

        $this->order($this->topixPackage('robux_group:100', '0.90'))->assertStatus($status)->assertJsonPath('error.code', $code);

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    public function test_a_route_that_is_stopped_sells_nothing(): void
    {
        $this->fakeGamepass();
        $this->fakeLimblox();
        $packages = [$this->topixPackage('robux_group:100'), $this->topixPackage('robux_gamepass:100'), $instant = $this->topixPackage('robux_viaid:100')];
        SupplierProduct::query()->update(['is_paused' => true]);

        foreach ([$packages[0], $packages[1]] as $package) {
            $this->order($package, ['gamepass_id' => '777'])->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
        }

        // Instant Transfer has a switch of its own.
        $this->order($instant)->assertStatus(201)->assertJsonPath('robux_route', 'instant_transfer');
        $instant->game->update(['robux_paused' => true]);
        $this->order($instant)->assertStatus(503);
        $this->start('gamepass');
        $this->order($packages[1], ['gamepass_id' => '777'])->assertStatus(201);
    }

    public function test_an_order_of_mobile_legends_says_nothing_about_robux(): void
    {
        $this->fakeTopix();

        $created = $this->postJson('/api/orders', ['game' => 'mlbb', 'package_id' => $this->topixPackage()->id, 'player_id' => '123456789', 'zone_id' => '1234'])->assertStatus(201);

        $this->assertArrayNotHasKey('robux_route', $created->json());
    }

    /**
     * Our answer got lost, so the event is the only proof. Limblox does not name the player of a gamepass order.
     */
    #[TestWith(['777', 1])]
    #[TestWith(['778', 0])]
    public function test_a_webhook_finds_a_gamepass_order_without_its_number(string $gamepassId, int $completed): void
    {
        $this->fakeGamepass();
        $this->fakeLimblox(['/orders/*' => fn () => Factory::response($this->limbloxOrder('completed', [
            'route' => 'gamepass', 'robloxUserId' => null, 'gamepassId' => $gamepassId, 'externalId' => Order::sole()->order_number,
        ]))]);
        $this->order($this->topixPackage('robux_gamepass:100'), ['gamepass_id' => '777'])->assertStatus(201);
        Order::sole()->update(['status' => OrderStatus::ManualReview, 'paid_at' => now(), 'failure_reason' => 'delivery_unclear',
            'fulfillment_supplier' => 'limblox', 'fulfillment_request_ref' => '0b8f2e64-6a0c-4f0e-9f7e-0c5a5c1f7a11']);

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);

        $this->assertSame($completed, Order::where('status', OrderStatus::Completed)->count());
    }

    /**
     * Limblox gives the money back by itself for the other routes. A group payout has to be claimed.
     */
    public function test_the_admin_reads_where_to_claim_the_money_of_a_failed_order(): void
    {
        $this->fakeLimblox([
            '/orders/smart' => $this->limbloxAccepted(changes: ['route' => 'group_payout']),
            '/orders/*' => Factory::response($this->limbloxOrder('failed', ['route' => 'group_payout', 'failureReason' => 'insufficient_group_funds'])),
        ]);
        $this->order($this->topixPackage('robux_group:100', '0.90'))->assertStatus(201);
        $order = Order::sole();

        $this->pay($order);

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->status, $order->failure_reason]);
        $this->assertStringEndsWith(
            '(insufficient_group_funds, refund none). Claim our money within 30 days: https://limblox.com/order/group-payout/'.self::LIMBLOX_ORDER_ID,
            $order->fulfillmentAttempts()->sole()->error_message,
        );
    }

    private function start(string ...$routes): void
    {
        SupplierProduct::whereIn('product_code', $routes)->update(['is_paused' => false]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    private function order(Package $package, array $extra = [], array $headers = []): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'roblox', 'package_id' => $package->id, 'player_id' => 'builder_kh', 'age_verified' => true, ...$extra,
        ], $headers);
    }

    private function pay(Order $order): void
    {
        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        $this->deliver($order);
    }
}
