<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Services\Suppliers\LimbloxService;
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
        $service->instantQuote(100, '156');
        $service->instantStock();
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

        $quote = $service->instantQuote(100, '156');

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
            'min_order_robux' => 10,
            'max_order_robux' => 5000,
            'lowest_rate_usd_per_1k' => '5.80',
            'as_of' => '2026-12-05T18:00:00.000Z',
        ], $this->app->make(LimbloxService::class)->instantStock());
        $this->assertSame('GET', $this->requestsTo('/instant/stock')[0]->method());
    }

    public function test_an_empty_stock_is_an_answer(): void
    {
        $this->fakeLimblox(['/instant/stock' => Http::response($this->limbloxStock([
            'totalAvailableRobux' => 0, 'maxSingleOrderRobux' => 0, 'lowestRateUsdPer1k' => null, 'levels' => [],
        ]))]);

        $stock = $this->app->make(LimbloxService::class)->instantStock();

        $this->assertSame([0, 0, null], [$stock['total_robux'], $stock['max_order_robux'], $stock['lowest_rate_usd_per_1k']]);
    }

    public function test_the_group_stock_is_another_question(): void
    {
        $this->fakeLimblox();

        $this->assertSame(122426, $this->app->make(LimbloxService::class)->groupStock());
        $this->assertCount(1, $this->requestsTo('/stock'));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[TestWith([['route' => 'instant_transfer']])]
    #[TestWith([['totalAvailableRobux' => null]])]
    #[TestWith([['totalAvailableRobux' => -1]])]
    public function test_a_group_stock_that_is_not_readable_is_no_number(array $changes): void
    {
        $this->fakeLimblox(['/stock' => Http::response($this->limbloxGroupStock($changes))]);

        $this->expectException(SupplierException::class);
        $this->app->make(LimbloxService::class)->groupStock();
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
        $this->app->make(LimbloxService::class)->instantStock();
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
