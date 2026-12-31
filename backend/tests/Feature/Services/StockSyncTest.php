<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\StockStatus;
use App\Enums\SyncRunStatus;
use App\Jobs\PruneInventoryJob;
use App\Jobs\SyncSupplierStockJob;
use App\Models\StockObservation;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Models\User;
use App\Services\Suppliers\TopixService;
use Closure;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\Support\SyncsStock;
use Tests\TestCase;

class StockSyncTest extends TestCase
{
    use FakesLimblox, FakesTopix, RefreshDatabase, RunsDeliveries, SyncsStock;

    private const string POOL = 'instant_transfer';

    private const string LIST = '/topix_api_denominations';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        $this->travelTo('2026-12-28 12:00:00');
    }

    /**
     * @param  array<string, mixed>  $stock
     */
    #[DataProvider('pools')]
    public function test_the_pool_decides_the_status(array $stock, StockStatus $status): void
    {
        $this->mapped(['robux_viaid:100', 'robux_viaid:500']);
        $this->only('limblox');
        $this->fakeStock($stock);

        $this->dispatchDue();

        $pool = $this->product(self::POOL);
        $this->assertSame([$status, 'shared_pool'], [$pool->stock_status, $pool->stock_reason]);
        $this->assertSame($stock['totalAvailableRobux'], $pool->quantity);
        $this->assertSame([SyncRunStatus::Succeeded, null, 1, 1], $this->resultOf(self::POOL));
    }

    /**
     * @return array<string, array{array<string, mixed>, StockStatus}>
     */
    public static function pools(): array
    {
        return [
            'a lot' => [['totalAvailableRobux' => 14500], StockStatus::InStock],
            'one above the limit' => [['totalAvailableRobux' => 5001], StockStatus::InStock],
            'the limit of decision D9' => [['totalAvailableRobux' => 5000], StockStatus::LowStock],
            'little' => [['totalAvailableRobux' => 10], StockStatus::LowStock],
            'nothing' => [['totalAvailableRobux' => 0, 'maxSingleOrderRobux' => 0], StockStatus::OutOfStock],
            'no order is possible' => [['totalAvailableRobux' => 9000, 'maxSingleOrderRobux' => 0], StockStatus::OutOfStock],
        ];
    }

    /**
     * Decision D1.
     */
    public function test_a_listed_product_of_topix_is_unknown_and_only_a_missing_one_is_sold_out(): void
    {
        $this->mapped(['mlbb:55', 'mlbb:86']);
        $this->fakeTopix();

        $this->refresh('topix');

        $this->assertSame([StockStatus::Unknown, 'listed'], $this->stockOf('mlbb:55'));
        $this->assertSame([StockStatus::OutOfStock, 'not_listed'], $this->stockOf('mlbb:86'));
        $this->assertSame(['0.8000', null], [$this->product('mlbb:55')->cost_usd, $this->product('mlbb:86')->cost_usd]);
        $this->assertNull($this->product('mlbb:55')->quantity);
    }

    /**
     * @param  Closure(self): (PromiseInterface|Closure)  $answer
     */
    #[DataProvider('brokenLists')]
    public function test_a_broken_answer_is_never_sold_out(Closure $answer, string $category): void
    {
        $this->mapped(['mlbb:55', 'mlbb:100']);
        $this->fakeTopix([self::LIST => Http::sequence([Http::response(['55' => 0.8, '100' => 0.9]), $answer($this)])]);
        $this->runScope('topix', 'mlbb');
        $observedAt = now();
        $this->assertSame([StockStatus::Unknown, 'listed'], $this->stockOf('mlbb:55'));

        $this->travel(30)->minutes();
        $this->runScope('topix', 'mlbb');

        foreach (['mlbb:55', 'mlbb:100'] as $code) {
            $this->assertSame([StockStatus::ApiError, $category], $this->stockOf($code));
        }
        // The last good answer and its time stay.
        $product = $this->product('mlbb:55');
        $this->assertSame('0.8000', $product->cost_usd);
        $this->assertTrue($observedAt->equalTo($product->observed_at));
        $this->assertTrue(now()->equalTo($product->attempted_at));
        $this->assertSame([SyncRunStatus::Failed, $category], array_slice($this->resultOf('mlbb'), 0, 2));
        $this->assertSame(0, StockObservation::where('stock_status', StockStatus::OutOfStock)->count());
    }

    /**
     * @return array<string, array{Closure, string}>
     */
    public static function brokenLists(): array
    {
        return [
            'an empty list' => [fn () => Factory::response([]), 'unusable_answer'],
            'an error with status 200' => [fn () => Factory::response(['code' => '500', 'message' => 'Sorry', 'status' => 'error']), 'unusable_answer'],
            'prices that are no numbers' => [fn () => Factory::response(['55' => 'n/a', '100' => 0]), 'unusable_answer'],
            'not JSON' => [fn () => Factory::response('<html>'), 'unusable_answer'],
            'server error' => [fn () => Factory::response(['code' => '502'], 502), 'server_error'],
            'too many requests' => [fn () => Factory::response(['code' => '429'], 429, ['Retry-After' => '5']), 'rate_limited'],
            'rejected key' => [fn () => Factory::response(['code' => '401'], 401), 'rejected_key'],
            'refused' => [fn () => Factory::response(['code' => '404'], 404), 'refused'],
            'no answer' => [fn () => Factory::failedConnection(), 'timeout'],
        ];
    }

    public function test_a_failed_check_of_the_pool_keeps_the_last_number(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->only('limblox');
        $this->fakeLimblox(['/instant/stock' => Http::sequence([
            Http::response($this->stock()), Http::response($this->limbloxStock(['totalAvailableRobux' => null])), Http::response($this->stock()),
        ])]);
        $this->dispatchDue();
        $this->travel(1)->minutes();
        $this->dispatchDue();

        $pool = $this->product(self::POOL);
        $this->assertSame([StockStatus::ApiError, 14500], [$pool->stock_status, $pool->quantity]);
        $this->assertSame('2026-12-28 12:00:00', $pool->observed_at->toDateTimeString());

        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame([StockStatus::InStock, 'shared_pool'], $this->stockOf(self::POOL));
        $this->assertSame(
            [['UNKNOWN', 'IN_STOCK', 14500], ['IN_STOCK', 'API_ERROR', null], ['API_ERROR', 'IN_STOCK', 14500]],
            StockObservation::whereBelongsTo($pool, 'product')->orderBy('id')->get()->map(fn (StockObservation $row): array => [
                $row->previous_status->value, $row->stock_status->value, $row->quantity,
            ])->all(),
        );
    }

    /**
     * The owner sees the stock and the price of a route before it is on sale, and each one fails alone.
     */
    public function test_every_route_is_checked_every_minute_also_without_a_package(): void
    {
        $this->only('limblox');
        $this->fakeLimblox([
            '/instant/stock' => fn (): PromiseInterface => Http::response($this->stock()),
            '/stock' => Http::sequence([Http::response($this->limbloxGroupStock(['asOf' => now()->toIso8601ZuluString()]))])->whenEmpty(Http::response('', 500)),
        ]);
        $numbers = fn (string $route): array => $this->product($route)->only(['stock_status', 'quantity', 'max_per_order', 'cost_usd']);

        $this->dispatchDue();

        // Most customers will be in the groups with most of the stock, so their price counts and not the lowest one.
        $this->assertSame(['stock_status' => StockStatus::InStock, 'quantity' => 122426, 'max_per_order' => 50000, 'cost_usd' => '8.0000'], $numbers('group_payout'));
        // Limblox does not say how many Robux there are for gamepasses.
        $this->assertSame(['stock_status' => StockStatus::InStock, 'quantity' => null, 'max_per_order' => 14206, 'cost_usd' => '8.5700'], $numbers('gamepass'));

        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame(
            [StockStatus::InStock, StockStatus::ApiError, StockStatus::InStock],
            array_map(fn (string $route): StockStatus => $this->product($route)->stock_status, [self::POOL, 'group_payout', 'gamepass']),
        );
        $this->assertSame(1, Supplier::where('health', 'DEGRADED')->count());
    }

    public function test_customers_see_a_new_number_right_after_the_check(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->only('limblox');
        $this->fakeLimblox(['/instant/stock' => Http::sequence([
            Http::response($this->stock(['totalAvailableRobux' => 0, 'maxSingleOrderRobux' => 0])), Http::response($this->stock()),
        ])]);
        $this->dispatchDue();
        $this->getJson('/api/stock/roblox')->assertJsonPath('status', 'out_of_stock');

        $this->refresh('limblox');

        $this->getJson('/api/stock/roblox')->assertJson(['available_robux' => 14500, 'max_order_robux' => 5000, 'status' => 'in_stock', 'is_live' => true]);
    }

    /**
     * Half a price list must not take the shop off sale. When it is still the same after 20 minutes, it is true.
     */
    public function test_a_list_that_misses_most_products_counts_only_when_it_stays(): void
    {
        $denoms = range(1, 8);
        $this->mapped(array_map(fn (int $denom): string => "mlbb:{$denom}", $denoms));
        $full = array_fill_keys($denoms, 1.5);
        $this->fakeTopix([self::LIST => Http::sequence([
            Http::response($full), ...array_fill(0, 3, Http::response(['1' => 1.5, '2' => 1.5])),
        ])]);

        $this->runScope('topix', 'mlbb');
        foreach ([0, 10] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->runScope('topix', 'mlbb');
            $this->assertSame([SyncRunStatus::Failed, 'suspicious_list', 2], array_slice($this->resultOf('mlbb'), 0, 3));
            $this->assertSame([StockStatus::ApiError, 'suspicious_list'], $this->stockOf('mlbb:8'));
        }

        $this->travel(10)->minutes();
        $this->runScope('topix', 'mlbb');
        $this->assertSame([StockStatus::Unknown, 'listed'], $this->stockOf('mlbb:1'));
        $this->assertSame([StockStatus::OutOfStock, 'not_listed'], $this->stockOf('mlbb:8'));
    }

    public function test_only_changes_are_saved(): void
    {
        $this->mapped(['mlbb:55', 'mlbb:100']);
        $this->fakeTopix([self::LIST => Http::sequence([
            Http::response(['55' => 0.8, '100' => 0.9]), Http::response(['55' => 0.8, '100' => 0.9]), Http::response(['55' => 0.85, '100' => 0.9]),
        ])]);

        foreach ([2, 0, 1] as $changed) {
            $this->runScope('topix', 'mlbb');
            $this->assertSame([SyncRunStatus::Succeeded, null, 2, $changed], $this->resultOf('mlbb'));
            $this->assertTrue(now()->equalTo($this->product('mlbb:100')->observed_at));
            $this->travel(1)->minutes();
        }

        $last = StockObservation::latest('id')->first();
        $this->assertSame([3, 'cost', '0.8500'], [StockObservation::count(), $last->kind, $last->cost_usd]);
    }

    public function test_the_quantity_is_sampled_every_ten_minutes(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->only('limblox');
        $total = 14500;
        $this->fakeLimblox(['/instant/stock' => function () use (&$total): PromiseInterface {
            return Http::response($this->stock(['totalAvailableRobux' => $total -= 100]));
        }]);

        for ($minute = 0; $minute <= 20; $minute++) {
            $this->dispatchDue();
            $this->travel(1)->minutes();
        }

        $this->assertSame(21, SupplierSyncRun::where('scope', self::POOL)->count());
        $this->assertSame([14400, 13400, 12400], StockObservation::whereBelongsTo($this->product(self::POOL), 'product')->orderBy('id')->pluck('quantity')->all());
        $this->assertSame(12400, $this->product(self::POOL)->quantity);
    }

    /**
     * The supplier says when it has counted. A clock that is ahead does not count.
     */
    public function test_old_data_of_the_supplier_stays_old(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->only('limblox');
        $this->fakeLimblox(['/instant/stock' => Http::sequence([
            Http::response($this->limbloxStock(['asOf' => '2026-12-28T11:40:00.000Z'])),
            Http::response($this->limbloxStock(['asOf' => '2026-12-28T15:00:00.000Z'])),
        ])]);

        $this->dispatchDue();
        $this->assertSame('2026-12-28 11:40:00', $this->product(self::POOL)->observed_at->toDateTimeString());
        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertSame('2026-12-28 12:01:00', $this->product(self::POOL)->observed_at->toDateTimeString());
    }

    public function test_the_scheduler_asks_one_list_of_topix_per_minute_and_each_one_every_half_hour(): void
    {
        $this->fakeTopix();
        $this->fakeStock();
        $asked = fn (): array => array_map(fn ($request): string => $request['game'], $this->requestsTo(self::LIST));

        for ($minute = 0; $minute < 30; $minute++) {
            $this->dispatchDue();
            $this->travel(1)->minutes();
        }
        $this->assertSame(['mlbb', 'freefire_sg', 'robux_viaid', 'roblox'], $asked());
        $this->assertCount(30, $this->requestsTo('/instant/stock'));

        $this->dispatchDue();
        $this->assertSame('mlbb', $asked()[4]);
    }

    /**
     * Decision of the owner: the polling of paid orders comes first.
     */
    public function test_topix_is_not_asked_when_few_questions_are_left(): void
    {
        $this->mapped(['mlbb:55']);
        $this->only('topix');
        $this->fakeTopix();
        $topix = $this->app->make(TopixService::class);
        for ($i = 0; $i < 8; $i++) {
            $topix->getBalance();
        }

        $this->dispatchDue();
        $this->assertSame([SyncRunStatus::Skipped, 'rate_budget'], array_slice($this->resultOf('mlbb'), 0, 2));
        $this->assertSame([StockStatus::Unknown, null], $this->stockOf('mlbb:55'));
        $this->assertCount(0, $this->requestsTo(self::LIST));
        // All 12 questions of the order polling are still there.
        $this->assertSame(12, $topix->remainingQuestions());

        // A skipped run is repeated a minute later.
        $this->travel(61)->seconds();
        $this->dispatchDue();
        $this->assertSame(SyncRunStatus::Succeeded, $this->lastRun('mlbb')->status);
    }

    public function test_a_supplier_that_asked_us_to_wait_is_not_asked(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->only('limblox');
        $this->fakeLimblox(['/instant/stock' => $this->limbloxError('RateLimited', 429, ['retryAfterMs' => 240_000])]);
        $this->dispatchDue();
        $this->assertSame([SyncRunStatus::Failed, 'rate_limited'], array_slice($this->resultOf(self::POOL), 0, 2));

        $this->travel(2)->minutes();
        $this->dispatchDue();
        $this->assertSame([SyncRunStatus::Skipped, 'supplier_asked_to_wait'], array_slice($this->resultOf(self::POOL), 0, 2));
        $this->assertCount(1, $this->requestsTo('/instant/stock'));
    }

    public function test_the_time_between_failed_checks_grows(): void
    {
        $this->fakeLimblox(['/instant/stock' => Http::response('', 503)]);
        $this->only('limblox');

        for ($minute = 0; $minute <= 60; $minute++) {
            $this->dispatchDue();
            $this->travel(1)->minutes();
        }

        $this->assertSame([0, 1, 3, 7, 15, 30, 45, 60], $this->minutesOf(self::POOL));
        // A broken route does not slow down the others.
        $this->assertSame(61, SupplierSyncRun::where('scope', 'gamepass')->count());
        // No key, no question, no alert.
        $this->assertSame(0, SupplierSyncRun::whereRelation('supplier', 'code', 'topix')->count());
    }

    public function test_a_rejected_key_is_tried_once_per_hour(): void
    {
        $this->fakeLimblox(['/instant/stock' => $this->limbloxError('Unauthorized', 401)]);
        $this->only('limblox');

        for ($minute = 0; $minute <= 60; $minute++) {
            $this->dispatchDue();
            $this->travel(1)->minutes();
        }

        $this->assertSame([0, 60], $this->minutesOf(self::POOL));
    }

    public function test_the_job_runs_on_the_low_queue_and_only_once(): void
    {
        Queue::fake();
        $this->dispatchDue(3);

        Queue::assertPushedOn('low', SyncSupplierStockJob::class);
        // One list of Topix and the three routes of LimbLox. The next ones wait until these are done.
        Queue::assertCount(4);
        $job = Queue::pushed(SyncSupplierStockJob::class)->first();
        $this->assertSame([1, 15], [$job->tries, $job->timeout]);
        $this->assertLessThan(config('queue.connections.redis.retry_after'), $job->timeout);
    }

    /**
     * Redis has lost its data, or the worker was killed.
     */
    public function test_a_lost_run_is_replaced_after_five_minutes_and_can_no_longer_write(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->fakeStock();
        Queue::fake();
        $this->dispatchDue();
        $lost = $this->lastRun(self::POOL);
        $this->travel(5)->minutes();
        $this->dispatchDue();
        $this->assertSame($lost->id, $this->lastRun(self::POOL)->id);

        $this->travel(1)->minutes();
        $this->dispatchDue();
        $this->assertNotSame($lost->id, $this->lastRun(self::POOL)->id);
        $this->assertSame([SyncRunStatus::Skipped, 'interrupted'], [$lost->fresh()->status, $lost->fresh()->error_category]);

        $this->sync()->run($lost->id);
        $this->assertCount(0, $this->requestsTo('/instant/stock'));
        $this->assertSame([StockStatus::Unknown, null], $this->stockOf(self::POOL));
    }

    /**
     * The answer comes so late that another run has taken over.
     */
    public function test_a_late_answer_does_not_replace_newer_data(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->only('limblox');
        $this->fakeLimblox(['/instant/stock' => function (): PromiseInterface {
            SupplierSyncRun::query()->update(['status' => SyncRunStatus::Skipped, 'active_key' => null]);

            return Http::response($this->stock());
        }]);

        $this->dispatchDue();

        $this->assertSame([StockStatus::Unknown, null], $this->stockOf(self::POOL));
        $this->assertSame(SyncRunStatus::Skipped, $this->lastRun(self::POOL)->status);
    }

    public function test_a_crashed_job_frees_the_supplier(): void
    {
        Queue::fake();
        $this->dispatchDue();
        $run = $this->lastRun(self::POOL);

        (new SyncSupplierStockJob($run->id))->failed();

        $this->assertSame([SyncRunStatus::Skipped, null], [$run->fresh()->status, $run->fresh()->active_key]);
    }

    public function test_the_button_works_again_after_an_outage_of_the_queue(): void
    {
        config(['queue.default' => 'broken']);
        try {
            $this->sync()->refresh('limblox', User::firstOrFail()->id);
            $this->fail('The queue is down.');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame([SyncRunStatus::Skipped, 'queue_unavailable'], array_slice($this->resultOf(self::POOL), 0, 2));

        config(['queue.default' => 'sync']);
        $this->fakeStock();
        $this->refresh('limblox');
        $this->assertSame(SyncRunStatus::Succeeded, $this->lastRun(self::POOL)->status);
    }

    public function test_no_transaction_is_open_while_the_supplier_is_asked(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->only('limblox');
        $level = DB::transactionLevel();
        $during = null;
        $this->fakeLimblox(['/instant/stock' => function () use (&$during): PromiseInterface {
            $during = DB::transactionLevel();

            return Http::response($this->stock());
        }]);

        $this->dispatchDue();

        $this->assertSame($level, $during);
    }

    public function test_a_product_without_a_package_is_left_alone(): void
    {
        [$package] = $this->mapped(['mlbb:55']);
        $package->delete();
        $this->fakeTopix();

        $this->runScope('topix', 'mlbb');

        $this->assertNull($this->product('mlbb:55')->attempted_at);
    }

    public function test_the_scheduler_only_queues_and_only_when_it_is_switched_on(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->sole(fn (Event $event): bool => $event->description === 'inventory:dispatch-due');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertFalse($event->filtersPass($this->app));
        config(['inventory.sync_enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));

        Queue::fake();
        $event->run($this->app);
        Queue::assertPushed(SyncSupplierStockJob::class, 4);
        Http::assertNothingSent();
    }

    public function test_old_rows_are_deleted(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->only('limblox');
        $this->fakeStock();
        $this->dispatchDue();
        $this->travel(8)->days();
        $this->dispatchDue();

        (new PruneInventoryJob)->handle($this->sync());
        $this->assertSame([1, 1], [SupplierSyncRun::where('scope', self::POOL)->count(), StockObservation::whereBelongsTo($this->product(self::POOL), 'product')->count()]);

        $this->travel(90)->days();
        (new PruneInventoryJob)->handle($this->sync());
        $this->assertSame([0, 0], [SupplierSyncRun::count(), StockObservation::count()]);
        // What we know now stays.
        $this->assertSame(1, SupplierProduct::where('product_code', self::POOL)->where('quantity', 14500)->count());
    }

    public function test_mock_mode_invents_a_stock_and_asks_nobody(): void
    {
        $this->mapped(['mlbb:55', 'robux_viaid:100']);
        config(['services.mode' => 'mock', 'services.topix.api_key' => null, 'services.limblox.api_key' => null]);

        $this->dispatchDue(4);

        $this->assertSame([StockStatus::Unknown, 'listed'], $this->stockOf('mlbb:55'));
        $this->assertSame('shared_pool', $this->stockOf(self::POOL)[1]);
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function stock(array $changes = []): array
    {
        return $this->limbloxStock(['asOf' => now()->toIso8601ZuluString(), ...$changes]);
    }

    /**
     * The scheduler does not ask a supplier without a key.
     */
    private function only(string $supplier): void
    {
        config(['services.'.($supplier === 'topix' ? 'limblox' : 'topix').'.api_key' => null]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function fakeStock(array $changes = []): void
    {
        $this->fakeLimblox(['/instant/stock' => fn (): PromiseInterface => Http::response($this->stock($changes))]);
    }

    private function refresh(string $supplier): void
    {
        $this->sync()->refresh($supplier, User::firstOrFail()->id);
    }

    /**
     * Runs one question now, whatever is due.
     */
    private function runScope(string $supplier, string $scope): void
    {
        $run = SupplierSyncRun::create([
            'supplier_id' => DB::table('suppliers')->where('code', $supplier)->value('id'), 'scope' => $scope, 'status' => SyncRunStatus::Queued,
        ]);
        $this->sync()->run($run->id);
    }

    /**
     * @return array{SyncRunStatus, string|null, int|null, int|null}
     */
    private function resultOf(string $scope): array
    {
        $run = $this->lastRun($scope);

        return [$run->status, $run->error_category, $run->products_seen, $run->products_changed];
    }

    /**
     * @return list<int> the minutes after 12:00 at which the supplier was asked
     */
    private function minutesOf(string $scope): array
    {
        return SupplierSyncRun::where('scope', $scope)->orderBy('id')->get()
            ->map(fn (SupplierSyncRun $run): int => (int) $run->started_at->diffInMinutes('2026-12-28 12:00:00', true))->all();
    }
}
