<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesGameCore;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Nexus signs the raw body with the whole shop token. An event is only a hint: the order is always read again. Nexus never repeats an
 * event that got an answer, so FulfillOrderJob asks for the result anyway.
 */
class GameCoreWebhookTest extends TestCase
{
    use CreatesRobloxOrders, FakesGameCore, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string CODE = 'ABCD-1234-EFGH';

    private const string ORDER_PATH = self::GAMECORE_ORDERS_PATH.'/'.self::GAMECORE_ORDER;

    /**
     * An event about an order that we do not have, and its signature, calculated with hmac.new() of Python.
     */
    private const string EVENT = '{"type":"statusChange","order":{"id":4711,"product":"roblox:robux-code:800","externalId":null,"amount":1,"status":"failed"}}';

    private const string SIGNATURE = '3e155b555a4d8ad96a65ac39f379a5385dde852955e943911c595baf9f99fb3e';

    /**
     * The same with the token without the number of the shop, which is a mistake that is easy to make.
     */
    private const string SIGNATURE_WITHOUT_THE_SHOP = 'fcc2586b1fcc88f4715ca3793f58bae61d1944a6b6e8ad57c7a9487c5bdfbb4a';

    private Package $card;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        config(['services.roblox.pin_driver' => 'stock']);
        $this->useGameCore();
        $this->card = $this->topixPackage('RBX-PIN-800 Robux', '10.99');
    }

    #[TestWith([self::SIGNATURE])]
    #[TestWith(['3E155B555A4D8AD96A65AC39F379A5385DDE852955E943911C595BAF9F99FB3E'])]
    public function test_a_right_signature(string $signature): void
    {
        Http::fake([self::GAMECORE_URL.self::GAMECORE_ORDERS_PATH.'/4711' => Factory::response(self::gameCoreOrder('failed', ['id' => 4711]))]);

        $this->postGameCoreWebhook(self::EVENT, $signature)->assertStatus(200);

        // It is not our order, for example one of a test server with the same account.
        $this->assertSame(['GET /4711'], $this->gameCoreOrderPaths());
    }

    #[DataProvider('forgeries')]
    public function test_a_wrong_signature_changes_nothing(string $body, ?string $signature): void
    {
        $this->sentOrder();

        $this->postGameCoreWebhook($body, $signature)->assertStatus(401)->assertJsonPath('error.code', 'WEBHOOK_INVALID_SIGNATURE');

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function forgeries(): array
    {
        return [
            'none' => [self::EVENT, null],
            'empty' => [self::EVENT, ''],
            'another token' => [self::EVENT, hash_hmac('sha256', self::EVENT, '171:test-shop-token')],
            'the token without the shop' => [self::EVENT, self::SIGNATURE_WITHOUT_THE_SHOP],
            'the form of another supplier' => [self::EVENT, 'sha256='.self::SIGNATURE],
            'another order' => [str_replace('4711', '42', self::EVENT), self::SIGNATURE],
            'another space' => [self::EVENT.' ', self::SIGNATURE],
            'an empty body' => ['', self::SIGNATURE],
        ];
    }

    /**
     * With an empty key, everybody could calculate the signature.
     */
    #[TestWith([null])]
    #[TestWith([''])]
    public function test_without_our_token_every_event_is_refused(?string $token): void
    {
        config(['services.gamecore.api_key' => $token]);

        $this->postGameCoreWebhook(self::EVENT, hash_hmac('sha256', self::EVENT, ''))->assertStatus(401);

        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('otherEvents')]
    public function test_other_events_are_accepted_and_ignored(array $payload): void
    {
        $order = $this->sentOrder();

        $this->sendGameCoreWebhook($payload)->assertStatus(200);

        Http::assertNothingSent();
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function otherEvents(): array
    {
        return [
            'the status of products' => [['type' => 'productStatus', 'eventId' => '0b9f6d3e-5a1c-4c47-9a77-2f1d8e2c6b10', 'products' => [
                ['api' => 'v3', 'id' => self::GAMECORE_CARD, 'status' => 'unavailable', 'previousStatus' => 'available', 'changedAt' => '2027-01-02T12:03:00.000Z'],
            ]]],
            'a product of the login kind' => [['type' => 'robloxLogpassVerification', 'order' => self::gameCoreOrder('pending'), 'verification' => ['url' => 'https://verify.test']]],
            'something new' => [['type' => 'somethingNew']],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[TestWith([[]])]
    #[TestWith([['type' => 'statusChange']])]
    #[TestWith([['type' => 'statusChange', 'order' => ['id' => '42/../../v2/shops/my/balance']]])]
    #[TestWith([['type' => 'statusChange', 'order' => ['id' => 0]]])]
    public function test_an_event_that_we_cannot_read_asks_nothing(array $payload): void
    {
        $this->sendGameCoreWebhook($payload)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');

        Http::assertNothingSent();
    }

    public function test_an_event_delivers_the_card_at_once_and_only_once(): void
    {
        $order = $this->sentOrder();
        $this->fakeGameCore([self::ORDER_PATH => $this->delivered($order)]);

        // The code in the event is not used.
        $this->sendGameCoreWebhook(['type' => 'statusChange', 'order' => self::gameCoreOrder(changes: ['cdKeys' => [['code' => 'FORGED']]])])->assertStatus(200);
        $this->sendGameCoreWebhook()->assertStatus(200);

        $order->refresh();
        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->assertSame(self::CODE, PinCode::sole()->code);
        $this->assertSame([], $this->gameCoreOrders());
        $this->assertSame(1, $order->fulfillmentAttempts()->count());
    }

    /**
     * The answer with the order number got lost, so only our own reference connects the event with the order.
     */
    public function test_an_event_finds_an_order_whose_number_got_lost(): void
    {
        $order = $this->sentOrder(['fulfillment_ref' => null, 'status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear']);
        $this->fakeGameCore([self::ORDER_PATH => $this->delivered($order)]);

        $this->sendGameCoreWebhook()->assertStatus(200);

        $order->refresh();
        $this->assertSame([OrderStatus::Completed, self::GAMECORE_ORDER], [$order->status, $order->fulfillment_ref]);
        $this->assertSame(self::CODE, $order->pinCode->code);
    }

    /**
     * A test server with the same token has the same order numbers.
     *
     * @param  array<string, mixed>  $changes  of the order at Nexus
     */
    #[DataProvider('ordersOfSomebodyElse')]
    public function test_an_order_of_another_server_is_not_ours(array $changes): void
    {
        $order = $this->sentOrder(['fulfillment_ref' => null]);
        $this->fakeGameCore([self::ORDER_PATH => Factory::response(self::gameCoreOrder(changes: [
            'product' => self::GAMECORE_CARD, 'externalId' => $order->idempotencyKey(), 'cdKeys' => [['code' => self::CODE]], ...$changes,
        ]))]);

        $this->sendGameCoreWebhook()->assertStatus(200);

        $this->assertSame([OrderStatus::Processing, null], [$order->fresh()->status, $order->fresh()->fulfillment_ref]);
        $this->assertSame(0, PinCode::count());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function ordersOfSomebodyElse(): array
    {
        return [
            'the same order number with another end' => [['externalId' => 'TKH-20250101-0001-0123456789ab']],
            'only the order number' => [['externalId' => 'TKH-20250101-0001']],
            'by hand in the control panel' => [['externalId' => null]],
            'another product' => [['product' => 'roblox:robux-code:2000']],
        ];
    }

    public function test_a_failure_after_the_order_was_given_up(): void
    {
        $order = $this->sentOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear']);
        $this->fakeGameCore([self::ORDER_PATH => Factory::response(self::gameCoreOrder('failed', ['product' => self::GAMECORE_CARD, 'errorCode' => 'PROVIDER_ERROR']))]);

        $this->sendGameCoreWebhook()->assertStatus(200);

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->fresh()->status, $order->fresh()->failure_reason]);
    }

    /**
     * The customer may already have it, so this must not look like an order that nobody has.
     */
    #[TestWith([OrderStatus::ManualReview, 'delivery_unclear'])]
    #[TestWith([OrderStatus::Processing, null])]
    public function test_a_failure_that_nobody_can_confirm_stays_unclear(OrderStatus $status, ?string $reason): void
    {
        $order = $this->sentOrder(['status' => $status, 'failure_reason' => $reason]);
        $this->fakeGameCore([self::ORDER_PATH => Factory::response(self::gameCoreOrder('failed', ['product' => self::GAMECORE_CARD, 'errorCode' => 'DELIVERY_UNCONFIRMED']))]);

        $this->sendGameCoreWebhook()->assertStatus(200);
        $this->deliver($order);

        $this->assertSame(
            [OrderStatus::ManualReview, 'delivery_unclear', 'gamecore', self::GAMECORE_ORDER],
            [$order->status, $order->failure_reason, $order->fulfillment_supplier, $order->fulfillment_ref],
        );
        $this->assertSame([], $this->gameCoreOrders());
    }

    public function test_the_admin_hears_about_a_delivery_after_a_refund(): void
    {
        $order = $this->sentOrder(['status' => OrderStatus::Failed, 'failure_reason' => 'supplier_failed']);
        $this->fakeGameCore([self::ORDER_PATH => $this->delivered($order)]);

        $this->sendGameCoreWebhook()->assertStatus(200);

        $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
        Bus::assertDispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::DeliveryUnclear);
    }

    /**
     * No event ever comes. After 20 minutes the last question still finds the result.
     */
    public function test_the_job_finds_the_result_without_an_event(): void
    {
        $order = $this->sentOrder();
        $this->fakeGameCore([self::ORDER_PATH => Http::sequence()
            ->pushResponse(Factory::response(self::gameCoreOrder('pending')))
            ->pushResponse(self::gameCoreError('SERVER_ERROR', 500))
            ->pushResponse(Factory::response(self::gameCoreOrder('something_new')))
            ->whenEmpty($this->delivered($order))]);

        $this->assertSame(180, $this->deliver($order));

        $this->assertSame(OrderStatus::Completed, $order->status);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    #[TestWith(['pending'])]
    #[TestWith(['partially_completed'])]
    public function test_an_order_that_never_ends_goes_to_an_admin(string $status): void
    {
        $order = $this->sentOrder();
        $this->fakeGameCore([self::ORDER_PATH => Factory::response(self::gameCoreOrder($status))]);

        $this->assertSame(1200, $this->deliver($order));

        $this->assertManualReview($order, 'delivery_unclear', 'gamecore', self::GAMECORE_ORDER);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function sentOrder(array $attributes = []): Order
    {
        $this->card->update(['backup_sku' => 'gamecore:'.self::GAMECORE_CARD]);

        return $this->createRobloxOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => 'gamecore',
            'fulfillment_ref' => self::GAMECORE_ORDER,
            'fulfillment_request_ref' => 'gamecore:TKH-20250101-0001:'.self::GAMECORE_CARD.':',
            ...$attributes,
        ], 'RBX-PIN-800 Robux');
    }

    private function delivered(Order $order): PromiseInterface
    {
        return Factory::response(self::gameCoreOrder(changes: [
            'product' => self::GAMECORE_CARD, 'externalId' => $order->idempotencyKey(), 'cdKeys' => [['code' => self::CODE]],
        ]));
    }
}
