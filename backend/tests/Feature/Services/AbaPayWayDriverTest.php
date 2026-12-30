<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\PaymentMethod;
use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentUnavailableException;
use App\Exceptions\UnreadablePaymentException;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Services\Payment\BakongService;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use RuntimeException;
use Tests\Support\FakesPayWay;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * The questions to PayWay and the reading of its answers. Tests\Unit\PayWaySignatureTest checks the hashes.
 */
class AbaPayWayDriverTest extends TestCase
{
    use FakesPayWay, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePayWay();
        Queue::fake();
    }

    #[WithEnvironmentVariable('PAYWAY_BASE_URL', '')]
    public function test_the_settings_come_from_the_env_file(): void
    {
        $this->assertSame('payway', config('services.aba.driver'));
        $this->assertSame([
            'base_url' => 'https://checkout-sandbox.payway.com.kh',
            'merchant_id' => 'test-merchant',
            'api_key' => 'test-payway-key',
            'callback_url' => 'http://localhost/api/webhooks/payway',
            'success_url' => 'http://localhost/orders',
        ], config('services.payway'));
    }

    public function test_a_new_payment_is_sent_as_the_documentation_says(): void
    {
        $this->fakePayWay();
        // PayWay wants UTC, whatever the clock of the server shows.
        date_default_timezone_set('Asia/Phnom_Penh');

        $payment = $this->service()->generateQr($this->newOrder());

        $this->assertSame([self::ABA_KHQR, null, self::ABA_LINK], [$payment['qr_string'], $payment['qr_image_url'], $payment['deeplink_url']]);
        $this->assertSame('2030-01-01T12:03:00Z', $payment['expires_at']->toIso8601ZuluString());
        Http::assertSentCount(1);
        [$request] = $this->requestsTo('/purchase');
        $this->assertSame(['POST', self::PAYWAY_URL.'/purchase'], [$request->method(), $request->url()]);
        $this->assertTrue($request->isMultipart());
        $fields = $this->purchaseFields($request);
        $this->assertNotEmpty($fields['hash']);
        unset($fields['hash']);
        $this->assertSame([
            'req_time' => '20300101120000',
            'merchant_id' => 'test-merchant',
            'tran_id' => $payment['reference'],
            'amount' => '0.99',
            'type' => 'purchase',
            'payment_option' => 'abapay_khqr_deeplink',
            'return_url' => base64_encode('http://localhost/api/webhooks/payway'),
            'continue_success_url' => 'http://localhost/orders',
            'currency' => 'USD',
            'lifetime' => '30',
        ], $fields);
    }

    /**
     * PayWay takes at most 20 characters.
     */
    #[TestWith(['TKH-20300101-0001', '203001010001'])]
    #[TestWith(['TKH-20300101-12345', '2030010112345'])]
    #[TestWith(['TKH-20300101-123456', '0300101123456'])]
    #[TestWith(['TKH-GATEWAY-CHECK', '300101120000'])]
    public function test_every_payment_has_a_short_reference_of_its_own(string $orderNumber, string $digits): void
    {
        $this->fakePayWay();
        $references = [];

        foreach (range(1, 5) as $ignored) {
            $references[] = $reference = $this->service()->generateQr($this->newOrder(['order_number' => $orderNumber]))['reference'];
            $this->assertMatchesRegularExpression("/^{$digits}-[a-z0-9]{6}$/", $reference);
            $this->assertLessThanOrEqual(20, strlen($reference));
            // Another database has its own cache, and its order numbers start again.
            Cache::flush();
        }

        $this->assertCount(5, array_unique($references));
        $this->assertSame($references, array_map(fn (Request $request): string => $this->purchaseFields($request)['tran_id'], $this->requestsTo('/purchase')));
    }

    /**
     * PayWay refuses less than 3 minutes.
     */
    #[TestWith([1800, '30'])]
    #[TestWith([299, '4'])]
    #[TestWith([180, '3'])]
    #[TestWith([60, '3'])]
    public function test_the_payment_ends_with_the_order(int $seconds, string $lifetime): void
    {
        $this->fakePayWay();

        $this->service()->generateQr($this->newOrder(['expires_at' => now()->addSeconds($seconds)]));

        $this->assertSame($lifetime, $this->purchaseFields($this->requestsTo('/purchase')[0])['lifetime']);
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('successes')]
    public function test_every_form_of_a_success_is_read(array $answer): void
    {
        $this->fakePayWay(purchase: $answer);

        $this->assertSame(self::ABA_KHQR, $this->service()->generateQr($this->newOrder())['qr_string']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function successes(): array
    {
        return [
            'code "00"' => [['status' => ['code' => '00']]],
            'code "0"' => [['status' => ['code' => '0']]],
            'code 0' => [['status' => ['code' => 0]]],
            'qrString' => [['qr_string' => null, 'qrString' => self::ABA_KHQR]],
        ];
    }

    /**
     * The customer page makes a link of it.
     */
    #[TestWith(['abamobilebank://ababank.com?type=payway', true])]
    #[TestWith(['https://link.payway.com.kh/x', true])]
    #[TestWith(['http://link.payway.com.kh/x', false])]
    #[TestWith(['javascript:alert(1)', false])]
    #[TestWith(["java\nscript:alert(1)//https://", false])]
    #[TestWith([' https://link.payway.com.kh/x', false])]
    #[TestWith([['https://link.payway.com.kh/x'], false])]
    #[TestWith([null, false])]
    public function test_only_a_link_to_the_app_or_to_https_gets_through(mixed $link, bool $isSafe): void
    {
        $this->fakePayWay(purchase: ['abapay_deeplink' => $link]);

        $payment = $this->service()->generateQr($this->newOrder());

        $this->assertSame($isSafe ? $link : null, $payment['deeplink_url']);
        $this->assertSame(self::ABA_KHQR, $payment['qr_string']);
    }

    #[DataProvider('unusableQrs')]
    public function test_a_qr_that_does_not_ask_for_the_price_of_the_order_is_refused(mixed $qr, string $error): void
    {
        $this->fakePayWay(purchase: ['qr_string' => $qr]);

        $this->assertRefused(AdminAlert::PaymentGatewayDown, $error);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function unusableQrs(): array
    {
        return [
            '3 cents' => [self::ABA_KHQR_OF_3_CENTS, 'asks for 0.03 USD instead of 0.99 USD'],
            '0.99 riel' => ['00020101021230380012shop_kh@devb01061234560208Dev Bank52045999530311654040.995802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-00019934001318934992000000113189349938000063040C16', 'asks for 0.99 KHR instead of 0.99 USD'],
            'the end is missing' => [substr(self::ABA_KHQR, 0, -10), 'is not a KHQR'],
            'the amount is changed' => [str_replace('0.99', '0.01', self::ABA_KHQR), 'is not a KHQR'],
            'no QR' => [null, 'is not a KHQR'],
        ];
    }

    public function test_two_orders_never_share_a_qr(): void
    {
        $this->fakePayWay();
        $this->service()->generateQr($this->newOrder());

        $this->assertRefused(AdminAlert::PaymentGatewayDown, 'the QR of another order');
    }

    public function test_a_qr_that_has_already_expired_is_refused(): void
    {
        $this->fakePayWay();
        $this->travelTo('2030-01-01 12:03:01');

        $this->assertRefused(AdminAlert::PaymentGatewayDown, 'Check the clock');
    }

    /**
     * A new payment is never sent again: PayWay could have the first one.
     */
    #[DataProvider('refusals')]
    public function test_a_problem_with_a_new_payment_reaches_the_admin(PromiseInterface|callable $answer, AdminAlert $alert, string $error): void
    {
        Http::fake([self::PAYWAY_URL.'/purchase' => $answer]);

        $this->assertRefused($alert, $error);
        Http::assertSentCount(1);
    }

    /**
     * @return array<string, array{PromiseInterface|callable, AdminAlert, string}>
     */
    public static function refusals(): array
    {
        $say = fn (int|string|null $code, string $message = 'Sorry', int $status = 200): PromiseInterface => Factory::response(['status' => ['code' => $code, 'message' => $message]], $status);

        return [
            'wrong hash' => [$say(1, 'Wrong hash'), AdminAlert::PaymentAccessDenied, 'Wrong hash (code 1)'],
            'wrong hash, as a text' => [$say('01', 'Wrong hash'), AdminAlert::PaymentAccessDenied, 'Wrong hash (code 1)'],
            'our domain is not in the whitelist' => [$say(6), AdminAlert::PaymentAccessDenied, '(code 6)'],
            'ABA Pay is not enabled' => [$say(23), AdminAlert::PaymentAccessDenied, '(code 23)'],
            'wrong merchant' => [$say(26), AdminAlert::PaymentAccessDenied, '(code 26)'],
            'the return URL is not in the whitelist' => [$say(81, status: 403), AdminAlert::PaymentAccessDenied, 'status 403: Sorry (code 81)'],
            'code 401' => [$say(401), AdminAlert::PaymentAccessDenied, '(code 401)'],
            'status 401' => [Factory::response('', 401), AdminAlert::PaymentAccessDenied, 'status 401'],
            'the reference is used' => [$say(4, 'Duplicated transaction ID'), AdminAlert::PaymentGatewayDown, 'created no QR: Duplicated transaction ID (code 4)'],
            'internal error' => [$say(11), AdminAlert::PaymentGatewayDown, 'cannot answer now: Sorry (code 11)'],
            'code 429' => [$say(429), AdminAlert::PaymentGatewayDown, 'cannot answer now: Sorry (code 429)'],
            'maintenance' => [$say(503), AdminAlert::PaymentGatewayDown, 'cannot answer now: Sorry (code 503)'],
            'status 429' => [Factory::response('', 429), AdminAlert::PaymentGatewayDown, 'status 429'],
            'status 502' => [Factory::response('<html></html>', 502), AdminAlert::PaymentGatewayDown, 'status 502'],
            'the payment page as HTML' => [Factory::response('<!DOCTYPE html><html></html>'), AdminAlert::PaymentGatewayDown, 'not with JSON'],
            'no code' => [Factory::response(['qr_string' => self::ABA_KHQR]), AdminAlert::PaymentGatewayDown, 'no message (code none)'],
            'an empty code' => [$say(null), AdminAlert::PaymentGatewayDown, '(code none)'],
            'no connection' => [Factory::failedConnection('cURL error 28: Operation timed out'), AdminAlert::PaymentGatewayDown, 'could not be reached. cURL error 28'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('payments')]
    public function test_a_payment_is_read_from_the_answer(array $data, string $amount, string $currency): void
    {
        $this->fakePayWay($this->payWayPayment('APPROVED', $data));

        $result = $this->service()->verifyTransaction($this->openOrder());

        $this->assertSame([true, $amount, $currency, '202501010001-abc123', false], [
            $result['found'], $result['amount'], $result['currency'], $result['transaction_hash'], $result['raw']['sandbox'],
        ]);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::PAYWAY_URL.'/check-transaction-2'
            && $request->isJson()
            && array_keys($request->data()) === ['req_time', 'merchant_id', 'tran_id', 'hash']
            && $request['tran_id'] === '202501010001-abc123');
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function payments(): array
    {
        return [
            'dollars' => [[], '0.99', 'USD'],
            'riel' => [['payment_amount' => 4000, 'payment_currency' => 'KHR'], '4000', 'KHR'],
            'an amount as text' => [['payment_amount' => '0.99'], '0.99', 'USD'],
            'code 0 without a status' => [['payment_status' => null], '0.99', 'USD'],
            'code "0" without a status' => [['payment_status' => null, 'payment_status_code' => '0'], '0.99', 'USD'],
        ];
    }

    #[DataProvider('unpaidAnswers')]
    public function test_no_money_received_means_not_found(PromiseInterface $answer): void
    {
        $this->fakePayWay($answer);

        $this->assertFalse($this->service()->verifyTransaction($this->openOrder())['found']);

        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, array{PromiseInterface}>
     */
    public static function unpaidAnswers(): array
    {
        $say = fn (?string $status, int $code): PromiseInterface => Factory::response(['status' => ['code' => '00'], 'data' => [
            'payment_status' => $status, 'payment_status_code' => $code, 'payment_amount' => 0, 'payment_currency' => '',
        ]]);

        return [
            'pending' => [$say('PENDING', 2)],
            'declined' => [$say('DECLINED', 3)],
            'cancelled' => [$say('CANCELLED', 7)],
            'code 2 without a status' => [$say(null, 2)],
            'code 3 without a status' => [$say(null, 3)],
            'code 7 without a status' => [$say(null, 7)],
            // The status counts, whatever the code says.
            'pending with the code of a payment' => [$say('PENDING', 0)],
            'not found' => [Factory::response(['status' => ['code' => 6, 'message' => 'tran_id not found']])],
            'not found, as a text' => [Factory::response(['status' => ['code' => '6', 'message' => 'tran_id not found']])],
        ];
    }

    /**
     * The customer may have paid, so an admin has to look at the order.
     *
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_never_counts_as_paid_or_unpaid(array $answer, string $error): void
    {
        $this->fakePayWay(Http::response($answer));

        try {
            $this->service()->verifyTransaction($this->openOrder());
            $this->fail('An exception was expected.');
        } catch (UnreadablePaymentException $e) {
            $this->assertStringContainsString($error, $e->getMessage());
        }

        Http::assertSentCount(1);
        $alert = Queue::pushed(NotifyAdminJob::class)->sole();
        $this->assertSame(
            [AdminAlert::UnreadablePayment, ['order_number' => 'TKH-20300101-12345', 'error' => $e->getMessage()]],
            [$alert->alert, $alert->details],
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function unclearAnswers(): array
    {
        $say = fn (array $data): array => ['status' => ['code' => '00'], 'data' => [
            'payment_status_code' => 0, 'payment_status' => 'APPROVED', 'payment_amount' => 0.99, 'payment_currency' => 'USD', ...$data,
        ]];

        return [
            // It has the code of a payment, but the bank only holds the money.
            'pre-auth' => [$say(['payment_status' => 'PRE-AUTH']), '"PRE-AUTH"'],
            'refunded' => [$say(['payment_status' => 'REFUNDED', 'payment_status_code' => 4]), '"REFUNDED"'],
            'refunded, only the code' => [$say(['payment_status' => null, 'payment_status_code' => 4]), '"REFUNDED"'],
            'no status and no code' => [$say(['payment_status' => null, 'payment_status_code' => null]), '"no status"'],
            'no status and the code false' => [$say(['payment_status' => null, 'payment_status_code' => false]), '"no status"'],
            'no status and an empty code' => [$say(['payment_status' => null, 'payment_status_code' => '']), '"payment_status_code "'],
            'an empty status' => [$say(['payment_status' => '']), '""'],
            'a status that is a list' => [$say(['payment_status' => ['APPROVED']]), '"no status"'],
            'a new status' => [$say(['payment_status' => 'ON HOLD']), '"ON HOLD"'],
            'a new code' => [$say(['payment_status' => null, 'payment_status_code' => 9]), '"payment_status_code 9"'],
            'no amount' => [$say(['payment_amount' => null]), 'amount null "USD"'],
            'nothing paid' => [$say(['payment_amount' => 0]), 'amount 0 "USD"'],
            'no currency' => [$say(['payment_currency' => null]), 'amount 0.99 null'],
            'an unknown currency' => [$say(['payment_currency' => '840']), 'amount 0.99 "840"'],
            'no data' => [['status' => ['code' => '00']], '"no status"'],
            'data without a success' => [[...$say([]), 'status' => []], '"no message (code none)"'],
            'an unknown error' => [['status' => ['code' => 99, 'message' => 'On hold']], '"On hold (code 99)"'],
        ];
    }

    /**
     * @param  class-string<RuntimeException>  $exception
     */
    #[DataProvider('problemsOfTheGateway')]
    public function test_a_problem_with_a_check_reaches_the_admin(PromiseInterface|callable $answer, string $exception, AdminAlert $alert, int $tries = 1): void
    {
        $this->fakePayWay($answer);

        try {
            $this->service()->verifyTransaction($this->openOrder());
            $this->fail('An exception was expected.');
        } catch (RuntimeException $e) {
            $this->assertSame($exception, $e::class);
        }

        Http::assertSentCount($tries);
        $this->assertSame(
            [[$alert, ['gateway' => 'payway', 'error' => $e->getMessage()]]],
            Queue::pushed(NotifyAdminJob::class)->map(fn (NotifyAdminJob $job): array => [$job->alert, $job->details])->all(),
        );
    }

    /**
     * @return array<string, array{0: PromiseInterface|callable, 1: class-string<RuntimeException>, 2: AdminAlert, 3?: int}>
     */
    public static function problemsOfTheGateway(): array
    {
        $say = fn (int|string $code): PromiseInterface => Factory::response(['status' => ['code' => $code, 'message' => 'Sorry']]);

        return [
            'wrong hash' => [$say(5), PaymentAccessDeniedException::class, AdminAlert::PaymentAccessDenied],
            'wrong merchant' => [$say('8'), PaymentAccessDeniedException::class, AdminAlert::PaymentAccessDenied],
            'code 401' => [$say(401), PaymentAccessDeniedException::class, AdminAlert::PaymentAccessDenied],
            'status 401' => [Factory::response('', 401), PaymentAccessDeniedException::class, AdminAlert::PaymentAccessDenied],
            'internal error' => [$say(11), PaymentGatewayException::class, AdminAlert::PaymentGatewayDown],
            'too many requests' => [$say(429), PaymentGatewayException::class, AdminAlert::PaymentGatewayDown],
            'status 429' => [Factory::response('', 429), PaymentGatewayException::class, AdminAlert::PaymentGatewayDown],
            'page instead of JSON' => [Factory::response('<html></html>'), PaymentGatewayException::class, AdminAlert::PaymentGatewayDown],
            'server error' => [Factory::response('', 502), PaymentGatewayException::class, AdminAlert::PaymentGatewayDown, 3],
        ];
    }

    #[DataProvider('triesOfACheck')]
    public function test_a_timeout_is_tried_again_only_while_no_customer_waits(bool $isCustomerWaiting, int $expected): void
    {
        $tries = 0;
        $this->fakePayWay($this->timeout($tries));

        try {
            $this->service()->verifyTransaction($this->openOrder(), $isCustomerWaiting);
            $this->fail('An exception was expected.');
        } catch (PaymentGatewayException) {
            $this->assertSame($expected, $tries);
        }
        // One short try can fail without a real problem.
        Queue::assertPushed(NotifyAdminJob::class, $isCustomerWaiting ? 0 : 1);
    }

    /**
     * @return array<string, array{bool, int}>
     */
    public static function triesOfACheck(): array
    {
        return ['background' => [false, 3], 'customer' => [true, 1]];
    }

    /**
     * Customers must not be able to choose a method that always fails.
     *
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('missingSettings')]
    public function test_aba_pay_is_off_without_its_settings(array $settings, string $error): void
    {
        Http::fake();
        $this->assertTrue($this->service()->isAvailable(PaymentMethod::AbaKhqr));

        config($settings);

        $this->assertFalse($this->service()->isAvailable(PaymentMethod::AbaKhqr));
        $this->assertTrue($this->service()->isAvailable(PaymentMethod::BakongKhqr));
        $this->assertRefused(AdminAlert::PaymentGatewayDown, $error);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function missingSettings(): array
    {
        return [
            'turned off' => [['services.aba.driver' => ''], 'ABA_DRIVER is not payway'],
            'no merchant' => [['services.payway.merchant_id' => ''], 'PAYWAY_MERCHANT_ID is not set'],
            'no key' => [['services.payway.api_key' => null], 'PAYWAY_API_KEY is not set'],
            'no callback' => [['services.payway.callback_url' => ''], 'PAYWAY_CALLBACK_URL is not set'],
        ];
    }

    #[TestWith(['https://checkout-sandbox.payway.com.kh', false])]
    #[TestWith(['https://Checkout-SANDBOX.payway.com.kh', false])]
    #[TestWith(['https://checkout.payway.com.kh', true])]
    public function test_production_never_takes_payments_in_the_sandbox(string $url, bool $isAvailable): void
    {
        Http::fake();
        config(['services.payway.base_url' => $url]);
        $this->assertTrue($this->service()->isAvailable(PaymentMethod::AbaKhqr));

        $this->app->detectEnvironment(fn (): string => 'production');

        $this->assertSame($isAvailable, $this->service()->isAvailable(PaymentMethod::AbaKhqr));

        if (! $isAvailable) {
            $this->assertRefused(AdminAlert::PaymentGatewayDown, 'is the sandbox');
            Http::assertNothingSent();
        }
    }

    /**
     * PayWay knows nothing about a Bakong KHQR.
     */
    public function test_payway_is_not_a_value_of_bakong_driver(): void
    {
        Http::fake();
        config(['services.bakong.driver' => 'payway']);

        $this->expectException(PaymentUnavailableException::class);

        try {
            $this->service()->generateQr($this->newOrder(['payment_method' => 'bakong']));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_the_key_is_never_logged_and_not_sent_to_the_admin(): void
    {
        $logs = $this->recordLogs();
        $errors = [];
        $try = function (Closure $call) use (&$errors): void {
            try {
                $call();
                $this->fail('An exception was expected.');
            } catch (RuntimeException $e) {
                report($e);

                for (; $e !== null; $e = $e->getPrevious()) {
                    $errors[] = (string) $e;
                }
            }
        };
        $timeout = fn (Request $request) => throw new ConnectionException("Operation timed out for {$request->url()} with test-payway-key");
        Http::fake([
            self::PAYWAY_URL.'/purchase' => Http::sequence()
                ->pushResponse($this->payWayError(1, 'Wrong hash with test-payway-key'))
                ->pushResponse($this->payWayError(4, 'Duplicated for test-payway-key'))
                ->pushResponse($timeout),
            self::PAYWAY_URL.'/check-transaction-2' => Http::sequence()
                ->pushResponse($this->payWayError(5, 'Invalid hash with test-payway-key'))
                ->pushResponse($this->payWayError(99, 'On hold for test-payway-key'))
                ->pushResponse($timeout),
        ]);

        foreach (range(1, 3) as $ignored) {
            $try(fn () => $this->service()->generateQr($this->newOrder()));
            $this->travel(2)->hours();
        }
        foreach ([false, false, true] as $isCustomerWaiting) {
            $try(fn () => $this->service()->verifyTransaction($this->openOrder(), $isCustomerWaiting));
        }

        $alerts = Queue::pushed(NotifyAdminJob::class);
        $this->assertCount(5, $alerts);
        $this->assertGreaterThanOrEqual(6, count($errors));
        $text = implode("\n", [...(array) $logs, ...$errors]).json_encode($alerts->pluck('details'), JSON_UNESCAPED_SLASHES);
        foreach (['Wrong hash with ***', 'Duplicated for ***', 'Invalid hash with ***', 'On hold for ***', 'purchase with ***', 'check-transaction-2 with ***'] as $message) {
            $this->assertStringContainsString($message, $text);
        }
        $this->assertStringNotContainsString('test-payway-key', $text);
    }

    private function assertRefused(AdminAlert $alert, string $error): void
    {
        try {
            $this->service()->generateQr($this->newOrder());
            $this->fail('An exception was expected.');
        } catch (PaymentUnavailableException $e) {
            $this->assertStringContainsString($error, $e->getPrevious()->getMessage());
        }

        $this->assertSame(
            [[$alert, ['gateway' => 'payway', 'error' => $e->getPrevious()->getMessage()]]],
            Queue::pushed(NotifyAdminJob::class)->map(fn (NotifyAdminJob $job): array => [$job->alert, $job->details])->all(),
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function newOrder(array $attributes = []): Order
    {
        return new Order([
            'order_number' => 'TKH-20300101-12345',
            'payment_method' => 'aba_khqr',
            'amount_usd' => '0.99',
            'amount_khr' => 4000,
            'expires_at' => now()->addMinutes(30),
            ...$attributes,
        ]);
    }

    private function openOrder(): Order
    {
        return $this->newOrder(['payment_ref' => '202501010001-abc123', 'qr_string' => self::ABA_KHQR]);
    }

    private function timeout(int &$tries): Closure
    {
        return function () use (&$tries): never {
            $tries++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        };
    }

    private function service(): BakongService
    {
        return $this->app->make(BakongService::class);
    }
}
