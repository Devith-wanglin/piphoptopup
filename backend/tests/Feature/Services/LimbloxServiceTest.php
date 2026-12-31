<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\RobuxRoute;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Services\Suppliers\LimbloxService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\FakesLimblox;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

class LimbloxServiceTest extends TestCase
{
    use FakesLimblox, RunsDeliveries;

    private const string KEY = '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7d';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useLimblox();
    }

    public function test_every_request_uses_the_bearer_key_and_never_an_origin_header(): void
    {
        $this->fakeLimblox();
        $service = $this->app->make(LimbloxService::class);

        $service->balance();
        $service->quote(RobuxRoute::Instant, 100, '156');
        $service->stock(RobuxRoute::Instant);
        $service->placeSmartOrder(['robloxUserId' => '156', 'robux' => 100, 'allowedRoutes' => ['instant']], self::KEY);
        $service->order(self::LIMBLOX_ORDER_ID);

        $recorded = Http::recorded();
        $this->assertCount(5, $recorded);

        foreach ($recorded as [$request]) {
            $this->assertSame(['Bearer '.self::LIMBLOX_KEY], $request->header('Authorization'));
            $this->assertSame([], $request->header('Origin'));
            $this->assertSame([], $request->header('Sec-Fetch-Site'));
        }
    }

    public function test_the_balance_is_kept_for_a_minute(): void
    {
        $this->fakeLimblox();
        $service = $this->app->make(LimbloxService::class);

        $this->assertSame(['balanceUsd' => '50.00', 'dailyRemainingUsd' => '25.00'], $service->balance());
        $service->balance();
        $this->assertCount(1, $this->requestsTo('/balance'));

        $this->travel(61)->seconds();
        $service->balance();
        $this->assertCount(2, $this->requestsTo('/balance'));
    }

    public function test_the_quote_asks_for_the_amount_and_the_numeric_user_id(): void
    {
        $this->fakeLimblox();
        $service = $this->app->make(LimbloxService::class);

        $quote = $service->quote(RobuxRoute::Instant, 100, '156');

        $this->assertSame('buyable', $quote['kind']);
        [$request] = $this->requestsTo('/instant/quote');
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['robux' => '100', 'robloxUserId' => '156'], $query);
    }

    public function test_the_stock_is_the_pool_of_all_customers(): void
    {
        $this->fakeLimblox();

        $this->assertSame([
            'total_robux' => 14500,
            'max_order_robux' => 5000,
            'rate_usd_per_1k' => '5.80',
            'as_of' => '2026-12-05T18:00:00.000Z',
        ], $this->app->make(LimbloxService::class)->stock(RobuxRoute::Instant));
        $this->assertSame('GET', $this->requestsTo('/instant/stock')[0]->method());
    }

    public function test_an_empty_stock_is_an_answer(): void
    {
        $this->fakeLimblox(['/instant/stock' => Http::response($this->limbloxStock([
            'totalAvailableRobux' => 0, 'maxSingleOrderRobux' => 0, 'lowestRateUsdPer1k' => null, 'levels' => [],
        ]))]);

        $stock = $this->app->make(LimbloxService::class)->stock(RobuxRoute::Instant);

        $this->assertSame([0, 0, null], [$stock['total_robux'], $stock['max_order_robux'], $stock['rate_usd_per_1k']]);
    }

    public function test_the_other_routes_have_a_stock_of_their_own(): void
    {
        $this->freezeSecond();
        $this->fakeLimblox();
        $service = $this->app->make(LimbloxService::class);

        // The price of the groups that have most of the stock, and not the lowest one.
        $this->assertSame(
            ['total_robux' => 122426, 'max_order_robux' => 50000, 'rate_usd_per_1k' => '8.00', 'as_of' => '2026-12-30T20:09:01.902Z'],
            $service->stock(RobuxRoute::Group),
        );
        $this->assertSame(
            ['total_robux' => null, 'max_order_robux' => 14206, 'rate_usd_per_1k' => '8.5700', 'as_of' => now()->toIso8601ZuluString()],
            $service->stock(RobuxRoute::Gamepass),
        );
        $this->assertSame([['robux' => 10_000_000], ['robux' => 1000]], array_map(fn (Request $request): array => $request->data(), $this->requestsTo('/gamepass/quote')));
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[TestWith([['kind' => 'unavailable', 'reason' => 'checkout_unavailable']])]
    #[TestWith([['kind' => 'unavailable', 'reason' => 'no_stock', 'maxRobux' => null]])]
    #[TestWith([['kind' => 'unavailable', 'reason' => 'no_stock', 'maxRobux' => 24]])]
    public function test_nobody_sells_gamepasses_now(array $answer): void
    {
        $this->fakeLimblox(['/gamepass/quote' => Http::response($answer)]);

        $stock = $this->app->make(LimbloxService::class)->stock(RobuxRoute::Gamepass);

        $this->assertSame([null, 0, null], [$stock['total_robux'], $stock['max_order_robux'], $stock['rate_usd_per_1k']]);
        $this->assertCount(1, $this->requestsTo('/gamepass/quote'));
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[TestWith([RobuxRoute::Group, '/stock', ['route' => 'instant_transfer', 'totalAvailableRobux' => 5, 'maxSingleOrderRobux' => 5, 'asOf' => '2026-12-30T20:09:01.902Z']])]
    #[TestWith([RobuxRoute::Group, '/stock', ['route' => 'group_payout', 'totalAvailableRobux' => null, 'maxSingleOrderRobux' => 5, 'asOf' => '2026-12-30T20:09:01.902Z']])]
    #[TestWith([RobuxRoute::Gamepass, '/gamepass/quote', ['maxRobux' => 5]])]
    #[TestWith([RobuxRoute::Gamepass, '/gamepass/quote', ['kind' => 'unavailable', 'maxRobux' => 'many']])]
    public function test_another_stock_that_is_not_readable_is_no_number(RobuxRoute $route, string $path, array $answer): void
    {
        $this->fakeLimblox([$path => Http::response($answer)]);

        $this->expectException(SupplierException::class);
        $this->app->make(LimbloxService::class)->stock($route);
    }

    public function test_the_cost_of_every_amount_is_rounded_up_to_cents(): void
    {
        $this->fakeLimblox();
        $service = $this->app->make(LimbloxService::class);

        // The cheapest seller who can send so many: 5.80 for 1,000 Robux.
        $this->assertSame([10 => 6, 100 => 58, 5000 => 2900], $service->costs(RobuxRoute::Instant, [10, 100, 5000, 5001]));
        // The groups with most of the stock: 8.00 for 1,000 Robux. Nobody can send 50,001.
        $this->assertSame([100 => 80, 1700 => 1360, 50000 => 40000], $service->costs(RobuxRoute::Group, [100, 1700, 50000, 50001]));
        // Every amount of a gamepass has its own quote.
        $this->assertSame([25 => 21, 1000 => 857], $service->costs(RobuxRoute::Gamepass, [25, 1000, 14207]));
        $this->assertCount(1, $this->requestsTo('/instant/stock'));
        $this->assertCount(3, $this->requestsTo('/gamepass/quote'));
    }

    public function test_only_a_gamepass_is_quoted_without_a_player(): void
    {
        $this->fakeLimblox();
        $service = $this->app->make(LimbloxService::class);

        $service->quote(RobuxRoute::Group, 100, '156');
        $service->quote(RobuxRoute::Gamepass, 100, '156');

        $this->assertSame(['robux' => 100, 'robloxUserId' => '156'], $this->requestsTo('/quote')[0]->data());
        $this->assertSame(['robux' => 100], $this->requestsTo('/gamepass/quote')[0]->data());
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('unusableStocks')]
    public function test_an_answer_that_is_not_readable_is_never_an_empty_stock(array $changes): void
    {
        $this->fakeLimblox(['/instant/stock' => Http::response($this->limbloxStock($changes))]);

        $this->expectException(SupplierException::class);
        $this->expectExceptionMessage('limblox did not return a stock');
        $this->app->make(LimbloxService::class)->stock(RobuxRoute::Instant);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unusableStocks(): array
    {
        return [
            'no total' => [['totalAvailableRobux' => null]],
            'the total is a text' => [['totalAvailableRobux' => 'many']],
            'a negative total' => [['totalAvailableRobux' => -1]],
            'no largest order' => [['maxSingleOrderRobux' => null]],
            'another route' => [['route' => 'group_payout']],
            'no time' => [['asOf' => null]],
            'a wrong time' => [['asOf' => 'yesterday-ish']],
            'a wrong rate' => [['lowestRateUsdPer1k' => 'cheap']],
        ];
    }

    public function test_the_smart_order_has_the_idempotency_key_and_the_body(): void
    {
        $this->fakeLimblox();
        $body = [
            'robloxUserId' => '156',
            'robux' => 100,
            'maxRatePer1k' => 8.3,
            'allowedRoutes' => ['instant'],
            'externalId' => 'TKH-20261227-0001',
        ];

        $answer = $this->app->make(LimbloxService::class)->placeSmartOrder($body, self::KEY);

        $this->assertSame(self::LIMBLOX_ORDER_ID, $answer['order']['id']);
        [$request] = $this->requestsTo('/orders/smart');
        $this->assertTrue($request->isJson());
        $this->assertSame(self::KEY, $request->header('Idempotency-Key')[0]);
        $this->assertSame($body, $request->data());
    }

    public function test_an_order_is_read_by_its_id(): void
    {
        $this->fakeLimblox();
        $service = $this->app->make(LimbloxService::class);

        $this->assertSame('completed', $service->order(self::LIMBLOX_ORDER_ID)['status']);
        [$request] = $this->requestsTo('/orders/'.self::LIMBLOX_ORDER_ID);
        $this->assertSame('GET', $request->method());
        $this->assertSame([], $request->header('Idempotency-Key'));
    }

    public function test_a_rejected_key_alerts_the_admin_and_never_reaches_the_log(): void
    {
        $logs = $this->recordLogs();
        $this->fakeLimblox(['/balance' => Http::response([
            '_tag' => 'Unauthorized',
            'category' => 'authentication',
            'code' => 'auth.unauthorized',
            'detail' => 'Missing or invalid API key',
            'retryable' => false,
        ], 401)]);
        $service = $this->app->make(LimbloxService::class);

        foreach (range(1, 2) as $try) {
            try {
                $service->balance();
                $this->fail('The rejected key was accepted.');
            } catch (PermanentSupplierException $e) {
                $this->assertStringStartsWith('INVALID_KEY', $e->getMessage());
            }
        }

        Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::SupplierAccessDenied
            && $job->details === ['supplier' => 'limblox', 'problem' => 'limblox answered with status 401 (auth.unauthorized)']);
        $this->assertStringNotContainsString(self::LIMBLOX_KEY, implode("\n", (array) $logs));
    }
}
