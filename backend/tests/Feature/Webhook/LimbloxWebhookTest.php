<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryPendingException;
use App\Jobs\CheckSupplierBalanceJob;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Orders\FulfillmentService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
        $this->fakeLimblox();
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
        // As on the server, the job runs after the answer to the webhook.
        config(['queue.default' => 'database']);
        $order = $this->processingOrder();

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]], event: 'order.completed')
            ->assertStatus(200);
        $this->work('high');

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
        $this->fakeLimblox(['/orders/another-order' => Factory::response($this->limbloxOrder('completed', ['externalId' => 'another-shop']))]);
        $order = $this->processingOrder();

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => 'another-order']]])->assertStatus(200);
        $this->sendLimbloxWebhook(['data' => ['route' => 'instant_transfer']], event: 'seller.limit_warning')->assertStatus(200);

        // Limblox was asked whether the unknown order is one of ours.
        Http::assertSentCount(1);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        $text = implode("\n", (array) $logs);
        $this->assertStringContainsString('limblox.webhook.unknown_order', $text);
        $this->assertStringContainsString('limblox.webhook.without_order', $text);
    }

    /**
     * Limblox sends an event again that was not answered with 2xx, so the result is not lost.
     */
    public function test_an_error_while_reading_a_late_result_is_logged_and_the_event_is_repeated(): void
    {
        $logs = $this->recordLogs();
        $this->fakeLimblox([self::ORDER_PATH => Http::sequence([
            Factory::failedConnection('cURL error 28: Operation timed out'),
            Factory::response($this->limbloxOrder('completed')),
        ])]);
        $order = $this->unclearOrder();
        $payload = ['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]];

        $this->sendLimbloxWebhook($payload)->assertStatus(500);
        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->fresh()->status, $order->fresh()->failure_reason]);
        $this->assertStringContainsString('limblox.webhook.read_failed', implode("\n", (array) $logs));

        $this->sendLimbloxWebhook($payload)->assertStatus(200);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    /**
     * The answer with the number was lost. The event does not have our order number, but GET /orders/{id} does.
     *
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('ordersWithoutANumber')]
    public function test_an_order_whose_number_was_lost_is_completed(array $state, int $alerts): void
    {
        $this->fakeLimblox();
        $order = $this->unclearOrder(['fulfillment_ref' => null, ...$state]);

        foreach (range(1, 2) as $ignored) {
            $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);
        }

        $order->refresh();
        $this->assertSame(
            [OrderStatus::Completed, 'limblox', self::LIMBLOX_ORDER_ID, self::LIMBLOX_REFERENCE],
            [$order->status, $order->fulfillment_supplier, $order->fulfillment_ref, $order->supplier_ref],
        );
        $this->assertSame([], $this->requestsTo('/orders/smart'));
        Bus::assertDispatchedTimes(NotifyAdminJob::class, $alerts);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function ordersWithoutANumber(): array
    {
        return [
            'request is open' => [['status' => OrderStatus::Processing, 'failure_reason' => null], 0],
            'unclear' => [[], 0],
            // The admin has read that nobody has the order.
            'refused' => [['failure_reason' => 'supplier_failed', 'fulfillment_supplier' => null], 1],
        ];
    }

    /**
     * An admin has delivered the order by hand or paid the money back, and Limblox delivers it too.
     */
    #[DataProvider('settledStatuses')]
    public function test_the_admin_hears_once_that_limblox_has_delivered_a_settled_order(OrderStatus $status): void
    {
        $this->fakeLimblox();
        $order = $this->unclearOrder(['status' => $status]);

        foreach (range(1, 3) as $ignored) {
            $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);
        }

        $this->assertSame([$status, null], [$order->fresh()->status, $order->fresh()->supplier_ref]);
        $alert = Bus::dispatched(NotifyAdminJob::class)->sole();
        $this->assertSame([AdminAlert::DeliveryUnclear, self::LIMBLOX_ORDER_ID], [$alert->alert, $alert->details['supplier_ref']]);
    }

    /**
     * Limblox gets a 500 and repeats the event.
     *
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('unexpectedDeliveries')]
    public function test_an_alert_that_could_not_be_queued_is_sent_with_the_next_event(array $state, OrderStatus $result): void
    {
        $this->fakeLimblox();
        $order = $this->unclearOrder($state);
        $payload = ['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]];

        $this->withoutQueue(fn () => $this->sendLimbloxWebhook($payload)->assertStatus(500));
        $this->assertSame([$result, self::LIMBLOX_ORDER_ID], [$order->refresh()->status, $order->fulfillment_ref]);

        foreach (range(1, 3) as $ignored) {
            $this->sendLimbloxWebhook($payload)->assertStatus(200);
        }

        $this->assertSame($result, $order->fresh()->status);
        $this->assertSame(AdminAlert::DeliveryUnclear, Bus::dispatched(NotifyAdminJob::class)->sole()->alert);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
        $this->assertLessThanOrEqual(1, $order->fulfillmentAttempts()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, OrderStatus}>
     */
    public static function unexpectedDeliveries(): array
    {
        $states = [
            'refused' => [['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed', 'fulfillment_supplier' => null], OrderStatus::Completed],
            'completed by hand' => [['status' => OrderStatus::Completed], OrderStatus::Completed],
            'failed' => [['status' => OrderStatus::Failed], OrderStatus::Failed],
        ];

        foreach ($states as $name => [$state, $result]) {
            $states["{$name}, number lost"] = [[...$state, 'fulfillment_ref' => null], $result];
        }

        return $states;
    }

    /**
     * The admin has read that nobody has the order, or has settled it. Now Limblox is working on it after all.
     *
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('ordersThatNobodyExpects')]
    public function test_an_event_that_is_not_final_never_loses_the_alert(array $state, string $answer): void
    {
        $status = $answer;
        $this->fakeLimblox([self::ORDER_PATH => function () use (&$status) {
            return Factory::response($this->limbloxOrder($status));
        }]);
        $order = $this->unclearOrder(['fulfillment_ref' => null, ...$state]);
        $before = $order->only(['status', 'failure_reason', 'supplier_ref', 'completed_at']);
        $send = fn (string $event) => $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]], event: $event);

        foreach (range(1, 3) as $ignored) {
            $this->withoutQueue(fn () => $send('order.created')->assertStatus(500));
            // The refusal stays, because it shows that the admin has to hear something new.
            $this->assertEquals($before, $order->fresh()->only(array_keys($before)));
            Bus::assertNotDispatched(NotifyAdminJob::class);
        }

        foreach (range(1, 3) as $ignored) {
            $send('order.created')->assertStatus(200);
            $alert = Bus::dispatched(NotifyAdminJob::class)->sole();
            $this->assertSame([AdminAlert::DeliveryUnclear, self::LIMBLOX_ORDER_ID], [$alert->alert, $alert->details['supplier_ref']]);
        }

        $isWaiting = $before['status'] === OrderStatus::ManualReview;
        $order->refresh();
        $this->assertSame(
            [$before['status'], $isWaiting ? 'delivery_unclear' : $before['failure_reason'], null, 0],
            [$order->status, $order->failure_reason, $order->supplier_ref, $order->fulfillmentAttempts()->count()],
        );

        // Only the answer of Limblox completes an order, and never one that is settled.
        $status = 'completed';
        $send('order.completed')->assertStatus(200);
        $this->assertSame($isWaiting ? OrderStatus::Completed : $before['status'], $order->fresh()->status);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function ordersThatNobodyExpects(): array
    {
        $refused = ['failure_reason' => 'supplier_failed', 'fulfillment_supplier' => null];

        return [
            'refused' => [$refused, 'awaiting_payment'],
            'refused, unknown status' => [$refused, 'something_new'],
            'refused, number known' => [[...$refused, 'fulfillment_ref' => self::LIMBLOX_ORDER_ID, 'fulfillment_supplier' => 'limblox'], 'awaiting_payment'],
            'completed by hand' => [['status' => OrderStatus::Completed], 'awaiting_payment'],
            'money paid back' => [['status' => OrderStatus::Failed], 'payout_uncertain'],
        ];
    }

    public function test_a_failure_that_could_not_be_queued_is_reported_with_the_next_event(): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Factory::response($this->limbloxOrder('failed', ['failureReason' => 'x']))]);
        $order = $this->unclearOrder();
        $payload = ['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]];

        $this->withoutQueue(fn () => $this->sendLimbloxWebhook($payload, event: 'order.failed')->assertStatus(500));
        foreach (range(1, 2) as $ignored) {
            $this->sendLimbloxWebhook($payload, event: 'order.failed')->assertStatus(200);
            Bus::assertDispatchedTimes(SendOrderTelegramNotificationJob::class, 1);
        }

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->fresh()->status, $order->fresh()->failure_reason]);
        $this->assertSame(1, $order->fulfillmentAttempts()->count());
    }

    /**
     * The order went to Topix, so it never becomes an order of Limblox. But the admin has to look at both.
     */
    #[DataProvider('settledOrRefusedAtTopix')]
    public function test_an_order_of_topix_is_never_moved_to_limblox(string $status): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Factory::response($this->limbloxOrder($status))]);
        $order = $this->unclearOrder([
            'failure_reason' => 'supplier_failed', 'fulfillment_supplier' => null, 'fulfillment_ref' => null, 'fulfillment_request_ref' => 'TOPUKH-1',
        ]);
        $columns = ['status', 'failure_reason', 'fulfillment_supplier', 'fulfillment_ref', 'fulfillment_request_ref', 'supplier_ref'];
        $payload = ['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]];

        $this->withoutQueue(fn () => $this->sendLimbloxWebhook($payload)->assertStatus(500));
        $this->sendLimbloxWebhook($payload)->assertStatus(200);

        $this->assertSame($order->only($columns), $order->fresh()->only($columns));
        Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function settledOrRefusedAtTopix(): array
    {
        return ['not final' => ['awaiting_payment'], 'delivered' => ['completed']];
    }

    /**
     * The first message says that Limblox has the order, and the second one that it was delivered.
     */
    #[DataProvider('settledStatuses')]
    public function test_the_admin_also_hears_about_a_settled_order_whose_number_was_lost(OrderStatus $status): void
    {
        $this->fakeLimblox();
        $order = $this->unclearOrder(['status' => $status, 'fulfillment_ref' => null]);

        foreach (range(1, 3) as $ignored) {
            $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);
            Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
        }

        $this->assertSame([$status, self::LIMBLOX_ORDER_ID], [$order->fresh()->status, $order->fresh()->fulfillment_ref]);
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function settledStatuses(): array
    {
        return ['completed by hand' => [OrderStatus::Completed], 'money paid back' => [OrderStatus::Failed]];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('ordersThatDoNotMatch')]
    public function test_an_order_of_limblox_that_is_not_ours_changes_nothing(array $state, array $answer): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Factory::response($this->limbloxOrder('completed', $answer))]);
        $order = $this->unclearOrder(['fulfillment_ref' => null, ...$state]);

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);

        $columns = ['status', 'failure_reason', 'fulfillment_supplier', 'fulfillment_ref', 'supplier_ref'];
        $this->assertSame($order->only($columns), $order->fresh()->only($columns));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function ordersThatDoNotMatch(): array
    {
        return [
            'another recipient' => [[], ['robloxUserId' => '157']],
            'another order number' => [[], ['externalId' => 'TKH-20250101-0002']],
            'no order number' => [[], ['externalId' => null]],
            'an order that we never sent' => [['fulfillment_request_ref' => null], []],
            'an order with another number' => [['fulfillment_ref' => 'another-number'], []],
        ];
    }

    /**
     * Event B has not found the order by its number. While it reads the order at Limblox, event A saves the number, but the
     * queue does not take its alert. The saved number must not tell B that the admin knows.
     *
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('overlappingEvents')]
    public function test_an_overlapping_event_gets_no_200_before_the_alert_is_queued(array $state, string $answer, bool $isQueueBack): void
    {
        $first = null;
        $isOpen = false;
        $send = fn (): int => $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->status();
        $this->fakeLimblox([self::ORDER_PATH => function () use (&$first, &$isOpen, $send, $answer, $isQueueBack) {
            if (! $isOpen) {
                $isOpen = true;
                $isQueueBack ? $this->withoutQueue(function () use (&$first, $send): void {
                    $first = $send();
                }) : $first = $send();
            }

            return Factory::response($this->limbloxOrder($answer));
        }]);
        $order = $this->unclearOrder(['fulfillment_ref' => null, ...$state]);

        if ($isQueueBack) {
            $this->assertSame([200, 500], [$send(), $first]);
            $this->assertOneAlert();
        } else {
            $this->withoutQueue(function () use (&$first, $send): void {
                $this->assertSame([500, 500], [$send(), $first]);
            });
        }

        foreach (range(1, 3) as $ignored) {
            $this->assertSame(200, $send());
            $this->assertOneAlert();
        }
        $this->assertSame(self::LIMBLOX_ORDER_ID, $order->fresh()->fulfillment_ref);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, bool}>
     */
    public static function overlappingEvents(): iterable
    {
        $refused = ['failure_reason' => 'supplier_failed', 'fulfillment_supplier' => null];
        $states = [
            'money paid back' => ['status' => OrderStatus::Failed],
            'money paid back after a refusal' => ['status' => OrderStatus::Failed, ...$refused],
            'completed by hand' => ['status' => OrderStatus::Completed],
            'refused' => $refused,
        ];

        foreach ($states as $name => $state) {
            foreach (['completed', 'payout_uncertain'] as $answer) {
                foreach ([true, false] as $isQueueBack) {
                    yield "{$name}, {$answer}, queue ".($isQueueBack ? 'is back' : 'stays down') => [$state, $answer, $isQueueBack];
                }
            }
        }
    }

    /**
     * The worker gives up while the queue is down, so its message is lost. No other alert says that the order is unclear.
     */
    #[TestWith([self::LIMBLOX_ORDER_ID])]
    #[TestWith([null])]
    public function test_a_lost_message_about_an_unclear_order_is_queued_with_the_next_event(?string $number): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Http::response($this->limbloxOrder('payout_uncertain'))]);
        $order = $this->unclearOrder(['status' => OrderStatus::Processing, 'failure_reason' => null, 'fulfillment_ref' => $number]);
        $send = fn () => $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]], event: 'order.created');

        $this->withoutQueue(fn () => app(FulfillmentService::class)->markSupplierFailed($order));
        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->refresh()->status, $order->failure_reason]);
        Bus::assertNotDispatched(SendOrderTelegramNotificationJob::class);

        foreach (range(1, 2) as $ignored) {
            $this->withoutQueue(fn () => $send()->assertStatus(500));
            $this->assertNull($order->fresh()->telegram_fulfillment_notified_at);
        }
        foreach (range(1, 3) as $ignored) {
            $send()->assertStatus(200);
            $this->assertOneAlert();
        }
        $this->assertSame(OrderNotification::Delivery, Bus::dispatched(SendOrderTelegramNotificationJob::class)->sole()->notification);
        $this->assertManualReview($order->refresh(), 'delivery_unclear', 'limblox', self::LIMBLOX_ORDER_ID);
    }

    public function test_a_message_that_the_worker_has_queued_is_not_repeated(): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Http::response($this->limbloxOrder('payout_uncertain'))]);
        $order = $this->unclearOrder(['status' => OrderStatus::Processing, 'failure_reason' => null]);
        app(FulfillmentService::class)->markSupplierFailed($order);

        foreach (range(1, 2) as $ignored) {
            $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);
            $this->assertOneAlert();
        }

        // The queue has lost the job, and the key has ended. Telegram has not got the message.
        $this->travel(25)->hours();
        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);
        Bus::assertDispatchedTimes(SendOrderTelegramNotificationJob::class, 2);

        // With the message at Telegram, nothing is missing.
        $order->fresh()->update(['telegram_fulfillment_notified_at' => now()]);
        $this->travel(25)->hours();
        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);
        Bus::assertDispatchedTimes(SendOrderTelegramNotificationJob::class, 2);
    }

    /**
     * Both messages were lost: that Limblox has refused the order, and then that it has it after all. One alert says it all.
     */
    #[TestWith(['awaiting_payment'])]
    #[TestWith(['failed'])]
    public function test_a_lost_message_about_a_refused_order_leads_to_one_alert(string $answer): void
    {
        $this->fakeLimblox([self::ORDER_PATH => Http::response($this->limbloxOrder($answer))]);
        $this->unclearOrder(['failure_reason' => 'out_of_stock', 'fulfillment_supplier' => null, 'fulfillment_ref' => null]);
        $send = fn () => $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]]);

        $this->withoutQueue(fn () => $send()->assertStatus(500));
        foreach (range(1, 3) as $ignored) {
            $send()->assertStatus(200);
            $this->assertOneAlert();
        }
    }

    /**
     * The event has read the order as `processing`. Before it queues its job, the worker gives up and cannot queue its alert.
     */
    #[DataProvider('resultsOfTheLastTry')]
    public function test_an_event_gets_no_200_when_the_worker_gives_up_meanwhile_and_loses_its_alert(string $answer, string $reason, bool $isQueueBack): void
    {
        // The job of the event stays in the queue, so only the event itself can queue the alert.
        config(['queue.default' => 'database']);
        $this->fakeLimblox([self::ORDER_PATH => Http::response($this->limbloxOrder($answer))]);
        $order = $this->unclearOrder(['status' => OrderStatus::Processing, 'failure_reason' => null]);
        $hasGivenUp = false;
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$hasGivenUp, $order, $isQueueBack): void {
            if ($log->message === 'limblox.webhook.ask_again' && ! $hasGivenUp) {
                $hasGivenUp = true;
                $this->withoutQueue(fn () => $this->giveUp($order));
                Bus::assertNotDispatched(SendOrderTelegramNotificationJob::class);
                config(['queue.default' => $isQueueBack ? 'database' : 'broken']);
            }
        });
        $send = fn (): int => $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->status();

        $status = $send();

        $this->assertTrue($hasGivenUp);
        $this->assertSame([OrderStatus::ManualReview, $reason], [$order->refresh()->status, $order->failure_reason]);

        if ($isQueueBack) {
            $this->assertSame(200, $status);
        } else {
            $this->assertSame(500, $status);
            Bus::assertNotDispatched(SendOrderTelegramNotificationJob::class);
            config(['queue.default' => 'database']);
            $this->assertSame(200, $send());
        }
        $this->assertOneAlert();

        // Neither the job of the event nor another event repeats it.
        $this->work('high');
        $this->assertSame(200, $send());
        $this->assertOneAlert();
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    /**
     * The queue takes the job, but not the alert after it.
     */
    #[TestWith(['failed'])]
    #[TestWith(['payout_uncertain'])]
    public function test_an_event_whose_job_was_queued_still_gets_a_500_without_the_alert(string $answer): void
    {
        config(['queue.default' => 'database']);
        $this->fakeLimblox([self::ORDER_PATH => Http::response($this->limbloxOrder($answer))]);
        $order = $this->unclearOrder(['status' => OrderStatus::Processing, 'failure_reason' => null]);
        Event::listen(JobQueued::class, fn () => $this->withoutQueue(fn () => $this->giveUp($order)));
        Event::listen(JobQueued::class, function (): void {
            Bus::swap(Bus::getFacadeRoot()->dispatcher);
            config(['queue.default' => 'broken']);
        });

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(500);

        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
    }

    /**
     * The event was right to answer 200, because the worker was still trying. Then the worker loses its alert, and no other
     * event comes. The job of the event is the last one that can tell the admin.
     */
    #[DataProvider('resultsOfTheLastTry')]
    public function test_the_job_of_an_event_queues_the_alert_that_the_worker_loses_later(string $answer, string $reason, bool $isQueueBack): void
    {
        config(['queue.default' => 'database']);
        $this->fakeLimblox([self::ORDER_PATH => Http::response($this->limbloxOrder($answer))]);
        $order = $this->unclearOrder(['status' => OrderStatus::Processing, 'failure_reason' => null]);
        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);
        $this->withoutQueue(fn () => $this->giveUp($order));

        if (! $isQueueBack) {
            // The job fails, so the queue runs it again.
            $this->withoutQueue(function () use ($order): void {
                $this->assertNotNull(rescue(fn () => app(FulfillmentService::class)->fulfill($order->fresh()), fn (\Throwable $e): \Throwable => $e, report: false));
            });
        }
        Bus::assertNotDispatched(SendOrderTelegramNotificationJob::class);

        $this->work('high');
        app(FulfillmentService::class)->fulfill($order->fresh());

        $this->assertOneAlert();
        $this->assertSame([OrderStatus::ManualReview, $reason], [$order->refresh()->status, $order->failure_reason]);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    /**
     * The first worker gives up inside of its job, so it holds the lock of the order while its alert gets lost. At that moment,
     * a second worker takes the job of the event.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_second_worker_queues_the_alert_while_the_first_one_holds_the_lock(bool $isQueueBack): void
    {
        config(['queue.default' => 'database']);
        $this->fakeLimblox([self::ORDER_PATH => Http::response($this->limbloxOrder('failed'))]);
        $order = $this->unclearOrder(['status' => OrderStatus::Processing, 'failure_reason' => null]);
        FulfillOrderJob::dispatch($order);
        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->assertStatus(200);
        $work = fn (): int => Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'high', '--sleep' => 0]);
        $hasLostAlert = false;
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$hasLostAlert, $order, $work, $isQueueBack): void {
            // The check of our balance gets lost too, but earlier, when the order does not wait for an admin yet.
            if (! $hasLostAlert && str_contains($log->message, '[broken]') && $order->fresh()->status === OrderStatus::ManualReview) {
                $hasLostAlert = true;
                $this->assertFalse(Cache::lock((new WithoutOverlapping((string) $order->id))->getLockKey(new FulfillOrderJob($order)))->get());
                config(['queue.default' => $isQueueBack ? 'database' : 'broken']);
                Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class, CheckSupplierBalanceJob::class]);
                $isQueueBack ?: Bus::swap(Bus::getFacadeRoot()->dispatcher);
                $work();
            }
        });

        Bus::swap(Bus::getFacadeRoot()->dispatcher);
        config(['queue.default' => 'broken']);
        $work();

        $this->assertTrue($hasLostAlert);
        config(['queue.default' => 'database']);
        if (! $isQueueBack) {
            // The job of the event has failed too, so it waits for its next try.
            $this->assertSame(1, DB::table('jobs')->where('queue', 'high')->count());
            Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class, CheckSupplierBalanceJob::class]);
            $this->work('high');
        }
        // The check of our balance waits in another queue.
        $this->assertSame(0, DB::table('jobs')->where('queue', '!=', 'low')->count());
        $this->assertOneAlert();
        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->refresh()->status, $order->failure_reason]);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function resultsOfTheLastTry(): iterable
    {
        foreach (['failed' => 'supplier_failed', 'payout_uncertain' => 'delivery_unclear'] as $answer => $reason) {
            yield "{$answer}, queue is back" => [$answer, $reason, true];
            yield "{$answer}, queue stays down" => [$answer, $reason, false];
        }
    }

    private function giveUp(Order $order): void
    {
        (new FulfillOrderJob($order->fresh()))->failed(new DeliveryPendingException('TIMEOUT: Limblox takes too long.'));
    }

    private function assertOneAlert(): void
    {
        $this->assertCount(1, [
            ...Bus::dispatched(NotifyAdminJob::class),
            ...Bus::dispatched(SendOrderTelegramNotificationJob::class),
        ]);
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function unclearOrder(array $attributes = []): Order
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
            ...$attributes,
        ], 'robux_viaid:100');
    }
}
