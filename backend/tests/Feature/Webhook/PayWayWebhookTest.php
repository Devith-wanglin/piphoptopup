<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesAnajakPay;
use Tests\Support\FakesPayWay;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * PayWay documents no signature, so everybody can send these requests.
 */
class PayWayWebhookTest extends TestCase
{
    use CreatesOrders, FakesAnajakPay, FakesPayWay, RefreshDatabase, RunsDeliveries;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->usePayWay();
        Queue::fake();
        $this->order = $this->abaOrder();
    }

    public function test_a_reported_payment_is_checked_and_delivered_once(): void
    {
        $this->fakePayWay($this->payWayPayment('APPROVED'));

        $this->sendPayWayWebhook()->assertStatus(200)->assertExactJson(['received' => true]);
        $this->travel(10)->seconds();
        $this->sendPayWayWebhook()->assertStatus(200)->assertExactJson(['received' => true]);

        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status);
        $this->assertDatabaseCount('transactions', 1);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushedOn('default', SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->order->is($this->order)
            && $job->notification === OrderNotification::Payment);
        Queue::assertCount(2);
        // The second one is about an order that is already paid.
        Http::assertSentCount(1);
    }

    /**
     * The documentation does not say in which form PayWay sends it.
     */
    public function test_a_report_may_be_a_form(): void
    {
        $this->fakePayWay($this->payWayPayment('APPROVED'));

        $this->post('/api/webhooks/payway', ['tran_id' => $this->order->payment_ref, 'status' => '0'])->assertStatus(200);

        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[TestWith([['status' => '0']])]
    #[TestWith([['status' => 0, 'payment_status' => 'APPROVED', 'payment_status_code' => 0, 'payment_amount' => 0.99, 'payment_currency' => 'USD']])]
    #[TestWith([['status' => ['code' => '00'], 'data' => ['payment_status' => 'APPROVED', 'payment_amount' => 0.99, 'payment_currency' => 'USD']]])]
    public function test_an_order_is_never_paid_because_of_a_webhook_alone(array $payload): void
    {
        $this->fakePayWay();

        $this->sendPayWayWebhook($payload)->assertStatus(200)->assertExactJson(['received' => true]);

        $this->assertSame(OrderStatus::PendingPayment, $this->order->fresh()->status);
        $this->assertDatabaseCount('transactions', 0);
        Queue::assertNothingPushed();
        Http::assertSentCount(1);
    }

    /**
     * The amount comes from PayWay too.
     */
    public function test_the_amount_in_a_webhook_does_not_count(): void
    {
        $this->fakePayWay($this->payWayPayment('APPROVED', ['payment_amount' => 0.01]));

        $this->sendPayWayWebhook(['payment_amount' => 0.99, 'payment_currency' => 'USD'])->assertStatus(200);

        $this->assertSame(OrderStatus::ManualReview, $this->order->fresh()->status);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    public function test_an_unknown_payment_is_received_and_only_logged(): void
    {
        Http::fake();
        $logs = $this->recordLogs();
        $this->createOrder(['payment_ref' => 'bakong-1', 'qr_string' => 'qr']);
        $this->anajakPayOrder('anajakpay-1');

        foreach (['202501010001-xxxxxx', $this->order->order_number, 'bakong-1', 'anajakpay-1'] as $reference) {
            $this->sendPayWayWebhook(['tran_id' => $reference])->assertStatus(200)->assertExactJson(['received' => true]);
        }

        Http::assertNothingSent();
        $this->assertCount(4, array_filter((array) $logs, fn (string $line): bool => str_contains($line, 'aba_khqr.webhook.unknown_order')));
    }

    public function test_an_order_of_payway_cannot_be_reported_as_one_of_anajakpay(): void
    {
        Http::fake();
        $logs = $this->recordLogs();

        $this->sendAnajakPayWebhook(['transaction_id' => $this->order->payment_ref])->assertStatus(200)->assertExactJson(['received' => true]);

        Http::assertNothingSent();
        $this->assertCount(1, array_filter((array) $logs, fn (string $line): bool => str_contains($line, 'anajakpay.webhook.unknown_order')));
        $this->assertSame(OrderStatus::PendingPayment, $this->order->fresh()->status);
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([['202501010001-abc123']])]
    #[TestWith([202501010001])]
    #[TestWith(['202501010001-abc123xx'])]
    public function test_a_webhook_without_a_usable_reference_is_refused(mixed $reference): void
    {
        Http::fake();

        $this->sendPayWayWebhook(['tran_id' => $reference])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['tran_id']]]);

        Http::assertNothingSent();
    }

    /**
     * Otherwise anybody with an order could make us ask PayWay until it blocks the whole shop.
     */
    public function test_payway_is_asked_once_in_3_seconds_about_an_order(): void
    {
        $this->fakePayWay();
        $this->abaOrder('other');

        for ($i = 0; $i < 5; $i++) {
            $this->sendPayWayWebhook()->assertStatus(200)->assertExactJson(['received' => true]);
        }
        Http::assertSentCount(1);

        $this->sendPayWayWebhook(['tran_id' => 'other'])->assertStatus(200);
        Http::assertSentCount(2);

        $this->travel(2)->seconds();
        $this->sendPayWayWebhook()->assertStatus(200);
        Http::assertSentCount(2);

        $this->travel(2)->seconds();
        $this->sendPayWayWebhook()->assertStatus(200);
        Http::assertSentCount(3);
    }

    /**
     * PayWay may not send it again after a 200. The order had already counted as unpaid, so no run would ask about it.
     */
    public function test_the_polling_goes_on_when_payway_cannot_be_asked_about_a_webhook(): void
    {
        $this->fakePayWay(Http::sequence()->push('', 502)->whenEmpty($this->payWayPayment('APPROVED')));
        $this->travel(2)->hours();
        $this->order->update(['status' => OrderStatus::Failed, 'failure_reason' => 'payment_expired', 'unpaid_confirmed_at' => now()->subHour()]);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 0, confirmed: 0, errors: 0');

        $this->sendPayWayWebhook()->assertStatus(200)->assertExactJson(['received' => true]);
        $this->assertSame(OrderStatus::Failed, $this->order->fresh()->status);

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');
        // Found, but too late to be delivered without an admin.
        $this->assertSame(OrderStatus::ManualReview, $this->order->fresh()->status);
    }

    #[TestWith(['services.aba.driver'])]
    #[TestWith(['services.payway.merchant_id'])]
    public function test_every_report_is_refused_while_aba_pay_is_off(string $setting): void
    {
        Http::fake();
        config([$setting => '']);

        foreach ([[], ['tran_id' => null]] as $payload) {
            $this->sendPayWayWebhook($payload)->assertStatus(503)->assertJsonPath('error.code', 'PAYMENT_UNAVAILABLE');
        }

        Http::assertNothingSent();
        $this->assertSame(OrderStatus::PendingPayment, $this->order->fresh()->status);
    }
}
