<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Limblox signs every webhook with HMAC-SHA256 over "{webhook-id}.{webhook-timestamp}.{raw body}", base64, with the
 * whole secret. An event is only a hint: the order is always read again with GET /orders/{id}.
 */
class LimbloxWebhookTest extends TestCase
{
    use CreatesRobloxOrders, FakesLimblox, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string ORDER_PATH = '/orders/'.self::LIMBLOX_ORDER_ID;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        $this->package = $this->topixPackage('robux_viaid:100', '0.83');
    }

    /**
     * The example of Docs/integrations/limblox/08-testing-and-regression-plan.md, section 7, calculated with the
     * official receiver code.
     */
    public function test_the_signature_of_the_official_method_is_accepted(): void
    {
        config(['services.limblox.webhook_secret' => 'whsec_test_local']);
        $this->travelTo(CarbonImmutable::createFromTimestampUTC(1798365600));
        $body = '{"event":"order.completed","data":{"order":{"id":"m3k9x2p7q4r8s1t6v5w0y3z2","status":"completed"}}}';

        $this->call('POST', '/api/webhooks/limblox', server: $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'webhook-id' => 'msg_demo_1',
            'webhook-timestamp' => '1798365600',
            'webhook-signature' => 'v1,gaOR6dT6cVrC2G/Q2FS6KTVPf7XO0DuVM0WOcvTknJI=',
        ]), content: $body)->assertStatus(200)->assertExactJson(['ok' => true]);

        // The same body with another secret is refused.
        config(['services.limblox.webhook_secret' => 'whsec_other']);
        $this->call('POST', '/api/webhooks/limblox', server: $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'webhook-id' => 'msg_demo_1',
            'webhook-timestamp' => '1798365600',
            'webhook-signature' => 'v1,gaOR6dT6cVrC2G/Q2FS6KTVPf7XO0DuVM0WOcvTknJI=',
        ]), content: $body)->assertStatus(401);
    }

    public function test_a_wrong_or_missing_signature_is_401_and_reads_nothing(): void
    {
        $logs = $this->recordLogs();
        $order = $this->processingOrder();
        $payload = ['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]];
        $now = now()->timestamp;

        $this->sendLimbloxWebhook($payload, signature: 'v1,'.base64_encode('wrong'))->assertStatus(401)->assertJsonPath('error.code', 'WEBHOOK_INVALID_SIGNATURE');
        $this->sendLimbloxWebhook($payload, timestamp: $now - 301)->assertStatus(401);
        $this->sendLimbloxWebhook($payload, timestamp: $now + 301)->assertStatus(401);
        $this->sendLimbloxWebhook($payload, signature: '')->assertStatus(401);
        config(['services.limblox.webhook_secret' => '']);
        $this->sendLimbloxWebhook($payload)->assertStatus(401);

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        Http::assertNothingSent();
        $this->assertStringContainsString('limblox.webhook.invalid_signature', implode("\n", (array) $logs));
        Bus::assertNotDispatched(SendOrderTelegramNotificationJob::class);
    }

    public function test_the_status_in_the_event_is_never_used(): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Factory::response($this->limbloxOrder('failed', [
            'failureReason' => 'instant_transfer_not_delivered',
            'refundState' => 'completed',
        ]))]);
        $order = $this->processingOrder();

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]], event: 'order.completed')
            ->assertStatus(200);

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->fresh()->status, $order->fresh()->failure_reason]);
        $this->assertCount(1, $this->requestsTo(self::ORDER_PATH));
    }

    public function test_an_old_failed_event_does_not_undo_a_delivery(): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Factory::response($this->limbloxOrder('completed'))]);
        $order = $this->processingOrder();

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'failed']]], event: 'order.failed')
            ->assertStatus(200);

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(self::LIMBLOX_REFERENCE, $order->supplier_ref);
        $this->assertSame('0.58', $order->fulfillmentAttempts()->sole()->cost_usd);
    }

    public function test_a_second_event_for_a_completed_order_changes_nothing(): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Factory::response($this->limbloxOrder('completed'))]);
        $order = $this->processingOrder();
        $payload = ['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]];

        $this->sendLimbloxWebhook($payload)->assertStatus(200);
        $this->sendLimbloxWebhook($payload)->assertStatus(200);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertCount(1, $this->requestsTo(self::ORDER_PATH));
        $delivered = Bus::dispatched(SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->order->is($order)
            && $job->notification === OrderNotification::Delivery);
        $this->assertCount(1, $delivered);
        $this->assertSame('✅ [TopUpKH] DELIVERED', $this->messageOf($delivered->first())[0]);
    }

    public function test_a_late_success_completes_an_order_that_waited_for_an_admin(): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Factory::response($this->limbloxOrder('completed'))]);
        $order = $this->unclearOrder();

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]])->assertStatus(200);

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(self::LIMBLOX_REFERENCE, $order->supplier_ref);
        $this->assertSame(self::LIMBLOX_ORDER_ID, $order->fulfillment_ref);
        $attempt = $order->fulfillmentAttempts()->latest('id')->where('status', FulfillmentAttemptStatus::Success)->sole();
        $this->assertSame('0.58', $attempt->cost_usd);
        $delivered = Bus::dispatched(SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->order->is($order)
            && $job->notification === OrderNotification::Delivery);
        $message = $this->messageOf($delivered->sole());
        $this->assertSame(['✅ [TopUpKH] DELIVERED', 'limblox', self::LIMBLOX_ORDER_ID], [$message[0], $message['Supplier'], $message['Supplier ref']]);
    }

    public function test_a_late_failure_tells_the_admin_that_the_order_can_be_settled(): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Factory::response($this->limbloxOrder('failed', [
            'failureReason' => 'instant_transfer_not_delivered',
            'refundState' => 'completed',
        ]))]);
        $order = $this->unclearOrder();

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'failed']]], event: 'order.failed')
            ->assertStatus(200);

        $order->refresh();
        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->status, $order->failure_reason]);
        $this->assertStringContainsString('instant_transfer_not_delivered', $order->fulfillmentAttempts()->latest('id')->sole()->error_message);
        $failed = Bus::dispatched(SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->order->is($order)
            && $job->notification === OrderNotification::Delivery);
        $message = $this->messageOf($failed->sole());
        $this->assertSame(['❌ [TopUpKH] FAILED', AdminAlert::DeliveryFailed->title(), 'supplier_failed'], [$message[0], $message[1], $message['Reason']]);
    }

    public function test_a_test_event_is_ignored(): void
    {
        $this->fakeLimblox();
        $order = $this->processingOrder();

        $this->sendLimbloxWebhook(['test' => true, 'data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]])
            ->assertStatus(200);

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_an_unknown_order_and_an_unknown_event_are_answered_with_200(): void
    {
        $logs = $this->recordLogs();
        $this->processingOrder();

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => 'another-order']]])->assertStatus(200);
        $this->sendLimbloxWebhook(['data' => ['route' => 'instant_transfer']], event: 'seller.limit_warning')->assertStatus(200);

        Http::assertNothingSent();
        $text = implode("\n", (array) $logs);
        $this->assertStringContainsString('limblox.webhook.unknown_order', $text);
        $this->assertStringContainsString('limblox.webhook.without_order', $text);
    }

    public function test_an_error_while_reading_a_late_result_is_logged_and_answered_with_200(): void
    {
        $logs = $this->recordLogs();
        $this->fakeLimblox([self::ORDER_PATH => Factory::failedConnection('cURL error 28: Operation timed out')]);
        $order = $this->unclearOrder();

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]])->assertStatus(200);

        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->fresh()->status, $order->fresh()->failure_reason]);
        $this->assertStringContainsString('limblox.webhook.read_failed', implode("\n", (array) $logs));
    }

    private function processingOrder(): Order
    {
        return $this->createRobloxOrder([
            'status' => OrderStatus::Processing,
            'roblox_user_id' => 156,
            'payment_method' => 'anajakpay',
            'amount_usd' => '0.83',
            'fulfillment_supplier' => 'limblox',
            'fulfillment_ref' => self::LIMBLOX_ORDER_ID,
            'fulfillment_request_ref' => '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7d',
        ], 'robux_viaid:100');
    }

    private function unclearOrder(): Order
    {
        return $this->createRobloxOrder([
            'status' => OrderStatus::ManualReview,
            'failure_reason' => 'delivery_unclear',
            'roblox_user_id' => 156,
            'payment_method' => 'anajakpay',
            'amount_usd' => '0.83',
            'fulfillment_supplier' => 'limblox',
            'fulfillment_ref' => self::LIMBLOX_ORDER_ID,
            'fulfillment_request_ref' => '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7e',
        ], 'robux_viaid:100');
    }
}
