<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderNotification;
use App\Enums\OrderStatus;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Orders\FulfillmentService;
use App\Services\Suppliers\LimbloxSupplierDriver;
use Closure;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\Support\RunsTwoWorkers;
use Tests\TestCase;

/**
 * The answers have the shape of https://limblox.com/api (OpenAPI 1.0, read 27 December 2026). Every order in these
 * tests is faked: Limblox spends real money from the balance.
 */
class LimbloxSupplierDriverTest extends TestCase
{
    use CreatesRobloxOrders, FakesLimblox, FakesTopix, RefreshDatabase, RunsDeliveries, RunsTwoWorkers;

    private const string SMART_ORDER = '/orders/smart';

    private const string ORDER = '/orders/'.self::LIMBLOX_ORDER_ID;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        $this->package = $this->topixPackage('robux_viaid:100', '0.83');
    }

    public function test_a_paid_order_is_bought_by_instant_transfer_with_one_key(): void
    {
        $this->fakeLimblox();
        $order = $this->paidOrder();

        $this->assertSame(60, $this->deliver($order));

        $posts = $this->requestsTo(self::SMART_ORDER);
        $this->assertCount(1, $posts);
        $request = $posts[0];
        $this->assertSame([
            'robloxUserId' => '156',
            'robux' => 100,
            'maxRatePer1k' => 8.3,
            'allowedRoutes' => ['instant'],
            'externalId' => $order->order_number,
        ], $request->data());
        $key = $request->header('Idempotency-Key')[0];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $key);
        $this->assertSame($key, $order->fulfillment_request_ref);
        $this->assertCount(1, $this->requestsTo(self::ORDER));

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(
            ['limblox', self::LIMBLOX_ORDER_ID, self::LIMBLOX_REFERENCE],
            [$order->fulfillment_supplier, $order->fulfillment_ref, $order->supplier_ref],
        );
        $attempt = $order->fulfillmentAttempts()->sole();
        $this->assertSame([FulfillmentAttemptStatus::Success, '0.58'], [$attempt->status, $attempt->cost_usd]);

        $message = $this->messageOf(Bus::dispatched(SendOrderTelegramNotificationJob::class)->sole());
        $this->assertSame(['✅ [TopUpKH] DELIVERED', 'limblox', self::LIMBLOX_ORDER_ID], [$message[0], $message['Supplier'], $message['Supplier ref']]);
    }

    public function test_the_key_is_saved_before_limblox_gets_the_order(): void
    {
        $order = $this->paidOrder();
        $this->fakeLimblox([self::SMART_ORDER => function (Request $request) use ($order): PromiseInterface {
            $saved = $order->fresh();
            $this->assertSame('limblox', $saved->fulfillment_supplier);
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $saved->fulfillment_request_ref);
            $this->assertSame($saved->fulfillment_request_ref, $request->header('Idempotency-Key')[0]);

            return $this->limbloxAccepted();
        }]);

        $this->deliver($order);

        $this->assertSame(['limblox', self::LIMBLOX_ORDER_ID], [$order->fulfillment_supplier, $order->fulfillment_ref]);
    }

    public function test_after_a_timeout_the_same_key_and_body_are_sent_again(): void
    {
        $this->fakeLimblox([self::SMART_ORDER => Http::sequence([
            Factory::failedConnection('cURL error 28: Operation timed out'),
            $this->limbloxAccepted(code: 200),
        ])]);
        $order = $this->paidOrder();

        $this->deliver($order);

        [$first, $second] = $this->requestsTo(self::SMART_ORDER);
        $this->assertCount(2, $this->requestsTo(self::SMART_ORDER));
        $this->assertSame($first->data(), $second->data());
        $this->assertSame($first->header('Idempotency-Key'), $second->header('Idempotency-Key'));
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(self::LIMBLOX_REFERENCE, $order->supplier_ref);
    }

    #[DataProvider('unclearAnswers')]
    public function test_without_a_clear_answer_the_order_waits_for_an_admin(PromiseInterface|callable $answer): void
    {
        $this->fakeLimblox([self::SMART_ORDER => $answer]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $posts = $this->requestsTo(self::SMART_ORDER);
        $this->assertCount(3, $posts);
        $this->assertSame($posts[0]->data(), $posts[1]->data());
        $this->assertSame($posts[1]->data(), $posts[2]->data());
        $this->assertSame($posts[0]->header('Idempotency-Key'), $posts[2]->header('Idempotency-Key'));
        $this->assertManualReview($order, 'delivery_unclear', 'limblox');
        $this->assertNull($order->fulfillment_ref);
        // Without the number of the order, there is nothing to ask about.
        $this->assertSame([], Http::recorded(fn (Request $request): bool => $request->method() === 'GET')->all());
        $this->assertSame(
            [FulfillmentAttemptStatus::Failed, FulfillmentAttemptStatus::Failed, FulfillmentAttemptStatus::Failed],
            $order->fulfillmentAttempts()->orderBy('id')->pluck('status')->all(),
        );
    }

    /**
     * @return array<string, array{PromiseInterface}>
     */
    public static function unclearAnswers(): array
    {
        return [
            'timeout' => [Factory::failedConnection('cURL error 28: Operation timed out')],
            '500 DatabaseTransactionFailure' => [Factory::response(['_tag' => 'DatabaseTransactionFailure', 'retryable' => false], 500)],
            '503 ExternalDependencyUnavailable' => [Factory::response(['_tag' => 'ExternalDependencyUnavailable', 'retryable' => true], 503)],
            '408 with a tag' => [Factory::response(['_tag' => 'UnexpectedFailure', 'retryable' => true], 408)],
            '425 with a tag' => [Factory::response(['_tag' => 'OrderInProgress', 'retryable' => true], 425)],
            '413 without JSON' => [Factory::response('', 413)],
            '499 without JSON' => [Factory::response('', 499)],
            '404 of a proxy' => [Factory::response('<html>Not found</html>', 404)],
            '409 without a tag' => [Factory::response(['message' => 'Conflict'], 409)],
            '502 without JSON' => [Factory::response('<html>Bad gateway</html>', 502)],
            'success without an order' => [Factory::response(['ok' => true], 201)],
        ];
    }

    /**
     * Limblox has not decided yet. The job waits and sends the same request with the same key, not a new order.
     */
    #[DataProvider('pendingTags')]
    public function test_a_pending_answer_is_sent_again_with_the_same_key(string $tag, int $status): void
    {
        $this->fakeLimblox([self::SMART_ORDER => Http::sequence([
            $this->limbloxError($tag, $status),
            $this->limbloxAccepted(),
        ])]);
        $order = $this->paidOrder();

        $this->assertSame(120, $this->deliver($order));

        [$first, $second] = $this->requestsTo(self::SMART_ORDER);
        $this->assertCount(2, $this->requestsTo(self::SMART_ORDER));
        $this->assertSame($first->data(), $second->data());
        $this->assertSame($first->header('Idempotency-Key'), $second->header('Idempotency-Key'));
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    /**
     * The usual wait before the second try is 60 seconds, and 60 more before the status is read.
     */
    public function test_the_job_waits_longer_when_limblox_asks_for_it(): void
    {
        $this->fakeLimblox([self::SMART_ORDER => Http::sequence([
            $this->limbloxError('RateLimited', 429, ['retryAfterMs' => 150_000]),
            $this->limbloxAccepted(),
        ])]);
        $order = $this->paidOrder();

        $this->assertSame(150 + 60, $this->deliver($order));
        $this->assertSame(OrderStatus::Completed, $order->status);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function pendingTags(): array
    {
        return ['another attempt is running' => ['OrderInProgress', 409], 'too many requests' => ['RateLimited', 429]];
    }

    public function test_an_idempotency_conflict_is_unclear_and_never_a_refusal(): void
    {
        $this->fakeLimblox([self::SMART_ORDER => $this->limbloxError('IdempotencyConflict', 409)]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertManualReview($order, 'delivery_unclear', 'limblox');
        $this->assertStringContainsString('IdempotencyConflict', $order->fulfillmentAttempts()->sole()->error_message);
    }

    /**
     * Only the documented refusals say that nothing was placed.
     */
    #[DataProvider('unclearTags')]
    public function test_an_error_that_is_no_clear_refusal_keeps_the_claim(string $tag, int $status): void
    {
        $this->fakeLimblox([self::SMART_ORDER => $this->limbloxError($tag, $status)]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertManualReview($order, 'delivery_unclear', 'limblox');
        $this->assertStringContainsString("_tag {$tag}", $order->fulfillmentAttempts()->sole()->error_message);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function unclearTags(): array
    {
        return ['resource conflict' => ['ResourceConflict', 409], 'unknown, 409' => ['SomethingNew', 409], 'unknown, 422' => ['SomethingNew', 422]];
    }

    public function test_a_refusal_after_an_unclear_answer_is_still_unclear(): void
    {
        $this->fakeLimblox([self::SMART_ORDER => Http::sequence([
            Factory::failedConnection('cURL error 28: Operation timed out'),
            $this->limbloxError('InvalidInput', 400),
        ])]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(2, $this->requestsTo(self::SMART_ORDER));
        $this->assertManualReview($order, 'delivery_unclear', 'limblox');
        $this->assertNull($order->fulfillment_ref);
    }

    /**
     * Nothing was placed, so on the first try the claim is removed and an admin decides what comes next.
     */
    #[DataProvider('refusals')]
    public function test_a_refused_order_goes_to_an_admin_without_another_try(PromiseInterface $answer, string $expected): void
    {
        $this->fakeLimblox([self::SMART_ORDER => $answer]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertManualReview($order, 'supplier_failed');
        // The key stays for the record, so that an admin can compare it with Limblox.
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $order->fulfillment_request_ref);
        $this->assertStringContainsString($expected, $order->fulfillmentAttempts()->sole()->error_message);
    }

    /**
     * @return array<string, array{PromiseInterface, string}>
     */
    public static function refusals(): array
    {
        return [
            'not enough balance' => [Factory::response(['_tag' => 'InsufficientBalance', 'retryable' => false], 402), '_tag InsufficientBalance'],
            'price above our ceiling' => [
                Factory::response(['_tag' => 'PriceAboveMaxRate', 'retryable' => false, 'bestAvailableRatePer1k' => 8.6, 'route' => 'instant'], 409),
                'bestAvailableRatePer1k 8.6, route instant',
            ],
            'no route can deliver now' => [Factory::response(['_tag' => 'NoEligibleRoute', 'retryable' => false, 'minimumRobux' => 10], 409), '_tag NoEligibleRoute'],
            'order refused' => [Factory::response(['_tag' => 'OrderRefused', 'retryable' => false, 'reason' => 'receive_limit_exceeded'], 422), 'reason receive_limit_exceeded'],
            'recipient not found' => [Factory::response(['_tag' => 'RecipientNotFound', 'retryable' => false], 404), '_tag RecipientNotFound'],
            'order not found' => [Factory::response(['_tag' => 'OrderNotFound', 'retryable' => false], 404), '_tag OrderNotFound'],
            'resource not found' => [Factory::response(['_tag' => 'ResourceNotFound', 'retryable' => false], 404), '_tag ResourceNotFound'],
            'invalid input' => [Factory::response(['_tag' => 'InvalidInput', 'retryable' => false], 400), '_tag InvalidInput'],
        ];
    }

    #[DataProvider('keyProblems')]
    public function test_a_rejected_key_alerts_the_admin_and_spends_nothing(PromiseInterface $answer): void
    {
        $logs = $this->recordLogs();
        $this->fakeLimblox([self::SMART_ORDER => $answer]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertManualReview($order, 'supplier_failed');
        $this->assertStringStartsWith('INVALID_KEY', $order->fulfillmentAttempts()->sole()->error_message);
        Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::SupplierAccessDenied
            && $job->details['supplier'] === 'limblox');
        $this->assertStringNotContainsString(self::LIMBLOX_KEY, implode("\n", (array) $logs));
    }

    /**
     * @return array<string, array{PromiseInterface}>
     */
    public static function keyProblems(): array
    {
        return [
            'missing or invalid key' => [Factory::response(['_tag' => 'Unauthorized', 'code' => 'auth.unauthorized', 'retryable' => false], 401)],
            'forbidden' => [Factory::response(['_tag' => 'Forbidden', 'code' => 'auth.forbidden', 'retryable' => false], 403)],
            'missing scope' => [Factory::response(['_tag' => 'InsufficientScope', 'code' => 'auth.forbidden', 'retryable' => false], 403)],
        ];
    }

    public function test_the_status_is_read_again_until_it_is_completed(): void
    {
        $this->fakeLimblox([
            self::SMART_ORDER => $this->limbloxAccepted(),
            self::ORDER => Http::sequence([
                Http::response($this->limbloxOrder('awaiting_payment')),
                Http::response($this->limbloxOrder('completed')),
            ]),
        ]);
        $order = $this->paidOrder();

        $this->assertSame(120, $this->deliver($order));

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertCount(2, $this->requestsTo(self::ORDER));
    }

    /**
     * Limblox is still sending, or staff is checking. The job asks 7 times in 20 minutes, and once more after the order
     * is saved for an admin.
     */
    #[DataProvider('unexpectedStatuses')]
    public function test_an_order_that_does_not_finish_waits_for_an_admin(string $status): void
    {
        $this->fakeLimblox([
            self::SMART_ORDER => $this->limbloxAccepted(),
            self::ORDER => Http::response($this->limbloxOrder($status)),
        ]);
        $order = $this->paidOrder();

        $this->assertSame(1200, $this->deliver($order));

        $this->assertManualReview($order, 'delivery_unclear', 'limblox', self::LIMBLOX_ORDER_ID);
        $this->assertCount(8, $this->requestsTo(self::ORDER));
        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertSame([], $this->requestsTo(self::SMART_ORDER)[0]->header('Origin'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unexpectedStatuses(): array
    {
        return [
            'payout uncertain' => ['payout_uncertain'],
            'awaiting eligibility' => ['awaiting_eligibility'],
            'expired' => ['expired'],
            'under paid' => ['under_paid'],
            'a status that we do not know' => ['something_new'],
        ];
    }

    /**
     * The job of a webhook is dropped while another job of the order is running. When that one was the last try, only the
     * last question after it can find the result.
     */
    public function test_a_webhook_during_the_last_try_is_not_lost(): void
    {
        $order = $this->paidOrder();
        $this->fakeLastQuestion($order, Http::response($this->limbloxOrder('completed')), duringLastTry: function (): void {
            config(['queue.default' => 'sync']);
            $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]])->assertStatus(200);
            config(['queue.default' => 'database']);
        });

        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, self::LIMBLOX_REFERENCE], [$order->status, $order->supplier_ref]);
        $this->assertSame('0.58', $order->fulfillmentAttempts()->where('status', FulfillmentAttemptStatus::Success)->sole()->cost_usd);
        $this->assertCount(8, $this->requestsTo(self::ORDER));
        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertSame('✅ [TopUpKH] DELIVERED', $this->messageOf(Bus::dispatched(SendOrderTelegramNotificationJob::class)->sole())[0]);
    }

    public function test_a_failure_that_the_last_question_finds_is_not_unclear(): void
    {
        $order = $this->paidOrder();
        $this->fakeLastQuestion($order, Http::response($this->limbloxOrder('failed', ['failureReason' => 'instant_transfer_not_delivered'])));

        $this->deliver($order);

        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed'], [$order->status, $order->failure_reason]);
        $this->assertStringContainsString('instant_transfer_not_delivered', $order->fulfillmentAttempts()->latest('id')->first()->error_message);
        $this->assertCount(8, $this->requestsTo(self::ORDER));
        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $message = $this->messageOf(Bus::dispatched(SendOrderTelegramNotificationJob::class)->sole());
        $this->assertSame('supplier_failed', $message['Reason']);
    }

    #[DataProvider('unclearLastAnswers')]
    public function test_without_a_result_in_the_last_answer_the_order_waits_for_an_admin(PromiseInterface|callable $answer): void
    {
        $order = $this->paidOrder();
        $this->fakeLastQuestion($order, $answer);

        $this->deliver($order);

        $this->assertManualReview($order, 'delivery_unclear', 'limblox', self::LIMBLOX_ORDER_ID);
        $this->assertCount(8, $this->requestsTo(self::ORDER));
        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function unclearLastAnswers(): array
    {
        return [
            'timeout' => [Factory::failedConnection('cURL error 28: Operation timed out')],
            'server error' => [Factory::response('', 503)],
            'not readable' => [Factory::response('<html>')],
            'invalid key' => [Factory::response(['_tag' => 'Unauthorized'], 401)],
            'a status that we do not know' => [Factory::response(['status' => 'something_new'])],
        ];
    }

    /**
     * The order is saved as unclear before the last question, so the webhook settles it without a job.
     */
    public function test_a_webhook_during_the_last_question_completes_the_order_once(): void
    {
        $order = $this->paidOrder();
        $isNested = false;
        $this->fakeLastQuestion($order, function () use (&$isNested): PromiseInterface {
            if ($isNested) {
                return Http::response($this->limbloxOrder('completed'));
            }
            $isNested = true;
            $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]])->assertStatus(200);

            return Http::response($this->limbloxOrder('completed'));
        });

        $this->deliver($order);

        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(1, $order->fulfillmentAttempts()->where('status', FulfillmentAttemptStatus::Success)->count());
        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        Bus::assertDispatchedTimes(SendOrderTelegramNotificationJob::class, 1);
    }

    public function test_a_failed_delivery_goes_to_an_admin_with_the_reason_and_the_refund(): void
    {
        $this->fakeLimblox([
            self::SMART_ORDER => $this->limbloxAccepted(),
            self::ORDER => Http::response($this->limbloxOrder('failed', [
                'failureReason' => 'instant_transfer_not_delivered',
                'refundState' => 'completed',
            ])),
        ]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame('supplier_failed', $order->failure_reason);
        $this->assertNull($order->fulfillment_supplier);
        $this->assertSame(self::LIMBLOX_ORDER_ID, $order->fulfillment_ref);

        $message = $order->fulfillmentAttempts()->sole()->error_message;
        $this->assertStringContainsString(self::LIMBLOX_ORDER_ID, $message);
        $this->assertStringContainsString('instant_transfer_not_delivered', $message);
        $this->assertStringContainsString('refund completed', $message);

        $telegram = $this->messageOf(Bus::dispatched(SendOrderTelegramNotificationJob::class, fn (SendOrderTelegramNotificationJob $job): bool => $job->order->is($order)
            && $job->notification === OrderNotification::Delivery)->sole());
        $this->assertSame(['❌ [TopUpKH] FAILED', AdminAlert::ManualReview->title(), 'supplier_failed'], [$telegram[0], $telegram[1], $telegram['Reason']]);
        $this->assertSame($message, $telegram['Error']);
        Bus::assertNotDispatched(NotifyAdminJob::class);
    }

    public function test_an_order_without_a_user_id_is_never_sent(): void
    {
        $this->fakeLimblox();
        $order = $this->paidOrder(['roblox_user_id' => null]);

        $this->deliver($order);

        $this->assertManualReview($order, 'supplier_failed');
        $this->assertStringContainsString('has no Roblox user ID', $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertSame([], $this->requestsTo(self::SMART_ORDER));
    }

    public function test_a_live_key_never_pays_for_an_order_of_the_mock_payment_driver(): void
    {
        $this->fakeLimblox();
        $order = $this->paidOrder(['payment_method' => 'bakong']);

        $this->deliver($order);

        $this->assertManualReview($order, 'supplier_failed');
        $this->assertStringContainsString('BAKONG_DRIVER is mock', $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertSame([], $this->requestsTo('/balance'));
        $this->assertSame([], $this->requestsTo(self::SMART_ORDER));
    }

    public function test_an_order_of_topix_is_not_sent_to_limblox(): void
    {
        $this->fakeLimblox();
        $order = $this->paidOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => 'topix',
            'fulfillment_ref' => 'TPX-1',
        ]);

        $this->deliver($order);

        $this->assertManualReview($order, 'delivery_unclear', 'topix', 'TPX-1');
        $this->assertSame([], $this->requestsTo(self::SMART_ORDER));
    }

    /**
     * Two workers have read the order before either of them saved a key. The second one must send the saved key, because
     * Limblox takes another key for another purchase.
     */
    public function test_two_deliveries_at_the_same_moment_send_the_same_key_and_body(): void
    {
        $order = $this->paidOrder(['status' => OrderStatus::Processing]);
        $second = Order::with(['game', 'package'])->findOrFail($order->id);
        $isNested = false;
        $this->fakeLimblox([self::SMART_ORDER => function () use ($second, &$isNested): PromiseInterface {
            if (! $isNested) {
                $isNested = true;
                $this->tryToFulfill($second);
            }

            return $this->limbloxAccepted();
        }]);

        $this->tryToFulfill($order);

        $keys = array_map(fn (Request $request): string => $request->header('Idempotency-Key')[0], $this->requestsTo(self::SMART_ORDER));
        $bodies = array_map(fn (Request $request): array => $request->data(), $this->requestsTo(self::SMART_ORDER));
        $this->assertCount(2, $keys);
        $this->assertSame([$order->fresh()->fulfillment_request_ref], array_values(array_unique($keys)));
        $this->assertSame($bodies[0], $bodies[1]);
    }

    public function test_a_second_job_does_not_send_while_the_first_one_is_running(): void
    {
        $order = $this->paidOrder();
        $isNested = false;
        $this->fakeLimblox([self::SMART_ORDER => function () use ($order, &$isNested): PromiseInterface {
            if (! $isNested) {
                $isNested = true;
                FulfillOrderJob::dispatchSync($order->fresh());
            }

            return $this->limbloxAccepted();
        }]);

        $this->deliver($order);

        $this->assertTrue($isNested);
        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertSame(OrderStatus::Completed, $order->status);
    }

    /**
     * An admin may be delivering the order by hand, or may have paid the money back.
     */
    #[DataProvider('settledStatuses')]
    public function test_a_late_worker_never_sends_an_order_that_is_settled(OrderStatus $status): void
    {
        $this->fakeLimblox();
        $order = $this->paidOrder(['status' => OrderStatus::Processing]);
        $late = Order::with(['game', 'package'])->findOrFail($order->id);
        $order->update(['status' => $status]);

        $this->assertInstanceOf(PermanentSupplierException::class, $this->tryToFulfill($late));

        $this->assertSame([], $this->requestsTo(self::SMART_ORDER));
        $this->assertSame([$status, null], [$order->fresh()->status, $order->fresh()->fulfillment_supplier]);
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function settledStatuses(): array
    {
        return [
            'manual review' => [OrderStatus::ManualReview],
            'completed' => [OrderStatus::Completed],
            'failed' => [OrderStatus::Failed],
        ];
    }

    public function test_a_late_worker_asks_for_the_status_when_the_order_was_accepted(): void
    {
        $this->fakeLimblox();
        $order = $this->paidOrder(['status' => OrderStatus::Processing]);
        $late = Order::with(['game', 'package'])->findOrFail($order->id);
        $this->tryToFulfill($order);

        $this->assertNull($this->tryToFulfill($late));

        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertCount(1, $this->requestsTo(self::ORDER));
    }

    /**
     * The first request is refused after a repeat was accepted. Without the claim, an admin would read that nothing was
     * delivered, and would deliver the order again.
     */
    public function test_a_refusal_keeps_the_claim_of_an_order_that_limblox_has_accepted(): void
    {
        $order = $this->paidOrder(['status' => OrderStatus::Processing]);
        $this->fakeLimblox([self::SMART_ORDER => function () use ($order): PromiseInterface {
            Order::whereKey($order->id)->update(['fulfillment_ref' => self::LIMBLOX_ORDER_ID]);

            return $this->limbloxError('OrderRefused', 422);
        }]);

        $this->tryToFulfill($order);

        $this->assertSame(['limblox', self::LIMBLOX_ORDER_ID], [$order->fresh()->fulfillment_supplier, $order->fresh()->fulfillment_ref]);
    }

    /**
     * The first request is refused while the same one of a second worker is accepted. The webhook finds an order only by
     * its supplier, and settles it only while the delivery is unclear.
     */
    public function test_an_order_that_is_accepted_after_a_refusal_is_completed_by_the_webhook(): void
    {
        $this->fakeLimblox([self::SMART_ORDER => $this->openRequest()]);
        $order = $this->paidOrder(['status' => OrderStatus::Processing]);
        $work = fn () => $this->app->make(LimbloxSupplierDriver::class)->fulfill(Order::findOrFail($order->id));

        $this->answerInTurn(
            $work,
            $this->limbloxError('OrderRefused', 422),
            $work,
            $this->limbloxAccepted(),
            function () use ($order): void {
                $this->app->make(FulfillmentService::class)->markSupplierFailed($order);
                // The admin must not read that nobody has the order, because the repeat is still open.
                $this->assertManualReview($order->refresh(), 'delivery_unclear', 'limblox');
            },
        );

        $order->refresh();
        $this->assertSame(['limblox', self::LIMBLOX_ORDER_ID], [$order->fulfillment_supplier, $order->fulfillment_ref]);
        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->status, $order->failure_reason]);

        $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID, 'status' => 'completed']]])->assertStatus(200);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $keys = array_map(fn (Request $request): string => $request->header('Idempotency-Key')[0], $this->requestsTo(self::SMART_ORDER));
        $this->assertSame([$order->fulfillment_request_ref], array_values(array_unique($keys)));
    }

    public function test_a_refusal_keeps_the_claim_after_an_unclear_repeat(): void
    {
        $this->fakeLimblox([self::SMART_ORDER => $this->openRequest()]);
        $order = $this->paidOrder(['status' => OrderStatus::Processing]);
        $work = fn () => $this->app->make(LimbloxSupplierDriver::class)->fulfill(Order::findOrFail($order->id));

        [, $refusal] = $this->answerInTurn(
            $work,
            Factory::failedConnection(),
            $work,
            $this->limbloxError('OrderRefused', 422),
            firstEndsLast: true,
        );
        $this->app->make(FulfillmentService::class)->markSupplierFailed($order, $refusal);

        $this->assertManualReview($order->refresh(), 'delivery_unclear', 'limblox');
    }

    public function test_a_repeat_without_an_answer_brings_the_claim_back(): void
    {
        $this->fakeLimblox([self::SMART_ORDER => $this->openRequest()]);
        $order = $this->paidOrder(['status' => OrderStatus::Processing]);
        $work = fn () => $this->app->make(LimbloxSupplierDriver::class)->fulfill(Order::findOrFail($order->id));

        $this->answerInTurn($work, $this->limbloxError('OrderRefused', 422), $work, Factory::failedConnection());

        $this->assertSame('limblox', $order->fresh()->fulfillment_supplier);
    }

    /**
     * The worker died after the claim. Nobody knows whether the request was sent, so the saved key is used again.
     */
    public function test_after_a_crash_the_saved_key_is_sent_again(): void
    {
        $key = '3f0f8a52-6d0c-4b52-9b5e-0c6a3f3f2a11';
        $this->fakeLimblox([self::SMART_ORDER => $this->limbloxAccepted(code: 200)]);
        $order = $this->paidOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => 'limblox',
            'fulfillment_request_ref' => $key,
        ]);

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo(self::SMART_ORDER));
        $this->assertSame([$key], $this->requestsTo(self::SMART_ORDER)[0]->header('Idempotency-Key'));
        $this->assertSame(OrderStatus::Completed, $order->status);
    }

    public function test_a_claim_without_a_saved_key_is_never_sent_with_a_new_one(): void
    {
        $this->fakeLimblox();
        $order = $this->paidOrder(['status' => OrderStatus::Processing, 'fulfillment_supplier' => 'limblox']);

        $this->deliver($order);

        $this->assertSame([], $this->requestsTo(self::SMART_ORDER));
        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$order->status, $order->failure_reason]);
    }

    /**
     * Limblox does not finish the order during the 7 tries of the job, and gives this answer to every later question.
     */
    private function fakeLastQuestion(Order $order, PromiseInterface|callable $answer, ?Closure $duringLastTry = null): void
    {
        $questions = 0;
        $this->fakeLimblox([self::ORDER => function (Request $request) use ($order, $answer, $duringLastTry, &$questions): PromiseInterface {
            $questions++;

            if ($questions === 7 && $duringLastTry !== null) {
                $duringLastTry();
            }
            if ($questions <= 7) {
                return Http::response($this->limbloxOrder('awaiting_payment'));
            }
            if ($questions === 8) {
                $saved = $order->fresh();
                $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear'], [$saved->status, $saved->failure_reason]);
                Bus::assertNotDispatched(SendOrderTelegramNotificationJob::class);
            }

            return is_callable($answer) ? $answer($request) : $answer;
        }]);
    }

    /**
     * Calls the driver like a worker that has already read the order.
     */
    private function tryToFulfill(Order $order): ?SupplierException
    {
        try {
            $this->app->make(LimbloxSupplierDriver::class)->fulfill($order);

            return null;
        } catch (SupplierException $e) {
            return $e;
        }
    }

    /**
     * @param  array<string, mixed>  $player
     */
    private function paidOrder(array $player = []): Order
    {
        return $this->createRobloxOrder([
            'roblox_user_id' => 156,
            'payment_method' => 'anajakpay',
            'amount_usd' => '0.83',
            ...$player,
        ], $this->package->primary_sku);
    }
}
