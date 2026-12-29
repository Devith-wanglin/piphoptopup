<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesAnajakPay;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * ABA Pay goes through AnajakPay like the Bakong KHQR, so this only tests what is different.
 */
class AbaPayOrderTest extends TestCase
{
    use CreatesOrders, FakesAnajakPay, RefreshDatabase, RunsDeliveries;

    private const string ABA_LINK = 'abamobilebank://ababank.com?type=payway&qrcode=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useAbaPay();
        Queue::fake();
    }

    #[DataProvider('bakongDrivers')]
    public function test_an_order_gets_the_qr_of_aba_pay_whatever_makes_the_other_qrs(string $bakongDriver): void
    {
        $this->useAbaPay($bakongDriver);
        $this->fakeAbaPay();

        $this->order()
            ->assertStatus(201)
            ->assertJsonPath('payment.method', 'aba_khqr')
            ->assertJsonPath('payment.qr_string', self::ABA_KHQR)
            ->assertJsonPath('payment.deeplink_url', null)
            ->assertJsonPath('payment.expires_at', '2030-01-01T12:03:00Z');

        $order = Order::sole();
        $this->assertSame(['aba_khqr', self::ABA_KHQR], [$order->payment_method, $order->qr_string]);
        $signed = [
            'transaction_id' => $order->payment_ref,
            'amount' => '0.99',
            'success_url' => 'http://localhost/api/webhooks/anajakpay',
            'remark' => 'TKH-20300101-0001',
        ];
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::ANAJAKPAY_URL.'/qr-api-khqrcc'
            && $request->data() === [...$signed, 'currency' => 'USD', 'hash' => sha1('test-secret'.implode('', $signed))]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bakongDrivers(): array
    {
        return ['AnajakPay' => ['anajakpay'], 'Bakong' => ['real']];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('wrongQrs')]
    public function test_nobody_can_order_with_a_qr_that_pays_somebody_else(string $qr, array $settings, string $error): void
    {
        config($settings);
        $this->fakeAbaPay(qr: $qr);

        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'PAYMENT_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->details['gateway'] === 'aba_khqr'
            && str_contains($job->details['error'], $error));
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function wrongQrs(): array
    {
        return [
            'the account of the Bakong KHQR' => [
                self::ABA_KHQR,
                ['services.anajakpay.aba_account_id' => 'aba@devb', 'services.bakong.account_id' => 'shop_kh@devb'],
                'ANAJAKPAY_ABA_ACCOUNT_ID is another account',
            ],
            'another merchant' => [self::ABA_KHQR, ['services.anajakpay.aba_merchant_id' => '654321'], 'pays the merchant "123456"'],
            'a merchant that we do not expect' => [self::ABA_KHQR, ['services.anajakpay.aba_merchant_id' => ''], 'pays the merchant "123456"'],
            'a person with a number that we do not expect' => [
                '00020101021229380012shop_kh@devb01061234560208Dev Bank52045999530384054040.995802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-00019934001318934992000000113189349938000063048C3B',
                ['services.anajakpay.aba_merchant_id' => ''],
                'pays the merchant "123456"',
            ],
            'two accounts' => [
                '00020101021229160012shop_kh@devb30380012evil_kh@devb01061234560208Dev Bank52045999530384054040.995802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304E6D3',
                [],
                'names two accounts',
            ],
            'no merchant' => [self::KHQR, [], 'pays the merchant ""'],
            '3 cents' => [self::ABA_KHQR_OF_3_CENTS, [], 'asks for 0.03 USD instead of 0.99 USD'],
        ];
    }

    public function test_a_qr_without_a_merchant_is_fine_when_the_settings_have_none(): void
    {
        config(['services.anajakpay.aba_merchant_id' => '']);
        $this->fakeAbaPay(qr: self::KHQR);

        $this->order()->assertStatus(201);
    }

    #[DataProvider('neededSettings')]
    public function test_nobody_can_choose_aba_pay_before_it_has_its_settings(string $setting): void
    {
        Http::fake();
        $this->getJson('/api/packages?game=mlbb')->assertJsonPath('payment_methods', ['aba_khqr', 'bakong_khqr']);

        config(["services.anajakpay.{$setting}" => '']);

        $this->getJson('/api/packages?game=mlbb')->assertJsonPath('payment_methods', ['bakong_khqr']);
        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'PAYMENT_UNAVAILABLE');
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function neededSettings(): array
    {
        return ['profile' => ['api_key'], 'secret' => ['secret_key'], 'account' => ['aba_account_id']];
    }

    /**
     * The customer pays whatever the link says, so a link with another QR in it is not shown.
     *
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('links')]
    public function test_only_a_link_with_our_qr_opens_the_aba_app(array $data, ?string $link, int $warnings): void
    {
        $logs = $this->recordLogs();
        $this->fakeAbaPay(data: $data);

        $token = $this->order()->assertStatus(201)->assertJsonPath('payment.deeplink_url', $link)->json('public_token');
        $this->getJson("/api/orders/t/{$token}")->assertJsonPath('data.payment.deeplink_url', $link);

        $lines = array_filter((array) $logs, fn (string $line): bool => str_contains($line, 'anajakpay.deeplink'));
        $this->assertSame(array_fill(0, $warnings, 'anajakpay.deeplink.without_our_qr {"field":"other_link"} '), array_values($lines));
    }

    /**
     * @return array<string, array{array<string, mixed>, string|null, int}>
     */
    public static function links(): array
    {
        $encoded = self::ABA_LINK.rawurlencode(self::ABA_KHQR);
        $foreign = self::ABA_LINK.rawurlencode(self::ABA_KHQR_OF_3_CENTS);

        return [
            'encoded' => [['abapay_deeplink' => $encoded], $encoded, 0],
            'not encoded' => [['link' => self::ABA_LINK.self::ABA_KHQR], self::ABA_LINK.self::ABA_KHQR, 0],
            'with plus signs for spaces' => [['link' => self::ABA_LINK.urlencode(self::ABA_KHQR)], self::ABA_LINK.urlencode(self::ABA_KHQR), 0],
            'another QR next to ours' => [['other_link' => $foreign.'&note='.rawurlencode(self::ABA_KHQR)], null, 1],
            'another QR' => [['other_link' => $foreign], null, 1],
            'another QR first' => [['other_link' => $foreign, 'link' => $encoded], $encoded, 1],
            'another scheme' => [['link' => 'https://ababank.test/?qrcode='.rawurlencode(self::ABA_KHQR)], null, 0],
            'not a text' => [['link' => [$encoded]], null, 0],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('answers')]
    public function test_a_payment_is_checked_at_the_address_of_aba_pay(string $answer, array $data, OrderStatus $status, ?AdminAlert $alert = null): void
    {
        $this->fakeAbaPay($this->paymentIs($answer, $data));
        $order = $this->abaOrder();

        $this->artisan('payments:poll-pending');

        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame(array_filter([$alert]), Queue::pushed(NotifyAdminJob::class)->pluck('alert')->all());
        Queue::assertPushed(FulfillOrderJob::class, $status === OrderStatus::Paid ? 1 : 0);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::ANAJAKPAY_URL.'/check-transv2-khqrcc'
            && $request->data() === ['transaction_id' => $order->payment_ref, 'hash' => sha1("test-secret{$order->payment_ref}")]);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: OrderStatus, 3?: AdminAlert}>
     */
    public static function answers(): array
    {
        return [
            'paid' => ['success', ['amount' => '0.99', 'currency' => 'USD'], OrderStatus::Paid],
            'not paid' => ['pending', [], OrderStatus::PendingPayment],
            'paid, but nobody knows how much' => ['success', [], OrderStatus::PendingPayment, AdminAlert::UnreadablePayment],
            'the wrong amount' => ['success', ['amount' => '0.01', 'currency' => 'USD'], OrderStatus::ManualReview, AdminAlert::AmountMismatch],
        ];
    }

    public function test_the_polling_asks_again_about_an_expired_order(): void
    {
        $this->fakeAbaPay(Http::sequence()->pushResponse($this->paymentIs('expired'))->pushResponse($this->paymentIs('success')));
        $order = $this->abaOrder();
        $this->travel(4)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');

        $this->travel(23)->hours();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    /**
     * Each one got "success" from the gateway before another one has saved the payment.
     */
    public function test_three_webhooks_and_the_polling_at_once_deliver_once(): void
    {
        $order = $this->abaOrder();
        $others = [
            fn () => $this->sendAnajakPayWebhook()->assertStatus(200),
            fn () => $this->sendAnajakPayWebhook()->assertStatus(200),
            fn () => $this->artisan('payments:poll-pending')->run(),
        ];
        $this->fakeAbaPay(function () use (&$others) {
            array_shift($others)?->__invoke();

            return $this->paymentIs('success');
        });

        $this->sendAnajakPayWebhook()->assertStatus(200);

        $this->assertCount(4, $this->requestsTo('/check-transv2-khqrcc'));
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 1);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertNotPushed(NotifyAdminJob::class);
    }

    public function test_a_webhook_alone_never_pays_an_order(): void
    {
        $this->fakeAbaPay();
        $order = $this->abaOrder();

        $this->sendAnajakPayWebhook(secret: 'other-secret')->assertStatus(401);
        Http::assertNothingSent();

        $this->sendAnajakPayWebhook()->assertStatus(200);
        Http::assertSentCount(1);
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        Queue::assertNothingPushed();
    }

    /**
     * On the page of the customer and in the polling. Each method also has its own alert.
     */
    #[DataProvider('problems')]
    public function test_a_problem_of_one_method_does_not_touch_the_other(string $broken, string $works, int $status): void
    {
        $answers = [$broken => Http::response('', $status), $works => $this->paymentIs('success')];
        $this->fakeAbaPay(function () use (&$answers) {
            return $answers['aba_khqr'];
        });
        $this->fakeAnajakPay(function () use (&$answers) {
            return $answers['anajakpay'];
        });
        [$waiting, , $first, $second] = array_map(
            fn (string $method, int $number): Order => $this->anajakPayOrder("payment-{$number}", ['payment_method' => $method]),
            [$broken, $broken, $works, $works],
            [1, 2, 3, 4],
        );

        $this->getJson("/api/orders/t/{$waiting->public_token}")->assertJsonPath('data.status', 'pending_payment');
        $this->getJson("/api/orders/t/{$first->public_token}")->assertJsonPath('data.status', 'paid');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 1, errors: 1');
        $this->assertSame(OrderStatus::Paid, $second->fresh()->status);

        $answers[$works] = Http::response('', $status);
        $this->anajakPayOrder('payment-5', ['payment_method' => $works]);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 0, errors: 2');

        $this->assertSame([$broken, $works], Queue::pushed(NotifyAdminJob::class)->pluck('details.gateway')->all());
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function problems(): array
    {
        return [
            'ABA Pay is down' => ['aba_khqr', 'anajakpay', 502],
            'ABA Pay refuses our keys' => ['aba_khqr', 'anajakpay', 403],
            'the Bakong KHQR is down' => ['anajakpay', 'aba_khqr', 502],
            'the Bakong KHQR refuses our keys' => ['anajakpay', 'aba_khqr', 403],
        ];
    }

    public function test_the_keys_are_never_logged_and_not_sent_to_the_admin(): void
    {
        $logs = $this->recordLogs();
        Http::fake([
            self::ANAJAKPAY_URL.'/qr-api-khqrcc' => fn (Request $request) => throw new ConnectionException("Operation timed out for {$request->url()}"),
            self::ANAJAKPAY_URL.'/check-transv2-khqrcc' => Http::response(['responseCode' => 1, 'responseMessage' => 'Invalid hash of test-profile with test-secret']),
        ]);
        $this->abaOrder();

        $this->order()->assertStatus(503);
        $this->artisan('payments:poll-pending');

        $alerts = Queue::pushed(NotifyAdminJob::class);
        $this->assertSame([AdminAlert::PaymentGatewayDown, AdminAlert::PaymentAccessDenied], $alerts->pluck('alert')->all());
        $text = implode("\n", (array) $logs).json_encode($alerts->pluck('details'), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('timed out for https://anajakpay.test/api/***/payment-gateway', $text);
        $this->assertStringContainsString('Invalid hash of *** with ***', $text);
        $this->assertStringNotContainsString('test-profile', $text);
        $this->assertStringNotContainsString('test-secret', $text);
    }

    /**
     * The mock reports every order with its own QR as paid, and nobody has paid them.
     */
    public function test_an_order_of_the_mock_is_not_paid_after_a_change_to_the_real_gateway(): void
    {
        config(['services.bakong.driver' => 'mock', 'services.bakong.mock_paid' => true]);
        $this->fakeAbaPay(Http::response(['responseCode' => 1, 'responseMessage' => 'Transaction Not Found']));
        $this->order()->assertStatus(201);
        Http::assertNothingSent();

        config(['services.bakong.driver' => 'anajakpay']);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');

        $this->assertSame(OrderStatus::PendingPayment, Order::sole()->status);
        $this->assertCount(1, $this->requestsTo('/check-transv2-khqrcc'));
    }

    public function test_the_mock_never_checks_an_order_with_a_real_qr(): void
    {
        config(['services.bakong.driver' => 'mock', 'services.bakong.mock_paid' => true]);
        $this->fakeAbaPay();
        $order = $this->abaOrder();

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        $this->assertCount(1, $this->requestsTo('/check-transv2-khqrcc'));
    }

    public function test_the_gateway_check_command_can_check_aba_pay(): void
    {
        $this->fakeAbaPay(qr: self::ABA_KHQR_OF_3_CENTS);

        $this->artisan('payments:check-gateway --aba')->expectsOutputToContain('OK: driver aba_khqr')->assertSuccessful();

        // Before the first use, this is how the shop finds its account.
        config(['services.anajakpay.aba_account_id' => '']);
        $this->artisan('payments:check-gateway --aba')->expectsOutputToContain('pays into "shop_kh@devb"')->assertFailed();
        Http::assertSentCount(3);
        $this->assertCount(2, $this->requestsTo('/qr-api-khqrcc'));
        $this->assertCount(1, $this->requestsTo('/check-transv2-khqrcc'));
        $this->assertDatabaseCount('orders', 0);
    }

    private function order(): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', 'MLBB-DIA-56')->value('id'),
            'player_id' => '123456789',
            'zone_id' => '1234',
            'payment_method' => 'aba_khqr',
        ]);
    }
}
