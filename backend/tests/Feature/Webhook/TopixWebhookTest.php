<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderStatus;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesTopix;
use Tests\Support\ReadsTelegramMessages;
use Tests\TestCase;

class TopixWebhookTest extends TestCase
{
    use CreatesOrders, FakesTopix, ReadsTelegramMessages, RefreshDatabase;

    private const string REFERENCE = 'TOPUKH-TKH-20250101-0001-0123456789ab';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2025-01-01 12:00:00');
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->order = $this->createOrder([
            'status' => OrderStatus::Processing,
            'paid_at' => now()->subMinute(),
            'fulfillment_supplier' => 'topix',
            'fulfillment_ref' => 'TPX-1',
            'fulfillment_request_ref' => self::REFERENCE,
        ], $this->topixPackage());
    }

    public function test_a_delivered_order_is_completed_once(): void
    {
        $this->sendTopixWebhook($this->payload('successful'))->assertStatus(200)->assertExactJson(['ok' => true]);
        $this->travel(5)->minutes();
        $this->sendTopixWebhook($this->payload('successful'))->assertStatus(200);
        $this->sendTopixWebhook($this->payload('error'))->assertStatus(200);

        $this->order->refresh();
        $this->assertSame(OrderStatus::Completed, $this->order->status);
        $this->assertSame('2025-01-01T12:00:00Z', $this->order->completed_at->toIso8601ZuluString());
        $this->assertSame(
            ['TPX-1', 'topix', 'TPX-1', 'api_direct'],
            [$this->order->supplier_ref, $this->order->fulfillment_supplier, $this->order->fulfillment_ref, $this->order->fulfillment_method],
        );
        $attempt = $this->order->fulfillmentAttempts()->sole();
        $this->assertSame([FulfillmentAttemptStatus::Success, 'TPX-1', '0.80'], [$attempt->status, $attempt->supplier_ref, $attempt->cost_usd]);
        $this->getJson("/api/orders/t/{$this->order->public_token}")->assertJsonPath('data.status', 'completed');
        Bus::assertNotDispatched(NotifyAdminJob::class);
        $this->assertSame('✅ [TopUpKH] DELIVERED', $this->onlyMessage()[0]);
    }

    #[DataProvider('failures')]
    public function test_an_order_that_topix_could_not_deliver_fails_once(string $status): void
    {
        $this->sendTopixWebhook($this->payload($status, 'Invalid player'))->assertStatus(200);
        $this->sendTopixWebhook($this->payload($status, 'Invalid player'))->assertStatus(200);

        $this->order->refresh();
        $this->assertSame([OrderStatus::Failed, 'supplier_failed'], [$this->order->status, $this->order->failure_reason]);
        $attempt = $this->order->fulfillmentAttempts()->sole();
        $this->assertSame(FulfillmentAttemptStatus::Failed, $attempt->status);
        $this->assertSame("UNKNOWN: Topix could not deliver the order ({$status}: Invalid player).", $attempt->error_message);
        // The customer has paid, so somebody has to pay the money back.
        Bus::assertNotDispatched(NotifyAdminJob::class);
        $message = $this->onlyMessage();
        $this->assertSame(
            [AdminAlert::DeliveryFailed->title(), $this->order->order_number, 'TPX-1'],
            [$message[1], $message['Order'], $message['Supplier ref']],
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function failures(): array
    {
        return ['error' => ['error'], 'cancelled' => ['cancelled']];
    }

    #[DataProvider('undecidedStatuses')]
    public function test_any_other_status_changes_nothing(string $status): void
    {
        $this->sendTopixWebhook($this->payload($status))->assertStatus(200);

        $this->assertNothingChanged();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function undecidedStatuses(): array
    {
        return ['pending' => ['pending'], 'not documented' => ['on_hold']];
    }

    public function test_the_field_may_also_be_called_reference(): void
    {
        $this->sendTopixWebhook(['reference' => self::REFERENCE, 'order_status' => 'successful'])->assertStatus(200);

        $this->assertSame(OrderStatus::Completed, $this->order->fresh()->status);
    }

    /**
     * The report can be faster than the answer to our own request.
     */
    public function test_a_report_completes_an_order_whose_number_at_topix_is_not_saved_yet(): void
    {
        $this->order->update(['fulfillment_ref' => null]);

        $this->sendTopixWebhook($this->payload('successful'))->assertStatus(200);

        $this->assertSame(
            [OrderStatus::Completed, self::REFERENCE],
            [$this->order->fresh()->status, $this->order->fresh()->supplier_ref],
        );
    }

    public function test_a_late_delivery_completes_an_order_that_waits_for_an_admin(): void
    {
        $this->order->update(['status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear']);

        $this->sendTopixWebhook($this->payload('successful'))->assertStatus(200);

        $this->assertSame(OrderStatus::Completed, $this->order->fresh()->status);
    }

    /**
     * The admin may be delivering it by hand right now, so only the reason changes.
     */
    public function test_a_late_failure_tells_the_admin_that_the_order_can_be_delivered_by_hand(): void
    {
        $this->order->update(['status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear']);

        $this->sendTopixWebhook($this->payload('error'))->assertStatus(200);
        $this->sendTopixWebhook($this->payload('error'))->assertStatus(200);

        $this->assertSame(
            [OrderStatus::ManualReview, 'supplier_failed'],
            [$this->order->fresh()->status, $this->order->fresh()->failure_reason],
        );
        Bus::assertNotDispatched(NotifyAdminJob::class);
        $this->assertSame(AdminAlert::DeliveryFailed->title(), $this->onlyMessage()[1]);
    }

    public function test_the_admin_hears_about_a_failed_order_that_was_delivered_after_all(): void
    {
        $this->order->update(['status' => OrderStatus::Failed, 'failure_reason' => 'supplier_failed']);

        $this->sendTopixWebhook($this->payload('successful'))->assertStatus(200);

        $this->assertSame(OrderStatus::Failed, $this->order->fresh()->status);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::DeliveryUnclear);
        Bus::assertNotDispatched(SendOrderTelegramNotificationJob::class);
    }

    /**
     * The supplier name is removed when Topix has refused the order at first.
     */
    #[DataProvider('emptySuppliers')]
    public function test_the_admin_also_hears_about_a_failed_order_without_a_supplier(?string $supplier): void
    {
        $this->order->update(['status' => OrderStatus::Failed, 'failure_reason' => 'supplier_failed', 'fulfillment_supplier' => $supplier]);

        $this->sendTopixWebhook($this->payload('successful'))->assertStatus(200);

        $this->assertSame(OrderStatus::Failed, $this->order->fresh()->status);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::DeliveryUnclear);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function emptySuppliers(): array
    {
        return ['not set' => [null], 'empty' => ['']];
    }

    #[DataProvider('reportsAboutOtherSuppliers')]
    public function test_topix_cannot_settle_an_order_of_another_supplier(string $supplier, string $status): void
    {
        $this->order->update(['fulfillment_supplier' => $supplier]);

        $this->sendTopixWebhook($this->payload($status))
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'ORDER_NOT_FOUND');

        $this->assertNothingChanged();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function reportsAboutOtherSuppliers(): array
    {
        return [
            'Limblox, delivered' => ['limblox', 'successful'],
            'Limblox, failed' => ['limblox', 'error'],
            'The Nexus, delivered' => ['nexus', 'successful'],
        ];
    }

    public function test_an_order_of_limblox_with_an_invalid_signature_is_401(): void
    {
        $this->order->update(['fulfillment_supplier' => 'limblox']);

        $this->sendTopixWebhook($this->payload('successful'), 't=1,v1=wrong')->assertStatus(401);

        $this->assertNothingChanged();
    }

    /**
     * @param  Closure(string): string  $signature
     */
    #[DataProvider('invalidSignatures')]
    public function test_a_request_without_a_valid_signature_is_refused(Closure $signature): void
    {
        $payload = $this->payload('successful');

        $this->sendTopixWebhook($payload, $signature->call($this, json_encode($payload)))
            ->assertStatus(401)
            ->assertExactJson(['error' => ['code' => 'WEBHOOK_INVALID_SIGNATURE', 'message' => 'Invalid webhook signature']]);

        $this->assertNothingChanged();
    }

    /**
     * @return array<string, array{Closure}>
     */
    public static function invalidSignatures(): array
    {
        return [
            'missing' => [fn (string $body): string => ''],
            'wrong secret' => [fn (string $body): string => $this->topixSignature($body, secret: 'other')],
            'other body' => [fn (string $body): string => $this->topixSignature("{$body} ")],
            'other time' => [fn (string $body): string => 't='.now()->timestamp.strstr($this->topixSignature($body, now()->timestamp - 1), ',')],
            'expired' => [fn (string $body): string => $this->topixSignature($body, now()->timestamp - 301)],
            'from the future' => [fn (string $body): string => $this->topixSignature($body, now()->timestamp + 301)],
            'without a time' => [fn (string $body): string => 'v1='.hash_hmac('sha256', ".{$body}", self::TOPIX_SECRET)],
            'time is not a number' => [fn (string $body): string => 't=now,v1='.hash_hmac('sha256', "now.{$body}", self::TOPIX_SECRET)],
            'without v1' => [fn (string $body): string => 't='.now()->timestamp],
            'base64 instead of hex' => [fn (string $body): string => 't='.now()->timestamp.',v1='.base64_encode(
                hash_hmac('sha256', now()->timestamp.".{$body}", self::TOPIX_SECRET, true),
            )],
        ];
    }

    #[DataProvider('allowedTimes')]
    public function test_a_signature_is_valid_for_five_minutes(int $seconds): void
    {
        $payload = $this->payload('successful');

        $this->sendTopixWebhook($payload, $this->topixSignature(json_encode($payload), now()->timestamp + $seconds))->assertStatus(200);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function allowedTimes(): array
    {
        return ['old' => [-300], 'clock of Topix is ahead' => [300]];
    }

    #[DataProvider('missingSecrets')]
    public function test_without_a_secret_nothing_is_accepted(?string $secret): void
    {
        config(['services.topix.webhook_secret' => $secret]);
        $payload = $this->payload('successful');

        $this->sendTopixWebhook($payload, $this->topixSignature(json_encode($payload), secret: ''))->assertStatus(401);

        $this->assertNothingChanged();
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function missingSecrets(): array
    {
        return ['not set' => [null], 'empty' => ['']];
    }

    public function test_only_the_signed_body_counts(): void
    {
        $this->sendTopixWebhook(['message' => 'Hello'], query: '?order_status=successful&order_reference='.self::REFERENCE)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['order_reference', 'order_status']]]);

        $this->assertNothingChanged();
    }

    public function test_an_unknown_order_is_404(): void
    {
        $this->sendTopixWebhook(['order_reference' => 'TOPUKH-other', 'order_status' => 'successful'])
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'ORDER_NOT_FOUND');

        $this->assertNothingChanged();
    }

    /**
     * The shape of the documentation. `signature` is a second, older signature that we do not need.
     *
     * @return array<string, int|string>
     */
    private function payload(string $status, string $message = 'Order processed'): array
    {
        return [
            'order_reference' => self::REFERENCE,
            'order_status' => $status,
            'message' => $message,
            'timestamp' => now()->timestamp,
            'signature' => 'bm90IGNoZWNrZWQ=',
        ];
    }

    /**
     * @return array<int|string, string> see readMessage()
     */
    private function onlyMessage(): array
    {
        return $this->messageOf(Bus::dispatched(SendOrderTelegramNotificationJob::class)->sole());
    }

    private function assertNothingChanged(): void
    {
        $this->assertSame(OrderStatus::Processing, $this->order->fresh()->status);
        $this->assertDatabaseCount('fulfillment_attempts', 0);
        Bus::assertNothingDispatched();
    }
}
