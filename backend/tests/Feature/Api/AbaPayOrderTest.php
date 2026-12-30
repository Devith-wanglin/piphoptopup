<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\Transaction;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesAnajakPay;
use Tests\Support\FakesPayWay;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * ABA Pay from the order to the payment. AbaPayWayDriverTest has every answer of PayWay.
 */
class AbaPayOrderTest extends TestCase
{
    use CreatesOrders, FakesAnajakPay, FakesPayWay, RefreshDatabase, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useAnajakPay();
        Queue::fake();
    }

    #[TestWith(['anajakpay'])]
    #[TestWith(['real'])]
    public function test_an_order_gets_the_qr_and_the_link_of_payway_whatever_makes_the_other_qrs(string $bakongDriver): void
    {
        $this->usePayWay($bakongDriver);
        $this->fakePayWay();

        $created = $this->order()
            ->assertStatus(201)
            ->assertJsonPath('payment.method', 'aba_khqr')
            ->assertJsonPath('payment.qr_string', self::ABA_KHQR)
            ->assertJsonPath('payment.qr_image_url', null)
            ->assertJsonPath('payment.deeplink_url', self::ABA_LINK)
            ->assertJsonPath('payment.expires_at', '2030-01-01T12:03:00Z');

        $order = Order::sole();
        $this->assertSame(['aba_khqr', self::ABA_KHQR, self::ABA_LINK], [$order->payment_method, $order->qr_string, $order->payment_deeplink]);
        $this->assertMatchesRegularExpression('/^203001010001-[a-z0-9]{6}$/', $order->payment_ref);
        $this->assertSame($order->payment_ref, $created->json('payment.reference'));
        Http::assertSentCount(1);
        $this->assertSame($order->payment_ref, $this->purchaseFields($this->requestsTo('/purchase')[0])['tran_id']);

        $this->getJson("/api/orders/t/{$order->public_token}")
            ->assertJsonPath('data.payment.method', 'aba_khqr')
            ->assertJsonPath('data.payment.qr_string', self::ABA_KHQR)
            ->assertJsonPath('data.payment.deeplink_url', self::ABA_LINK);
    }

    #[TestWith(['javascript:alert(1)'])]
    #[TestWith(['http://link.payway.com.kh/x'])]
    public function test_an_unsafe_link_never_reaches_the_customer(string $link): void
    {
        $this->fakePayWay(purchase: ['abapay_deeplink' => $link]);

        $this->order()->assertStatus(201)->assertJsonPath('payment.deeplink_url', null);

        $order = Order::sole();
        $this->assertNull($order->payment_deeplink);
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.payment.deeplink_url', null);
    }

    public function test_nobody_can_order_with_a_qr_of_another_price(): void
    {
        $this->fakePayWay(purchase: ['qr_string' => self::ABA_KHQR_OF_3_CENTS]);

        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'PAYMENT_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(
            [['gateway' => 'payway', 'error' => 'The QR of PayWay asks for 0.03 USD instead of 0.99 USD.']],
            Queue::pushed(NotifyAdminJob::class)->pluck('details')->all(),
        );
    }

    #[TestWith(['services.aba.driver', ''])]
    #[TestWith(['services.payway.merchant_id', ''])]
    #[TestWith(['services.payway.api_key', ''])]
    #[TestWith(['services.payway.callback_url', ''])]
    public function test_nobody_can_choose_aba_pay_before_it_has_its_settings(string $setting, string $value): void
    {
        Http::fake();
        $this->getJson('/api/packages?game=mlbb')->assertJsonPath('payment_methods', ['aba_khqr', 'bakong_khqr']);

        config([$setting => $value]);

        $this->getJson('/api/packages?game=mlbb')->assertJsonPath('payment_methods', ['bakong_khqr']);
        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'PAYMENT_UNAVAILABLE');
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    /**
     * The shop before ABA Bank has sent the keys.
     */
    public function test_the_bakong_khqr_works_while_payway_has_no_keys(): void
    {
        config(['services.payway.merchant_id' => null, 'services.payway.api_key' => null]);
        $this->fakeAnajakPay($this->paymentIs('success'));

        $this->order('bakong_khqr')->assertCreated();
        $this->postJson('/api/webhooks/payway', ['tran_id' => 'unknown'])->assertStatus(503);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');

        $order = Order::sole();
        $this->assertSame(['anajakpay', OrderStatus::Paid], [$order->payment_method, $order->status]);
        Queue::assertNotPushed(NotifyAdminJob::class);
    }

    public function test_production_does_not_offer_aba_pay_in_the_sandbox(): void
    {
        config(['services.payway.base_url' => self::PAYWAY_SANDBOX]);
        $this->getJson('/api/packages?game=mlbb')->assertJsonPath('payment_methods', ['aba_khqr', 'bakong_khqr']);

        $this->app->detectEnvironment(fn (): string => 'production');

        $this->getJson('/api/packages?game=mlbb')->assertJsonPath('payment_methods', ['bakong_khqr']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('answers')]
    public function test_the_polling_does_what_payway_says(string $answer, array $data, OrderStatus $status, ?AdminAlert $alert = null): void
    {
        $this->fakePayWay($this->payWayPayment($answer, $data));
        $order = $this->abaOrder();

        $this->artisan('payments:poll-pending');

        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame(array_filter([$alert]), Queue::pushed(NotifyAdminJob::class)->pluck('alert')->all());
        Queue::assertPushed(FulfillOrderJob::class, $status === OrderStatus::Paid ? 1 : 0);
        $this->assertCount(1, $this->requestsTo('/check-transaction-2'));
        Http::assertSentCount(1);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: OrderStatus, 3?: AdminAlert}>
     */
    public static function answers(): array
    {
        return [
            'paid' => ['APPROVED', [], OrderStatus::Paid],
            'paid in riel' => ['APPROVED', ['payment_amount' => 4000, 'payment_currency' => 'KHR'], OrderStatus::Paid],
            'not paid' => ['PENDING', [], OrderStatus::PendingPayment],
            'cancelled' => ['CANCELLED', [], OrderStatus::PendingPayment],
            'the money is only on hold' => ['PRE-AUTH', [], OrderStatus::PendingPayment, AdminAlert::UnreadablePayment],
            'refunded' => ['REFUNDED', [], OrderStatus::PendingPayment, AdminAlert::UnreadablePayment],
            'paid, but nobody knows how much' => ['APPROVED', ['payment_amount' => null], OrderStatus::PendingPayment, AdminAlert::UnreadablePayment],
            'the wrong amount' => ['APPROVED', ['payment_amount' => 0.01], OrderStatus::ManualReview, AdminAlert::AmountMismatch],
            'the wrong amount in riel' => ['APPROVED', ['payment_amount' => 100, 'payment_currency' => 'KHR'], OrderStatus::ManualReview, AdminAlert::AmountMismatch],
        ];
    }

    public function test_the_open_page_finds_the_payment_within_seconds(): void
    {
        $this->fakePayWay(Http::sequence()->pushResponse($this->payWayPayment('PENDING'))->pushResponse($this->payWayPayment('APPROVED')));
        $order = $this->abaOrder();
        $status = fn () => $this->getJson("/api/orders/t/{$order->public_token}")->json('data.status');

        $this->assertSame('pending_payment', $status());
        $this->travel(1)->seconds();
        $this->assertSame('pending_payment', $status());
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->assertSame('paid', $status());

        Http::assertSentCount(2);
        $transaction = Transaction::sole();
        $this->assertSame(['aba_khqr', 'TKH-20250101-0001', '0.99', 'USD', md5(self::ABA_KHQR)], [
            $transaction->gateway, $transaction->external_ref, $transaction->amount, $transaction->currency, $transaction->md5_hash,
        ]);
    }

    /**
     * PayWay takes no money after the end of a payment, so there is nothing to find later.
     */
    public function test_the_polling_asks_about_an_expired_order_for_15_more_minutes(): void
    {
        $this->fakePayWay(Http::sequence()->pushResponse($this->payWayPayment('PENDING'))->pushResponse($this->payWayPayment('APPROVED')));
        $paid = $this->abaOrder();
        $this->travel(4)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');
        $this->assertSame('payment_expired', $paid->fresh()->failure_reason);

        $this->travel(14)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');
        $this->assertSame(OrderStatus::Paid, $paid->fresh()->status);

        $this->abaOrder('late', ['expires_at' => now()->subMinutes(20), 'unpaid_confirmed_at' => now()->subMinutes(16)]);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 0, confirmed: 0, errors: 0');
    }

    /**
     * Each one got "APPROVED" before another one has saved the payment. PayWayWebhookRaceTest does it with real processes.
     */
    public function test_the_page_a_webhook_and_the_polling_at_once_deliver_once(): void
    {
        $order = $this->abaOrder();
        $others = [
            fn () => $this->sendPayWayWebhook()->assertStatus(200),
            fn () => $this->artisan('payments:poll-pending')->run(),
        ];
        $this->fakePayWay(function () use (&$others) {
            array_shift($others)?->__invoke();

            return $this->payWayPayment('APPROVED');
        });

        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'paid');

        $this->assertCount(3, $this->requestsTo('/check-transaction-2'));
        $this->assertDatabaseCount('transactions', 1);
        $this->assertFalse($order->fresh()->payment_mismatch_flag);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
        Queue::assertCount(2);
    }

    /**
     * On the page of the customer and in the polling. Each gateway also has its own alert.
     */
    #[DataProvider('problems')]
    public function test_a_problem_of_one_gateway_does_not_touch_the_other(string $broken, string $works, int $status, AdminAlert $alert): void
    {
        $down = [$broken];
        $answer = fn (string $method) => in_array($method, $down, true)
            ? Http::response('', $status)
            : ($method === 'aba_khqr' ? $this->payWayPayment('APPROVED') : $this->paymentIs('success'));
        $this->fakePayWay(function () use (&$answer) {
            return $answer('aba_khqr');
        });
        $this->fakeAnajakPay(function () use (&$answer) {
            return $answer('anajakpay');
        });
        $order = fn (string $method, int $number): Order => $method === 'aba_khqr' ? $this->abaOrder("payment-{$number}") : $this->anajakPayOrder("payment-{$number}");
        [$waiting, , $first, $second] = array_map($order, [$broken, $broken, $works, $works], [1, 2, 3, 4]);

        $this->getJson("/api/orders/t/{$waiting->public_token}")->assertJsonPath('data.status', 'pending_payment');
        $this->getJson("/api/orders/t/{$first->public_token}")->assertJsonPath('data.status', 'paid');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 1, errors: 1');
        $this->assertSame(OrderStatus::Paid, $second->fresh()->status);

        $answer = fn () => Http::response('', $status);
        $order($works, 5);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 0, errors: 2');

        $alerts = Queue::pushed(NotifyAdminJob::class);
        $names = ['aba_khqr' => 'payway', 'anajakpay' => 'anajakpay'];
        $this->assertSame([$names[$broken], $names[$works]], $alerts->pluck('details.gateway')->all());
        $this->assertSame([$alert, $alert], $alerts->pluck('alert')->all());
    }

    /**
     * @return array<string, array{string, string, int, AdminAlert}>
     */
    public static function problems(): array
    {
        return [
            'PayWay is down' => ['aba_khqr', 'anajakpay', 502, AdminAlert::PaymentGatewayDown],
            'PayWay refuses our key' => ['aba_khqr', 'anajakpay', 401, AdminAlert::PaymentAccessDenied],
            'AnajakPay is down' => ['anajakpay', 'aba_khqr', 502, AdminAlert::PaymentGatewayDown],
            'AnajakPay refuses our keys' => ['anajakpay', 'aba_khqr', 401, AdminAlert::PaymentAccessDenied],
        ];
    }

    /**
     * Customers who already have a QR can still pay it.
     */
    #[TestWith(['services.aba.driver', ''])]
    #[TestWith(['services.payway.callback_url', ''])]
    #[TestWith(['services.bakong.driver', 'real'])]
    #[TestWith(['services.bakong.driver', 'mock'])]
    public function test_an_open_order_stays_with_payway_after_a_change_of_the_settings(string $setting, string $value): void
    {
        $this->fakePayWay($this->payWayPayment('APPROVED'));
        $order = $this->abaOrder();

        config([$setting => $value]);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertCount(1, $this->requestsTo('/check-transaction-2'));
    }

    /**
     * The mock reports every order with its own QR as paid, and nobody has paid them.
     */
    public function test_an_order_of_the_mock_is_not_paid_after_a_change_to_the_real_gateway(): void
    {
        config(['services.bakong.driver' => 'mock', 'services.bakong.mock_paid' => true, 'services.payway.api_key' => '']);
        $this->fakePayWay($this->payWayError(6, 'tran_id not found'));
        $this->getJson('/api/packages?game=mlbb')->assertJsonPath('payment_methods', ['aba_khqr', 'bakong_khqr']);
        $this->order()->assertStatus(201)->assertJsonPath('payment.method', 'aba_khqr')->assertJsonPath('payment.deeplink_url', null);
        Http::assertNothingSent();

        config(['services.bakong.driver' => 'anajakpay', 'services.payway.api_key' => 'test-payway-key']);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');

        $this->assertSame(OrderStatus::PendingPayment, Order::sole()->status);
        $this->assertCount(1, $this->requestsTo('/check-transaction-2'));
    }

    public function test_the_mock_pays_its_own_orders(): void
    {
        config(['services.bakong.driver' => 'mock', 'services.bakong.mock_paid' => true]);
        Http::fake();
        $this->order()->assertStatus(201);

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');

        $this->assertSame(OrderStatus::Paid, Order::sole()->status);
        Http::assertNothingSent();
    }

    public function test_the_mock_never_checks_an_order_with_a_real_qr(): void
    {
        config(['services.bakong.driver' => 'mock', 'services.bakong.mock_paid' => true]);
        $this->fakePayWay();
        $order = $this->abaOrder();

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        $this->assertCount(1, $this->requestsTo('/check-transaction-2'));
    }

    public function test_the_gateway_check_command_can_check_payway(): void
    {
        $this->fakePayWay(purchase: ['qr_string' => self::ABA_KHQR_OF_3_CENTS]);
        $length = strlen(self::ABA_KHQR_OF_3_CENTS);

        $this->artisan('payments:check-gateway --aba')
            ->expectsOutputToContain("OK: driver payway built a QR of {$length} characters, and the gateway answered \"not paid\".")
            ->assertSuccessful();

        [$purchase] = $this->requestsTo('/purchase');
        [$check] = $this->requestsTo('/check-transaction-2');
        $fields = $this->purchaseFields($purchase);
        $this->assertSame(['0.03', '3'], [$fields['amount'], $fields['lifetime']]);
        $this->assertSame($fields['tran_id'], $check['tran_id']);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('orders', 0);
        Queue::assertNothingPushed();
    }

    public function test_the_gateway_check_command_says_what_is_wrong(): void
    {
        Http::fake([self::PAYWAY_URL.'/purchase' => $this->payWayError(1, 'Wrong hash with test-payway-key')]);

        $this->artisan('payments:check-gateway --aba')
            ->expectsOutputToContain('Failed: PayWay refused the request with status 200: Wrong hash with *** (code 1).')
            ->assertFailed();
    }

    /**
     * An empty setting is not a problem of the gateway, so no admin hears about it.
     */
    #[TestWith(['anajakpay', 'services.payway.api_key', 'PAYWAY_API_KEY is not set'])]
    #[TestWith(['mock', 'services.payway.api_key', 'PAYWAY_API_KEY is not set'])]
    #[TestWith(['anajakpay', 'services.payway.merchant_id', 'PAYWAY_MERCHANT_ID is not set'])]
    #[TestWith(['anajakpay', 'services.aba.driver', 'ABA_DRIVER is not payway'])]
    public function test_the_gateway_check_command_says_which_setting_is_missing(string $bakongDriver, string $setting, string $error): void
    {
        Http::fake();
        config(['services.bakong.driver' => $bakongDriver, $setting => '']);

        $this->artisan('payments:check-gateway --aba')->expectsOutputToContain($error)->assertFailed();

        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function order(string $method = 'aba_khqr'): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', 'MLBB-DIA-56')->value('id'),
            'player_id' => '123456789',
            'zone_id' => '1234',
            'payment_method' => $method,
        ]);
    }
}
