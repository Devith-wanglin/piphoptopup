<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\UnreadablePaymentException;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\Transaction;
use App\Services\Payment\BakongService;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use RuntimeException;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesAnajakPay;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

class AnajakPayDriverTest extends TestCase
{
    use CreatesOrders, FakesAnajakPay, RefreshDatabase, RunsDeliveries;

    private const string BAKONG_URL = 'https://bakong.test/v1/check_transaction_by_md5';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useAnajakPay();
        Queue::fake();
    }

    public function test_the_settings_come_from_the_env_file(): void
    {
        $this->assertSame([
            'base_url' => 'https://anajakpay.test',
            'api_key' => 'test-profile',
            'secret_key' => 'test-secret',
            'timeout' => 7,
            'aba_profile_id' => 'test-profile',
            'aba_secret_key' => 'test-secret',
            'aba_account_id' => 'shop_kh@devb',
            'aba_merchant_id' => '123456',
        ], config('services.anajakpay'));
    }

    #[WithEnvironmentVariable('ANAJAKPAY_ABA_PROFILE_ID', 'aba-profile')]
    #[WithEnvironmentVariable('ANAJAKPAY_ABA_SECRET_KEY', 'aba-secret')]
    public function test_aba_pay_uses_its_own_keys_when_it_has_some(): void
    {
        $this->assertSame(['test-profile', 'aba-profile'], [config('services.anajakpay.api_key'), config('services.anajakpay.aba_profile_id')]);
        $this->assertSame(['test-secret', 'aba-secret'], [config('services.anajakpay.secret_key'), config('services.anajakpay.aba_secret_key')]);
    }

    #[WithEnvironmentVariable('ANAJAKPAY_BASE_URL', '')]
    #[WithEnvironmentVariable('ANAJAKPAY_TIMEOUT', '')]
    public function test_only_the_keys_have_no_default(): void
    {
        $this->assertSame('https://anajakpay.com', config('services.anajakpay.base_url'));
        $this->assertSame(10, config('services.anajakpay.timeout'));
    }

    public function test_an_order_gets_the_khqr_of_the_gateway(): void
    {
        $this->fakeAnajakPay();

        $payment = $this->order()
            ->assertStatus(201)
            ->assertJsonPath('payment.method', 'anajakpay')
            ->assertJsonPath('payment.qr_string', self::KHQR)
            ->assertJsonPath('payment.qr_image_url', null)
            ->assertJsonPath('payment.expires_at', '2030-01-01T12:03:00Z')
            ->json('payment');

        $order = Order::sole();
        $this->assertMatchesRegularExpression('/^TKH-20300101-0001-[a-z0-9]{6}$/', $order->payment_ref);
        $this->assertSame([$payment['reference'], 'anajakpay'], [$order->payment_ref, $order->payment_method]);
        $signed = [
            'transaction_id' => $order->payment_ref,
            'amount' => '0.99',
            'success_url' => 'http://localhost/api/webhooks/anajakpay',
            'remark' => 'TKH-20300101-0001',
        ];
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::ANAJAKPAY_URL.'/qr-api'
            && $request->isForm()
            && $request->data() === [...$signed, 'currency' => 'USD', 'hash' => sha1('test-secret'.implode('', $signed))]);
    }

    public function test_the_same_order_number_in_another_database_is_another_payment(): void
    {
        $order = new Order(['order_number' => 'TKH-20300101-0001', 'amount_usd' => '0.99', 'expires_at' => now()->addMinutes(30)]);
        $this->fakeAnajakPay();

        $first = $this->service()->generateQr($order);
        // The other database has its own cache, so it does not know the QR of the fake gateway yet.
        Cache::flush();

        $this->assertNotSame($first['reference'], $this->service()->generateQr($order)['reference']);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('unusableQrs')]
    public function test_nobody_can_order_without_a_qr_that_pays_us_the_right_amount(?string $qr, array $settings = []): void
    {
        config($settings);
        $this->fakeAnajakPay(qr: $qr);

        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'PAYMENT_UNAVAILABLE');
        $this->order()->assertStatus(503);

        $this->assertDatabaseCount('orders', 0);
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::PaymentGatewayDown);
    }

    /**
     * The QRs are made with bakong-khqr 1.0.20 from npm.
     *
     * @return array<string, array{0: string|null, 1?: array<string, mixed>}>
     */
    public static function unusableQrs(): array
    {
        return [
            'no QR' => [null],
            'the end is missing' => [substr(self::KHQR, 0, -10)],
            'the account is changed' => [str_replace('shop_kh@devb', 'shop_xx@devb', self::KHQR)],
            'another account' => [self::KHQR, ['services.bakong.account_id' => 'other@devb']],
            'our account is not known' => [self::KHQR, ['services.bakong.account_id' => null]],
            '5 dollars' => ['00020101021229160012shop_kh@devb520459995303840540155802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304D6E1'],
            '4000 riel' => ['00020101021229160012shop_kh@devb520459995303116540440005802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304FCB8'],
            'no profile' => [self::KHQR, ['services.anajakpay.api_key' => null]],
            'no secret' => [self::KHQR, ['services.anajakpay.secret_key' => null]],
        ];
    }

    /**
     * Otherwise every order would fail at once, without a word to the admin.
     */
    public function test_a_qr_that_has_already_expired_is_refused(): void
    {
        $this->fakeAnajakPay();
        $this->travelTo('2030-01-01 12:03:01');

        $this->order()->assertStatus(503);

        $this->assertDatabaseCount('orders', 0);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => str_contains($job->details['error'], 'Check the clock'));
    }

    public function test_two_orders_never_share_a_qr(): void
    {
        $this->fakeAnajakPay();

        $this->order()->assertStatus(201);
        $this->order()->assertStatus(503);

        $this->assertDatabaseCount('orders', 1);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => str_contains($job->details['error'], 'QR of another order'));
    }

    #[DataProvider('payments')]
    public function test_a_payment_is_read_from_the_answer(array $data, string $amount, string $currency): void
    {
        $this->fakeAnajakPay($this->paymentIs('success', $data));

        $result = $this->service()->verifyTransaction($this->anajakPayOrder());

        $this->assertSame([true, $amount, $currency, 'TKH-20250101-0001-abc123'], [
            $result['found'], $result['amount'], $result['currency'], $result['transaction_hash'],
        ]);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::ANAJAKPAY_URL.'/check-trans'
            && $request->data() === ['transaction_id' => 'TKH-20250101-0001-abc123', 'hash' => sha1('test-secretTKH-20250101-0001-abc123')]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function payments(): array
    {
        return [
            'dollars' => [['amount' => '0.99', 'currency' => 'USD'], '0.99', 'USD'],
            'a number, and no currency' => [['amount' => 0.99], '0.99', 'USD'],
            'riel' => [['amount' => 4000, 'currency' => 'khr'], '4000', 'KHR'],
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('unpaidAnswers')]
    public function test_no_money_received_means_not_found(array $answer, int $status = 200): void
    {
        $this->fakeAnajakPay(Http::response($answer, $status));

        $this->assertFalse($this->service()->verifyTransaction($this->anajakPayOrder())['found']);
        Http::assertSentCount(1);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1?: int}>
     */
    public static function unpaidAnswers(): array
    {
        return [
            'pending' => [['responseCode' => 0, 'data' => ['status' => 'pending', 'amount' => '0.99']]],
            'failed' => [['responseCode' => 0, 'data' => ['status' => 'FAILED']]],
            'expired' => [['responseCode' => 0, 'data' => ['status' => 'expired']]],
            'not known yet' => [['responseCode' => 1, 'responseMessage' => 'Transaction Not Found']],
            'not known yet, with status 404' => [['responseCode' => 1, 'responseMessage' => 'Transaction not found'], 404],
            'not known yet, without a code' => [['responseMessage' => 'Transaction Not Found'], 404],
            'the expiry as a message' => [['responseCode' => 1, 'responseMessage' => 'Transaction Expired']],
        ];
    }

    /**
     * @param  array<string, mixed>|string  $answer
     * @param  class-string<RuntimeException>  $exception
     */
    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_never_counts_as_paid_or_unpaid(array|string $answer, int $status, string $exception, int $tries = 1): void
    {
        $this->fakeAnajakPay(Http::response($answer, $status));

        try {
            $this->service()->verifyTransaction($this->anajakPayOrder());
            $this->fail('An exception was expected.');
        } catch (RuntimeException $e) {
            $this->assertSame($exception, $e::class);
        }

        Http::assertSentCount($tries);
    }

    /**
     * @return array<string, array{0: array<string, mixed>|string, 1: int, 2: class-string<RuntimeException>, 3?: int}>
     */
    public static function unclearAnswers(): array
    {
        return [
            'server error' => ['', 502, PaymentGatewayException::class, 3],
            'too many requests' => [['message' => 'Too Many Attempts.'], 429, PaymentGatewayException::class],
            'wrong profile' => [['responseCode' => 1, 'responseMessage' => 'Merchant Profile Not Found'], 404, PaymentAccessDeniedException::class],
            'wrong secret' => [['responseCode' => 1, 'responseMessage' => 'Invalid Security Hash'], 200, PaymentAccessDeniedException::class],
            'blocked' => ['<html></html>', 403, PaymentAccessDeniedException::class],
            'page instead of JSON' => ['<html></html>', 200, PaymentAccessDeniedException::class],
            'redirect without an address' => ['', 302, PaymentAccessDeniedException::class],
            'success without an amount' => [['responseCode' => 0, 'data' => ['status' => 'success']], 200, UnreadablePaymentException::class],
            'success without data' => [['responseCode' => 0, 'responseMessage' => 'Success'], 200, UnreadablePaymentException::class],
            'success with nothing paid' => [['responseCode' => 0, 'data' => ['status' => 'success', 'amount' => 0]], 200, UnreadablePaymentException::class],
            'success in an unknown currency' => [['responseCode' => 0, 'data' => ['status' => 'success', 'amount' => '0.99', 'currency' => '840']], 200, UnreadablePaymentException::class],
            'another status' => [['responseCode' => 0, 'data' => ['status' => 'refunded', 'amount' => '0.99']], 200, UnreadablePaymentException::class],
            'a new message about this order' => [['responseCode' => 1, 'responseMessage' => 'Transaction on hold'], 200, UnreadablePaymentException::class],
        ];
    }

    /**
     * Both customers may have paid, so somebody has to look at both orders.
     */
    public function test_the_admin_hears_once_about_every_payment_that_cannot_be_read(): void
    {
        $this->fakeAnajakPay($this->paymentIs('success', []));
        $first = $this->anajakPayOrder('first');
        $second = $this->anajakPayOrder('second');

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 0, errors: 2');
        $this->travel(5)->hours();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 0, errors: 2');

        $alerts = Queue::pushed(NotifyAdminJob::class);
        $this->assertSame([AdminAlert::UnreadablePayment, AdminAlert::UnreadablePayment], $alerts->pluck('alert')->all());
        $this->assertSame([
            ['order_number' => $first->order_number, 'error' => 'AnajakPay gave an unexpected answer about first: "success", amount null USD.'],
            ['order_number' => $second->order_number, 'error' => 'AnajakPay gave an unexpected answer about second: "success", amount null USD.'],
        ], $alerts->pluck('details')->all());
    }

    /**
     * It is about one order, and not about our keys.
     */
    public function test_a_message_about_one_order_does_not_delay_the_others(): void
    {
        $this->fakeAnajakPay(fn (Request $request) => $request['transaction_id'] === 'odd'
            ? Http::response(['responseCode' => 1, 'responseMessage' => 'Transaction on hold'])
            : $this->paymentIs('success'));
        $odd = $this->anajakPayOrder('odd');
        $first = $this->anajakPayOrder('first');
        $second = $this->anajakPayOrder('second');

        $this->getJson("/api/orders/t/{$odd->public_token}")->assertJsonPath('data.status', 'pending_payment');
        $this->getJson("/api/orders/t/{$first->public_token}")->assertJsonPath('data.status', 'paid');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 1, errors: 1');

        $this->assertSame(OrderStatus::Paid, $second->fresh()->status);
        $this->assertSame([AdminAlert::UnreadablePayment], Queue::pushed(NotifyAdminJob::class)->pluck('alert')->all());
    }

    #[DataProvider('triesOfACheck')]
    public function test_a_timeout_is_tried_again_only_while_no_customer_waits(bool $isCustomerWaiting, int $expected): void
    {
        $tries = 0;
        $this->fakeAnajakPay($this->timeout($tries));

        try {
            $this->service()->verifyTransaction($this->anajakPayOrder(), $isCustomerWaiting);
            $this->fail('An exception was expected.');
        } catch (PaymentGatewayException) {
            $this->assertSame($expected, $tries);
        }
    }

    /**
     * @return array<string, array{bool, int}>
     */
    public static function triesOfACheck(): array
    {
        return ['background' => [false, 3], 'customer' => [true, 1]];
    }

    /**
     * AnajakPay takes 50 requests a minute. The scheduler stops first, then the open pages, and new orders last.
     */
    public function test_the_checks_leave_room_for_new_orders(): void
    {
        $this->fakeAnajakPay();
        for ($number = 1; $number <= 25; $number++) {
            $last = $this->anajakPayOrder("payment-{$number}");
        }

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 20, confirmed: 0, errors: 0');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 0, confirmed: 0, errors: 0');
        $this->getJson("/api/orders/t/{$last->public_token}")->assertOk();
        Http::assertSentCount(21);

        RateLimiter::increment('anajakpay.requests', amount: 19);
        $this->travel(4)->seconds();
        $this->getJson("/api/orders/t/{$last->public_token}")->assertJsonPath('data.status', 'pending_payment');
        Http::assertSentCount(21);
        $this->order()->assertStatus(201);
        Http::assertSentCount(22);
        Queue::assertNotPushed(NotifyAdminJob::class);

        // A new minute. The next run goes on where the last one stopped.
        $this->travel(61)->seconds();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 6, confirmed: 0, errors: 0');
        Http::assertSent(fn (Request $request): bool => $request['transaction_id'] === 'payment-21');
    }

    public function test_nobody_can_order_when_all_requests_of_the_minute_are_used_up(): void
    {
        $this->fakeAnajakPay();
        RateLimiter::increment('anajakpay.requests', amount: 50);

        $this->order()->assertStatus(503)->assertJsonPath('error.code', 'PAYMENT_UNAVAILABLE');

        Http::assertNothingSent();
        Queue::assertPushed(NotifyAdminJob::class, 1);
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[TestWith([['Retry-After' => '45'], 45])]
    #[TestWith([[], 60])]
    #[TestWith([['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'], 60])]
    public function test_after_a_429_nothing_is_sent_for_as_long_as_the_gateway_wants(array $headers, int $seconds): void
    {
        $this->fakeAbaPay($this->paymentIs('success'));
        $this->fakeAnajakPay(Http::sequence()->push(['message' => 'Too Many Attempts.'], 429, $headers)->pushResponse($this->paymentIs('success')));
        config(['services.anajakpay.aba_account_id' => 'shop_kh@devb']);
        $first = $this->anajakPayOrder('first');
        $second = $this->abaOrder('second');
        $this->getJson("/api/orders/t/{$first->public_token}")->assertJsonPath('data.status', 'pending_payment');

        $this->travel($seconds - 1)->seconds();
        $this->getJson("/api/orders/t/{$second->public_token}")->assertJsonPath('data.status', 'pending_payment');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 0, errors: 2');
        $this->order()->assertStatus(503);
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 2, errors: 0');
    }

    /**
     * The profile is a part of every address, and the message of a timeout contains the address.
     */
    public function test_the_keys_are_never_logged_and_not_sent_to_the_admin(): void
    {
        $tries = 0;
        $logs = $this->recordLogs();
        Http::fake([
            self::ANAJAKPAY_URL.'/qr-api' => $this->timeout($tries),
            self::ANAJAKPAY_URL.'/check-trans' => Http::sequence()
                ->pushResponse(Http::response(['responseCode' => 1, 'responseMessage' => 'Invalid hash of test-profile']))
                ->pushResponse($this->timeout($tries)),
        ]);
        $order = $this->anajakPayOrder();

        $this->order()->assertStatus(503);
        $this->getJson("/api/orders/t/{$order->public_token}")->assertOk();
        $this->artisan('payments:poll-pending');
        config(['services.anajakpay.base_url' => 'https:///anajakpay.test']);
        $this->travel(2)->hours();
        $this->order()->assertStatus(503);

        $alerts = Queue::pushed(NotifyAdminJob::class);
        $this->assertCount(3, $alerts);
        $text = implode("\n", (array) $logs).json_encode($alerts->pluck('details'), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Operation timed out for https://anajakpay.test/api/***/payment-gateway', $text);
        $this->assertStringContainsString('Unable to parse URI: https:///anajakpay.test/api/***/payment-gateway', $text);
        $this->assertStringContainsString('Invalid hash of ***', $text);
        $this->assertStringNotContainsString('test-profile', $text);
        $this->assertStringNotContainsString('test-secret', $text);
    }

    public function test_the_open_page_finds_the_payment_within_seconds_and_without_a_scheduler(): void
    {
        $this->fakeAnajakPay(Http::sequence()->pushResponse($this->paymentIs('pending'))->pushResponse($this->paymentIs('success')));
        $order = $this->anajakPayOrder();
        $status = fn () => $this->getJson("/api/orders/t/{$order->public_token}")->json('data.status');

        $this->assertSame('pending_payment', $status());
        // A second tab does not ask the gateway again.
        $this->travel(1)->seconds();
        $this->assertSame('pending_payment', $status());
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->assertSame('paid', $status());
        $this->travel(3)->seconds();
        $this->assertSame('paid', $status());

        Http::assertSentCount(2);
        $transaction = Transaction::sole();
        $this->assertSame(['anajakpay', 'TKH-20250101-0001', '0.99', 'USD', md5(self::KHQR)], [
            $transaction->gateway, $transaction->external_ref, $transaction->amount, $transaction->currency, $transaction->md5_hash,
        ]);
        Queue::assertPushedOn('high', FulfillOrderJob::class);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
        Queue::assertCount(2);
    }

    public function test_the_polling_finds_the_payment_after_the_customer_has_closed_the_page(): void
    {
        $this->fakeAnajakPay(fn (Request $request) => $this->paymentIs($request['transaction_id'] === 'paid' ? 'success' : 'pending'));
        $this->anajakPayOrder('open');
        $paid = $this->anajakPayOrder('paid');

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 1, errors: 0');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');

        $this->assertSame(OrderStatus::Paid, $paid->fresh()->status);
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    /**
     * The gateway does not say when the customer paid, and a QR lives only 3 minutes.
     */
    public function test_a_payment_in_the_last_second_is_delivered(): void
    {
        $this->fakeAnajakPay(Http::sequence()->pushResponse($this->paymentIs('pending'))->pushResponse($this->paymentIs('success')));
        $order = $this->anajakPayOrder();
        $this->travel(181)->seconds();

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');
        $this->assertSame('payment_expired', $order->fresh()->failure_reason);
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');

        $this->assertSame([OrderStatus::Paid, null], [$order->fresh()->status, $order->fresh()->failure_reason]);
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    /**
     * AnajakPay asks Bakong itself, and on 25 December 2026 Bakong was down for more than 12 hours.
     */
    #[DataProvider('lateNews')]
    public function test_a_payment_that_the_gateway_itself_finds_late_is_delivered(string $statusBefore, int $minutes): void
    {
        $isKnown = false;
        $this->fakeAnajakPay(function () use (&$isKnown, $statusBefore) {
            return $this->paymentIs($isKnown ? 'success' : $statusBefore);
        });
        $order = $this->anajakPayOrder();
        $this->travel(4)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');
        $this->travel($minutes)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');

        $isKnown = true;
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function lateNews(): array
    {
        return ['20 minutes' => ['pending', 20], '23 hours' => ['expired', 23 * 60]];
    }

    public function test_every_run_asks_again_about_one_expired_order_for_a_day(): void
    {
        $this->fakeAnajakPay();
        foreach (['first', 'second', 'third'] as $reference) {
            $this->anajakPayOrder($reference);
        }
        $this->travel(4)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 3, confirmed: 0, errors: 0');

        $this->travel(16)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');
        $this->travel(24)->hours();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 0, confirmed: 0, errors: 0');
    }

    public function test_a_wrong_amount_is_not_delivered(): void
    {
        $this->fakeAnajakPay($this->paymentIs('success', ['amount' => '0.01', 'currency' => 'USD']));
        $order = $this->anajakPayOrder();

        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'manual_review');

        Queue::assertNotPushed(FulfillOrderJob::class);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::AmountMismatch);
    }

    /**
     * BAKONG_DRIVER changes while customers are paying, and every order must be checked where its QR was made.
     */
    #[DataProvider('drivers')]
    public function test_an_order_stays_with_the_gateway_that_made_its_qr(string $driver): void
    {
        $this->useBakongToo();
        config(['services.bakong.driver' => $driver, 'services.bakong.mock_paid' => true]);
        Http::fake([
            self::ANAJAKPAY_URL.'/check-trans' => $this->paymentIs('pending'),
            self::BAKONG_URL => Http::response(['responseCode' => 1, 'errorCode' => 1, 'data' => null]),
        ]);
        $this->anajakPayOrder();
        $this->createOrder(['qr_string' => 'bakong-qr', 'expires_at' => now()->addMinutes(30)]);

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 0, errors: 0');

        $this->assertCount(1, $this->requestsTo('/check-trans'));
        $this->assertCount($driver === 'mock' ? 0 : 1, $this->requestsTo('/v1/check_transaction_by_md5'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function drivers(): array
    {
        return ['new orders with AnajakPay' => ['anajakpay'], 'new orders with Bakong' => ['real'], 'new orders with the mock' => ['mock']];
    }

    /**
     * On 26 December 2026, orders from before the change were still waiting for Bakong, which was down.
     */
    public function test_an_outage_of_one_gateway_does_not_stop_the_other(): void
    {
        $this->useBakongToo();
        Http::fake([self::BAKONG_URL => Http::response('', 503), self::ANAJAKPAY_URL.'/check-trans' => $this->paymentIs('success')]);
        $old = $this->createOrder(['qr_string' => 'bakong-1', 'expires_at' => now()->addMinutes(30)]);
        // More than one run can check.
        for ($number = 2; $number <= 51; $number++) {
            $this->createOrder(['qr_string' => "bakong-{$number}", 'expires_at' => now()->addMinutes(30)]);
        }
        $first = $this->anajakPayOrder('first');
        $second = $this->anajakPayOrder('second');

        // The failed check of an old order pauses only the checks at Bakong.
        $this->getJson("/api/orders/t/{$old->public_token}")->assertJsonPath('data.status', 'pending_payment');
        $this->getJson("/api/orders/t/{$first->public_token}")->assertJsonPath('data.status', 'paid');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 1, errors: 1');

        $this->assertSame(OrderStatus::Paid, $second->fresh()->status);
        Queue::assertPushed(FulfillOrderJob::class, 2);
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::PaymentGatewayDown
            && $job->details['gateway'] === 'real');
    }

    /**
     * Everything that can find a payment does it in the same moment: each one got "success" from the gateway before
     * another one has saved the payment.
     */
    public function test_a_payment_that_is_found_three_times_at_once_is_delivered_once(): void
    {
        $order = $this->anajakPayOrder();
        $others = [
            fn () => $this->sendAnajakPayWebhook()->assertStatus(200),
            fn () => $this->artisan('payments:poll-pending')->run(),
        ];
        $this->fakeAnajakPay(function () use (&$others) {
            // This request is still waiting for its answer while the next one starts.
            array_shift($others)?->__invoke();

            return $this->paymentIs('success');
        });

        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'paid');

        Http::assertSentCount(3);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertFalse($order->fresh()->payment_mismatch_flag);
        Queue::assertPushed(FulfillOrderJob::class, 1);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
        Queue::assertCount(2);
    }

    public function test_the_gateway_check_command_says_what_is_wrong(): void
    {
        $qr = '00020101021229160012shop_kh@devb520459995303840540155802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304D6E1';
        $this->fakeAnajakPay(qr: $qr);
        $this->artisan('payments:check-gateway')->expectsOutputToContain('asks for 5 USD instead of')->assertFailed();

        config(['services.anajakpay.secret_key' => null]);
        $this->artisan('payments:check-gateway')->expectsOutputToContain('ANAJAKPAY_SECRET_KEY is not set')->assertFailed();
        $this->assertDatabaseCount('orders', 0);
    }

    private function useBakongToo(): void
    {
        config(['services.bakong.api_url' => 'https://bakong.test', 'services.bakong.token' => 'token']);
    }

    private function timeout(int &$tries): Closure
    {
        return function (Request $request) use (&$tries): never {
            $tries++;

            throw new ConnectionException("cURL error 28: Operation timed out for {$request->url()}");
        };
    }

    private function order(): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', 'MLBB-DIA-56')->value('id'),
            'player_id' => '123456789',
            'zone_id' => '1234',
        ]);
    }

    private function service(): BakongService
    {
        return $this->app->make(BakongService::class);
    }
}
