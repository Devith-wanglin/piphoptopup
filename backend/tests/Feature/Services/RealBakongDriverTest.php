<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentUnavailableException;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\Payment\BakongService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CreatesOrders;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class RealBakongDriverTest extends TestCase
{
    use CreatesOrders, RunsLiveCode;
    use RefreshDatabase;

    private const string CHECK_URL = 'https://bakong.test/v1/check_transaction_by_md5';

    private const array PAID = [
        'responseCode' => 0,
        'responseMessage' => 'Getting transaction successfully.',
        'errorCode' => null,
        'data' => [
            'hash' => 'e40a0001',
            'fromAccountId' => 'customer@cmcb',
            'toAccountId' => 'shop_kh@devb',
            'currency' => 'KHR',
            'amount' => 4000.0,
            'description' => '',
            'createdDateMs' => 1605774370608.0,
            'acknowledgedDateMs' => 1605774422421.0,
        ],
    ];

    private const array NOT_FOUND = [
        'data' => null,
        'errorCode' => 1,
        'responseCode' => 1,
        'responseMessage' => 'Transaction could not be found. Please check and try again.',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.bakong.driver' => 'real',
            'services.bakong.api_url' => 'https://bakong.test',
            'services.bakong.token' => 'secret-token',
            'services.bakong.account_id' => 'shop_kh@devb',
            'services.bakong.merchant_name' => 'TopUp Shop',
            'services.bakong.merchant_city' => 'Phnom Penh',
        ]);
        Http::preventStrayRequests();
        Sleep::fake();
    }

    public function test_an_order_gets_a_khqr_without_a_request_to_the_gateway(): void
    {
        $this->travelTo('2030-01-01 12:00:00');
        Http::fake();
        $order = new Order(['order_number' => 'TKH-20300101-0001', 'amount_khr' => 4000, 'expires_at' => now()->addMinutes(30)]);

        $payment = $this->service()->generateQr($order);

        $this->assertSame(
            '00020101021229160012shop_kh@devb520459995303116540440005802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-00019934001318934992000000113189350100000063049BB8',
            $payment['qr_string'],
        );
        $this->assertNull($payment['qr_image_url']);
        $this->assertSame('TKH-20300101-0001', $payment['reference']);
        $this->assertTrue($order->expires_at->equalTo($payment['expires_at']));
        Http::assertNothingSent();
    }

    /**
     * Without the token, customers could pay and nobody would find the payment.
     */
    #[DataProvider('requiredSettings')]
    public function test_no_qr_is_given_out_while_a_setting_is_missing(string $setting): void
    {
        config(["services.bakong.{$setting}" => null]);
        $this->expectException(PaymentUnavailableException::class);

        $this->service()->generateQr(new Order([
            'order_number' => 'TKH-20300101-0001', 'amount_khr' => 4000, 'expires_at' => now()->addMinutes(30),
        ]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requiredSettings(): array
    {
        return ['token' => ['token'], 'account' => ['account_id'], 'merchant name' => ['merchant_name']];
    }

    public function test_a_payment_is_read_from_the_answer(): void
    {
        Http::fake([self::CHECK_URL => Http::response(self::PAID)]);

        $result = $this->service()->verifyTransaction(new Order(['qr_string' => 'qr']));

        $this->assertSame([
            'found' => true,
            'external_ref' => null,
            'amount' => '4000',
            'currency' => 'KHR',
            'transaction_hash' => 'e40a0001',
        ], array_diff_key($result, ['paid_at' => null, 'raw' => null]));
        $this->assertSame('2020-11-19T08:26:10Z', $result['paid_at']->toIso8601ZuluString());
        $this->assertSame('customer@cmcb', $result['raw']['fromAccountId']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer secret-token')
            && $request->data() === ['md5' => md5('qr')]);
    }

    #[DataProvider('unpaidAnswers')]
    public function test_no_money_received_means_not_found(int $errorCode, string $message): void
    {
        Http::fake([self::CHECK_URL => Http::response([...self::NOT_FOUND, 'errorCode' => $errorCode, 'responseMessage' => $message])]);

        $result = $this->service()->verifyTransaction(new Order(['qr_string' => 'qr']));

        $this->assertFalse($result['found']);
        $this->assertNull($result['transaction_hash']);
        Http::assertSentCount(1);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function unpaidAnswers(): array
    {
        return [
            'not paid yet' => [1, 'Transaction could not be found. Please check and try again.'],
            'payment failed' => [3, 'Transaction failed.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('rejections')]
    public function test_a_rejected_token_is_not_tried_again_and_not_shown(int $status, array $body): void
    {
        Http::fake([self::CHECK_URL => Http::response($body, $status)]);
        Log::spy();

        try {
            $this->service()->verifyTransaction(new Order(['qr_string' => 'qr']));
            $this->fail('An exception was expected.');
        } catch (PaymentAccessDeniedException $e) {
            $this->assertStringNotContainsString('secret-token', (string) $e);
        }

        Http::assertSentCount(1);
        Log::shouldHaveReceived('critical')->once()->withArgs(
            fn (string $message, array $context): bool => ! str_contains(json_encode($context), 'secret-token'),
        );
    }

    /**
     * @return array<string, array{int, array<string, mixed>}>
     */
    public static function rejections(): array
    {
        return [
            'status 401' => [401, ['responseCode' => 1, 'errorCode' => 6, 'responseMessage' => 'Unauthorized.', 'data' => null]],
            'status 200 with the error code' => [200, ['responseCode' => 1, 'errorCode' => 6, 'responseMessage' => 'Unauthorized.', 'data' => null]],
            'server address is blocked' => [403, []],
        ];
    }

    public function test_a_timeout_is_tried_three_times(): void
    {
        $tries = 0;
        Http::fake(function () use (&$tries): never {
            $tries++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        try {
            $this->service()->verifyTransaction(new Order(['qr_string' => 'qr']));
            $this->fail('An exception was expected.');
        } catch (PaymentGatewayException) {
            $this->assertSame(3, $tries);
        }
    }

    public function test_a_short_server_error_is_survived(): void
    {
        Http::fake([self::CHECK_URL => Http::sequence()->push('', 502)->push(self::PAID)]);

        $this->assertTrue($this->service()->verifyTransaction(new Order(['qr_string' => 'qr']))['found']);
    }

    /**
     * @param  array<string, mixed>|string  $body
     * @param  class-string<RuntimeException>  $exception
     */
    #[DataProvider('unusableAnswers')]
    public function test_an_unclear_answer_never_counts_as_unpaid(int $status, array|string $body, string $exception): void
    {
        Http::fake([self::CHECK_URL => Http::response($body, $status)]);
        $this->expectException($exception);

        $this->service()->verifyTransaction(new Order(['qr_string' => 'qr']));
    }

    /**
     * @return array<string, array{int, array<string, mixed>|string, class-string<RuntimeException>}>
     */
    public static function unusableAnswers(): array
    {
        return [
            'server error' => [500, '', PaymentGatewayException::class],
            'too many requests' => [429, [], PaymentGatewayException::class],
            'page instead of JSON' => [200, '<html></html>', RuntimeException::class],
            'static QR' => [200, [...self::NOT_FOUND, 'errorCode' => 2], RuntimeException::class],
            'success without data' => [200, [...self::PAID, 'data' => null], RuntimeException::class],
            'success without a hash' => [200, [...self::PAID, 'data' => ['amount' => 1, 'currency' => 'USD']], RuntimeException::class],
        ];
    }

    public function test_polling_confirms_an_order_with_the_md5_of_its_qr(): void
    {
        $this->seed(DatabaseSeeder::class);
        Queue::fake();
        $paid = $this->pendingOrder('qr-paid');
        $unpaid = $this->pendingOrder('qr-unpaid');
        Http::fake(fn (Request $request) => Http::response($request['md5'] === md5('qr-paid') ? self::PAID : self::NOT_FOUND));

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 2, confirmed: 1, errors: 0')->assertSuccessful();

        $this->assertSame(OrderStatus::Paid, $paid->fresh()->status);
        $this->assertSame(OrderStatus::PendingPayment, $unpaid->fresh()->status);
        $this->assertSame('4000.00', Transaction::sole()->amount);
        $this->assertSame('e40a0001', Transaction::sole()->raw_payload['transaction_hash']);
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    public function test_polling_stops_after_a_rejection_and_alerts_the_admin_once_per_hour(): void
    {
        $this->seed(DatabaseSeeder::class);
        Queue::fake();
        $order = $this->pendingOrder('qr-1');
        $this->pendingOrder('qr-2');
        Http::fake([self::CHECK_URL => Http::response(['errorCode' => 6], 401)]);

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 1')->assertSuccessful();
        $this->artisan('payments:poll-pending')->assertSuccessful();

        Http::assertSentCount(2);
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::PaymentAccessDenied);

        $this->travel(61)->minutes();
        $this->pendingOrder('qr-3');
        $this->artisan('payments:poll-pending')->assertSuccessful();
        Queue::assertPushed(NotifyAdminJob::class, 2);
    }

    /**
     * On 25 December 2026, Bakong answered every question with 503 while customers could still pay.
     */
    #[DataProvider('paymentsDuringAnOutage')]
    public function test_a_payment_is_still_found_after_an_outage_of_the_gateway(int $paidAfterMinutes, OrderStatus $status, ?string $reason): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-25 15:00:00');
        Queue::fake();
        $order = $this->pendingOrder('qr-1');
        $payment = [...self::PAID, 'data' => [...self::PAID['data'], 'createdDateMs' => now()->addMinutes($paidAfterMinutes)->getTimestampMs()]];
        $isDown = true;
        Http::fake(function () use (&$isDown, $payment) {
            return $isDown ? Http::response(['responseCode' => 1, 'errorCode' => 20, 'data' => null], 503) : Http::response($payment);
        });

        $this->travel(5)->hours();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 1');
        $this->assertSame('payment_expired', $order->fresh()->failure_reason);

        $isDown = false;
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 0, confirmed: 0, errors: 0');

        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame($reason, $order->fresh()->failure_reason);
        $this->assertDatabaseCount('transactions', 1);
        Queue::assertPushed(FulfillOrderJob::class, $status === OrderStatus::Paid ? 1 : 0);
    }

    /**
     * @return array<string, array{int, OrderStatus, string|null}>
     */
    public static function paymentsDuringAnOutage(): array
    {
        return [
            'paid in time' => [30, OrderStatus::Paid, null],
            'paid after the expiry' => [31, OrderStatus::ManualReview, 'late_payment'],
        ];
    }

    public function test_one_order_that_always_fails_does_not_block_the_others(): void
    {
        $this->seed(DatabaseSeeder::class);
        Queue::fake();
        $this->pendingOrder('qr-broken');
        $paid = $this->pendingOrder('qr-paid');
        Http::fake(fn (Request $request) => $request['md5'] === md5('qr-broken') ? Http::response('', 500) : Http::response(self::PAID));

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 1');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0');

        $this->assertSame(OrderStatus::Paid, $paid->fresh()->status);
    }

    public function test_an_unpaid_order_is_checked_for_fifteen_more_minutes_after_an_outage(): void
    {
        $this->seed(DatabaseSeeder::class);
        $order = $this->pendingOrder('qr-1');
        Http::fake([self::CHECK_URL => Http::response(self::NOT_FOUND)]);
        $this->travel(5)->hours();

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');
        $firstAnswer = $order->fresh()->unpaid_confirmed_at;
        $this->travel(14)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 0, errors: 0');
        $this->assertTrue($firstAnswer->equalTo($order->fresh()->unpaid_confirmed_at));
        $this->travel(1)->minutes();
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 0, confirmed: 0, errors: 0');
    }

    public function test_the_status_of_an_order_finds_its_payment_without_a_scheduler(): void
    {
        $this->seed(DatabaseSeeder::class);
        Queue::fake();
        $order = $this->pendingOrder('qr-1');
        Http::fake([self::CHECK_URL => Http::sequence()->push(self::NOT_FOUND)->push(self::PAID)]);

        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'pending_payment');
        // Bakong is asked at most every 5 seconds, no matter how often the page asks us.
        $this->travel(4)->seconds();
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'pending_payment');
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'paid');
        $this->travel(6)->seconds();
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'paid');
        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 0, confirmed: 0, errors: 0');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->data() === ['md5' => md5('qr-1')]);
        $this->assertDatabaseCount('transactions', 1);
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    public function test_a_gateway_that_is_down_never_breaks_or_delays_the_status_of_an_order(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$first, $second] = [$this->pendingOrder('qr-1'), $this->pendingOrder('qr-2')];
        $tries = 0;
        Http::fake(function () use (&$tries): never {
            $tries++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->getJson("/api/orders/t/{$first->public_token}")->assertOk()->assertJsonPath('data.status', 'pending_payment');
        $this->getJson("/api/orders/t/{$second->public_token}")->assertOk()->assertJsonPath('data.status', 'pending_payment');
        $this->assertSame(1, $tries);

        $this->travel(31)->seconds();
        $this->getJson("/api/orders/t/{$second->public_token}")->assertOk();
        $this->assertSame(2, $tries);
    }

    /**
     * Order numbers can be guessed, so nobody may use them to send requests to the bank.
     */
    public function test_an_order_number_does_not_ask_the_gateway(): void
    {
        $this->seed(DatabaseSeeder::class);
        Http::fake();

        $this->getJson("/api/orders/{$this->pendingOrder('qr-1')->order_number}")->assertStatus(404);
        $this->getJson("/api/orders/t/{$this->pendingOrder('qr-2')->order_number}")->assertStatus(404);

        Http::assertNothingSent();
    }

    public function test_the_gateway_check_command_reports_a_working_token(): void
    {
        Http::fake([self::CHECK_URL => Http::response(self::NOT_FOUND)]);

        $this->artisan('payments:check-gateway')
            ->expectsOutputToContain('OK: driver real')
            ->expectsOutputToContain('"not paid"')
            ->assertSuccessful();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_the_gateway_check_command_fails_with_a_rejected_token(): void
    {
        Http::fake([self::CHECK_URL => Http::response(['errorCode' => 6], 401)]);

        $this->artisan('payments:check-gateway')
            ->expectsOutputToContain('Bakong rejected the token')
            ->assertFailed();
    }

    private function pendingOrder(string $qrString): Order
    {
        return $this->createOrder(['qr_string' => $qrString, 'expires_at' => now()->addMinutes(30)]);
    }

    private function service(): BakongService
    {
        return $this->app->make(BakongService::class);
    }
}
