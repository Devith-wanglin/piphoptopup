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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesGameCore;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * GameCore signs "{timestamp}.{raw body}". An event is only a hint: the order is always read again. Without any event,
 * FulfillOrderJob asks for the result.
 */
class GameCoreWebhookTest extends TestCase
{
    use CreatesRobloxOrders, FakesGameCore, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string CODE = 'ABCD-1234-EFGH';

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

    /**
     * Calculated with the Python code of the documentation.
     */
    public function test_the_signature_of_the_documentation(): void
    {
        $this->travelTo('2026-12-31 10:00:00');
        $body = '{"event_type":"order.completed","data":{"orderCode":"ash-UNKNOWN"}}';
        Http::fake([self::GAMECORE_URL.'/*' => self::gameCoreError('Order not found', 404)]);
        $expected = 'sha256='.hash_hmac('sha256', now()->timestamp.'.'.$body, self::GAMECORE_SECRET);

        $send = fn (string $signature) => $this->call('POST', '/api/webhooks/gamecore', server: $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json', 'X-Webhook-Timestamp' => (string) now()->timestamp, 'X-Webhook-Signature' => $signature,
        ]), content: $body);

        $send(strtoupper($expected))->assertStatus(401);
        // The signature is right. GameCore does not know this order, so the event must come again.
        $send($expected)->assertStatus(500);
    }

    /**
     * @param  array{signature?: string, timestamp?: int}  $changes
     */
    #[DataProvider('forgeries')]
    public function test_a_wrong_signature_changes_nothing(array $changes): void
    {
        $this->freezeSecond();
        $this->sendGameCoreWebhook(...$changes)->assertStatus(401)->assertJsonPath('error.code', 'WEBHOOK_INVALID_SIGNATURE');

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{array{signature?: string, timestamp?: int}}>
     */
    public static function forgeries(): array
    {
        return [
            'none' => [['signature' => '']],
            'without the prefix' => [['signature' => str_repeat('a', 64)]],
            'another secret' => [['signature' => 'sha256='.str_repeat('a', 64)]],
            'an old copy' => [['timestamp' => time() - 86400]],
        ];
    }

    /**
     * GameCore creates the secret with the first event. It repeats an event after 503, but not after 401.
     */
    public function test_without_the_secret_gamecore_must_send_the_event_again(): void
    {
        config(['services.gamecore.webhook_secret' => null]);

        $this->sendGameCoreWebhook()->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_an_event_delivers_the_card_at_once_and_only_once(): void
    {
        $order = $this->sentOrder();
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => $this->delivered()]);

        // The code in the event is not used.
        $this->sendGameCoreWebhook(['items' => [['cdKeys' => [['code' => 'FORGED']]]]])->assertStatus(200);
        $this->sendGameCoreWebhook()->assertStatus(200);

        $order->refresh();
        $this->assertSame([OrderStatus::Completed, 'gamecore'], [$order->status, $order->fulfillment_supplier]);
        $this->assertSame(self::CODE, PinCode::sole()->code);
        $this->assertSame([], $this->requestsTo('/b2b/orders'));
        $this->assertSame(1, $order->fulfillmentAttempts()->count());
    }

    /**
     * The answer with the order number got lost, so only our number connects the event with the order.
     */
    public function test_an_event_finds_an_order_whose_number_got_lost(): void
    {
        $order = $this->sentOrder(['fulfillment_ref' => null, 'status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear']);
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => $this->delivered()]);

        $this->sendGameCoreWebhook()->assertStatus(200);

        $order->refresh();
        $this->assertSame([OrderStatus::Completed, self::GAMECORE_ORDER], [$order->status, $order->fulfillment_ref]);
        $this->assertSame(self::CODE, $order->pinCode->code);
    }

    /**
     * A test server with the same account can use the same order number.
     */
    public function test_an_order_with_another_product_is_not_ours(): void
    {
        $order = $this->sentOrder(['fulfillment_ref' => null, 'fulfillment_request_ref' => 'gamecore:TKH-20250101-0001:1:']);
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => $this->delivered()]);

        $this->sendGameCoreWebhook()->assertStatus(200);

        $this->assertSame([OrderStatus::Processing, null], [$order->fresh()->status, $order->fresh()->fulfillment_ref]);
    }

    public function test_a_failure_after_the_order_was_given_up(): void
    {
        $order = $this->sentOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear']);
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => self::gameCoreAnswer(self::gameCoreOrder('failed'))]);

        $this->sendGameCoreWebhook(event: 'order.failed')->assertStatus(200);

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->fresh()->status, $order->fresh()->failure_reason]);
    }

    public function test_the_admin_hears_about_a_delivery_after_a_refund(): void
    {
        $order = $this->sentOrder(['status' => OrderStatus::Failed, 'failure_reason' => 'supplier_failed']);
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => $this->delivered()]);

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
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => Http::sequence()
            ->pushResponse(self::gameCoreAnswer(self::gameCoreOrder('processing', item: ['status' => 'queued'])))
            ->pushResponse(self::gameCoreError('Internal server error', 500))
            ->pushResponse(self::gameCoreAnswer(self::gameCoreOrder('processing', item: ['status' => 'awaiting_code'])))
            ->whenEmpty($this->delivered())]);

        $this->assertSame(180, $this->deliver($order));

        $this->assertSame(OrderStatus::Completed, $order->status);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_an_order_that_never_ends_goes_to_an_admin(): void
    {
        $order = $this->sentOrder();
        $this->fakeGameCore(['/b2b/orders/'.self::GAMECORE_ORDER => self::gameCoreAnswer(self::gameCoreOrder('processing'))]);

        $this->assertSame(1200, $this->deliver($order));

        $this->assertManualReview($order, 'delivery_unclear', 'gamecore', self::GAMECORE_ORDER);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function sentOrder(array $attributes = []): Order
    {
        $this->card->update(['backup_sku' => 'gamecore:170452999']);

        return $this->createRobloxOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => 'gamecore',
            'fulfillment_ref' => self::GAMECORE_ORDER,
            'fulfillment_request_ref' => 'gamecore:TKH-20250101-0001:170452999:',
            ...$attributes,
        ], 'RBX-PIN-800 Robux');
    }

    private function delivered(): PromiseInterface
    {
        return self::gameCoreAnswer(self::gameCoreOrder(item: ['productId' => 170452999, 'cdKeys' => [['code' => self::CODE]]]));
    }
}
