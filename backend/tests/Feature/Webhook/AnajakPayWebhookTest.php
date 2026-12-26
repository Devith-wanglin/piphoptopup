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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesAnajakPay;
use Tests\TestCase;

class AnajakPayWebhookTest extends TestCase
{
    use CreatesOrders, FakesAnajakPay, RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useAnajakPay();
        Queue::fake();
        $this->order = $this->anajakPayOrder();
    }

    public function test_a_reported_payment_is_checked_and_delivered_once(): void
    {
        $this->fakeAnajakPay($this->paymentIs('success'));

        $this->sendAnajakPayWebhook()->assertStatus(200)->assertExactJson(['ok' => true]);
        $this->sendAnajakPayWebhook()->assertStatus(200);

        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status);
        $this->assertDatabaseCount('transactions', 1);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushedOn('default', SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->order->is($this->order)
            && $job->notification === OrderNotification::Payment);
        Queue::assertCount(2);
    }

    /**
     * Somebody who knows the secret, or an error of the gateway, must not be enough to get something for free.
     */
    public function test_an_order_is_never_paid_because_of_a_webhook_alone(): void
    {
        $this->fakeAnajakPay($this->paymentIs('pending'));

        $this->sendAnajakPayWebhook()->assertStatus(200);

        $this->assertSame(OrderStatus::PendingPayment, $this->order->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_the_gateway_sends_the_webhook_again_when_it_could_not_be_asked(): void
    {
        $this->fakeAnajakPay(Http::sequence()->push('', 502)->pushResponse($this->paymentIs('success')));

        $this->sendAnajakPayWebhook()->assertStatus(500);
        $this->assertSame(OrderStatus::PendingPayment, $this->order->fresh()->status);

        $this->sendAnajakPayWebhook()->assertStatus(200);
        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status);
    }

    /**
     * JSON has no difference between 12.5 and 12.50, and the hash may be made from both.
     */
    #[DataProvider('writtenAmounts')]
    public function test_the_amount_may_be_a_number(string $signedAmount): void
    {
        $this->fakeAnajakPay($this->paymentIs('success'));

        $this->sendAnajakPayWebhook([
            'amount' => 12.5,
            'hash' => hash('sha256', "test-secret20300101120030{$this->order->payment_ref}{$signedAmount}SUCCESS"),
        ])->assertStatus(200);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writtenAmounts(): array
    {
        return ['short' => ['12.5'], 'with 2 decimals' => ['12.50']];
    }

    public function test_the_status_may_be_in_small_letters(): void
    {
        $this->fakeAnajakPay($this->paymentIs('success'));

        $this->sendAnajakPayWebhook([
            'status' => 'success',
            'hash' => hash('sha256', "test-secret20300101120030{$this->order->payment_ref}0.99SUCCESS"),
        ])->assertStatus(200);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('forgeries')]
    public function test_a_webhook_without_the_right_hash_is_refused(array $payload, string $secret = 'test-secret', ?string $ourSecret = 'test-secret'): void
    {
        config(['services.anajakpay.secret_key' => $ourSecret]);
        Http::fake();

        $this->sendAnajakPayWebhook($payload, $secret)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'WEBHOOK_INVALID_SIGNATURE');

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1?: string, 2?: string|null}>
     */
    public static function forgeries(): array
    {
        return [
            'another secret' => [[], 'other-secret'],
            'no secret on both sides' => [[], '', null],
            'no hash' => [['hash' => null]],
            'a hash that is a list' => [['hash' => ['a']]],
            'the hash of another order' => [['hash' => hash('sha256', 'test-secret20300101120030OTHER0.99SUCCESS')]],
        ];
    }

    public function test_only_the_body_counts(): void
    {
        Http::fake();
        $hash = hash('sha256', "test-secret1{$this->order->payment_ref}0.99SUCCESS");

        $this->postJson("/api/webhooks/anajakpay?req_time=1&transaction_id={$this->order->payment_ref}&amount=0.99&status=SUCCESS&hash={$hash}")
            ->assertStatus(401);
    }

    public function test_an_unknown_payment_is_not_found(): void
    {
        Http::fake();
        $bakong = $this->createOrder(['payment_ref' => 'TKH-20250101-0002', 'qr_string' => 'qr']);

        foreach (['TKH-20250101-0001', 'TKH-20250101-0001-xxxxxx', $bakong->payment_ref] as $reference) {
            $this->sendAnajakPayWebhook(['transaction_id' => $reference])
                ->assertStatus(404)
                ->assertJsonPath('error.code', 'ORDER_NOT_FOUND');
        }

        Http::assertNothingSent();
    }
}
