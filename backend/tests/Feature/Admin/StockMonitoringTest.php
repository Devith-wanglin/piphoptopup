<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\SyncRunStatus;
use App\Jobs\SyncSupplierStockJob;
use App\Models\Supplier;
use App\Models\SupplierSyncRun;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\SyncsStock;
use Tests\TestCase;

class StockMonitoringTest extends TestCase
{
    use FakesLimblox, FakesTopix, RefreshDatabase, SyncsStock;

    private const string URL = '/api/admin/inventory';

    private int $total = 14500;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        $this->travelTo('2026-12-28 12:00:00');
        $this->fakeTopix();
        $this->fakeLimblox(['/instant/stock' => fn (): PromiseInterface => Http::response($this->limbloxStock([
            'asOf' => now()->toIso8601ZuluString(), 'totalAvailableRobux' => $this->total, 'maxSingleOrderRobux' => min(300, $this->total),
        ]))]);
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_the_summary_keeps_health_and_stock_apart(): void
    {
        $this->mapped(['mlbb:55', 'mlbb:86', 'robux_viaid:100']);
        $this->getJson(self::URL.'/summary')->assertStatus(200)
            ->assertJsonPath('data.is_automatic', false)
            ->assertJsonPath('data.suppliers.1.health', 'UNKNOWN')
            ->assertJsonPath('data.suppliers.1.last_attempt_at', null)
            ->assertJsonPath('data.suppliers.1.stale', 1);

        $this->total = 0;
        $this->dispatchDue();

        // The API works well, and says that nothing is left.
        $this->getJson(self::URL.'/summary')
            ->assertJsonPath('data.suppliers.0.health', 'HEALTHY')
            ->assertJsonPath('data.suppliers.0.counts', $this->counts(outOfStock: 1, unknown: 2))
            ->assertJsonPath('data.suppliers.0.pool', null)
            // The list of Robux at Topix was not read yet.
            ->assertJsonPath('data.suppliers.0.stale', 1)
            ->assertJsonPath('data.suppliers.1.health', 'HEALTHY')
            ->assertJsonPath('data.suppliers.1.counts', $this->counts(outOfStock: 1))
            ->assertJsonPath('data.suppliers.1.last_success_at', '2026-12-28T12:00:00Z')
            ->assertJsonPath('data.suppliers.1.is_syncing', false)
            ->assertJsonPath('data.suppliers.1.pool.quantity', 0)
            ->assertJsonPath('data.suppliers.1.pool.low_stock', 5000)
            ->assertJsonPath('data.suppliers.1.pool.is_stale', false)
            // The other routes have a stock of their own, also before there is a package.
            ->assertJsonPath('data.suppliers.1.pools.*.route', ['instant_transfer', 'group_payout', 'gamepass'])
            ->assertJsonPath('data.suppliers.1.pools.*.is_paused', [false, true, true])
            ->assertJsonPath('data.suppliers.1.pools.*.quantity', [0, 122426, null])
            ->assertJsonPath('data.suppliers.1.pools.*.max_per_order', [0, 50000, 14206])
            ->assertJsonPath('data.suppliers.1.pools.*.cost_usd', ['5.8000', '8.0000', '8.5700']);

        $this->travel(6)->minutes();
        $this->getJson(self::URL.'/summary')
            ->assertJsonPath('data.suppliers.0.health', 'HEALTHY')
            ->assertJsonPath('data.suppliers.1.health', 'UNKNOWN')
            ->assertJsonPath('data.suppliers.1.pool.is_stale', true)
            ->assertJsonPath('data.suppliers.1.pools.*.is_stale', [true, true, true]);
    }

    /**
     * @param  list<array{string, SyncRunStatus, 2?: string}>  $runs  oldest first: scope, status and category
     */
    #[DataProvider('healths')]
    public function test_the_checks_decide_the_health(string $supplier, array $runs, string $health): void
    {
        foreach ($runs as [$scope, $status, $category]) {
            $this->createRun($supplier, $scope, $status, ['error_category' => $category]);
        }

        $summary = collect($this->getJson(self::URL.'/summary')->json('data.suppliers'))->firstWhere('code', $supplier);
        $this->assertSame($health, $summary['health']);
    }

    /**
     * @return array<string, array{string, list<array{string, SyncRunStatus, string|null}>, string}>
     */
    public static function healths(): array
    {
        [$good, $bad, $skipped] = [SyncRunStatus::Succeeded, SyncRunStatus::Failed, SyncRunStatus::Skipped];
        $pool = 'instant_transfer';

        return [
            'one failure' => ['limblox', [[$pool, $good, null], [$pool, $bad, 'timeout']], 'DEGRADED'],
            'three failures' => ['limblox', [[$pool, $good, null], ...array_fill(0, 3, [$pool, $bad, 'timeout'])], 'UNAVAILABLE'],
            'a rejected key' => ['limblox', [[$pool, $good, null], [$pool, $bad, 'rejected_key']], 'UNAVAILABLE'],
            'it works again' => ['limblox', [...array_fill(0, 3, [$pool, $bad, 'timeout']), [$pool, $good, null]], 'HEALTHY'],
            'a skipped run says nothing' => ['limblox', [[$pool, $good, null], ...array_fill(0, 3, [$pool, $skipped, 'interrupted'])], 'HEALTHY'],
            'one of the lists fails' => ['topix', [['mlbb', $bad, 'server_error'], ['roblox', $good, null]], 'DEGRADED'],
        ];
    }

    public function test_an_outage_stays_visible_until_the_next_check(): void
    {
        array_map(fn () => $this->createRun('limblox', 'instant_transfer', SyncRunStatus::Failed, ['error_category' => 'timeout']), range(1, 3));

        $this->travel(15)->minutes();
        $this->getJson(self::URL.'/summary')->assertJsonPath('data.suppliers.1.health', 'UNAVAILABLE')->assertJsonPath('data.suppliers.1.last_error', 'timeout');
        $this->travel(2)->hours();
        $this->getJson(self::URL.'/summary')->assertJsonPath('data.suppliers.1.health', 'UNKNOWN');
    }

    public function test_the_items_have_the_shared_pool_and_never_a_number_of_packages(): void
    {
        [$small, $large] = $this->mapped(['robux_viaid:100', 'robux_viaid:500']);
        $this->dispatchDue();

        $items = $this->getJson(self::URL.'/items?supplier=limblox')->assertStatus(200)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.package.id', $small->id)
            ->assertJsonPath('data.1.package.id', $large->id)
            ->json('data');

        foreach ($items as $item) {
            $this->assertSame([true, 14500, 'IN_STOCK', '5.8000', false], [
                $item['is_shared_pool'], $item['quantity'], $item['status'], $item['cost_usd'], $item['is_stale'],
            ]);
        }
        // The pool fills orders of at most 300 Robux now.
        $this->assertSame([false, true], array_column($items, 'exceeds_pool'));
    }

    public function test_the_items_are_filtered_and_paged_by_the_server(): void
    {
        $this->mapped(['mlbb:55', 'mlbb:86', 'robux_viaid:100']);
        $this->dispatchDue();
        $codes = fn (string $query): array => array_column($this->getJson(self::URL."/items?{$query}")->assertStatus(200)->json('data'), 'product_code');

        // Problems come first.
        $this->assertSame(['mlbb:86', 'mlbb:55', 'robux_viaid:100', 'instant_transfer'], $codes(''));
        $this->assertSame(['mlbb:86'], $codes('status=OUT_OF_STOCK'));
        $this->assertSame(['robux_viaid:100'], $codes('freshness=stale'));
        $this->assertSame(['mlbb:86', 'mlbb:55', 'instant_transfer'], $codes('freshness=fresh'));
        $this->assertSame(['robux_viaid:100', 'instant_transfer'], $codes('game=roblox'));
        $this->assertSame(['mlbb:55'], $codes('q=lbb:5'));
        $this->assertSame(['robux_viaid:100', 'instant_transfer'], $codes('q=Package%20robux'));
        $this->assertSame(['instant_transfer'], $codes('q=viaid&supplier=limblox'));
        $this->assertSame([], $codes('q=%27%20or%201%3D1'));
        $this->getJson(self::URL.'/items?per_page=3&page=2')->assertJsonCount(1, 'data')
            ->assertJsonPath('meta', ['current_page' => 2, 'per_page' => 3, 'total' => 4, 'last_page' => 2]);
    }

    public function test_the_history_shows_changes_and_leaves_the_samples_out(): void
    {
        $this->mapped(['mlbb:55', 'robux_viaid:100', 'robux_viaid:500']);
        $this->dispatchDue();
        $this->travel(11)->minutes();
        $this->total = 12000;
        $this->dispatchDue();
        $this->travel(1)->days();
        $this->total = 3000;
        $this->dispatchDue();

        $this->getJson(self::URL.'/history?supplier=limblox&q=instant_transfer')->assertStatus(200)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.previous_status', 'IN_STOCK')
            ->assertJsonPath('data.0.status', 'LOW_STOCK')
            ->assertJsonPath('data.0.quantity', 3000)
            ->assertJsonPath('data.0.packages', ['Package robux_viaid:100', 'Package robux_viaid:500'])
            ->assertJsonPath('data.1.quantity', 14500);
        $this->getJson(self::URL.'/history?q=robux_viaid:500&status=LOW_STOCK')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'/history?from=2026-12-29&supplier=limblox')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'/history?to=2026-12-28&supplier=limblox&q=instant_transfer')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'/history?per_page=1&page=2')->assertJsonCount(1, 'data')->assertJsonPath('meta.per_page', 1);
    }

    public function test_the_trends_have_a_gap_for_a_failed_check(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->dispatchDue();
        $this->travel(26)->hours();
        config(['services.topix.api_key' => null]);
        // The first fake wins, so the old answer is replaced here.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->fakeLimblox(['/instant/stock' => Http::response('', 503)]);
        $this->dispatchDue();
        // Only one route for the numbers below.
        SupplierSyncRun::whereIn('scope', ['group_payout', 'gamepass'])->delete();

        $trends = $this->getJson(self::URL.'/trends?range=24h')->assertStatus(200)->json('data');

        $this->assertSame(5000, $trends['low_stock']);
        $this->assertSame([
            ['at' => '2026-12-28T14:00:00Z', 'quantity' => 14500],
            ['at' => '2026-12-29T14:00:00Z', 'quantity' => null],
        ], $trends['pool']);
        $this->assertCount(25, $trends['checks']);
        $this->assertSame(['at' => '2026-12-28T14:00:00Z', 'topix' => $none = ['checks' => 0, 'failed' => 0, 'latency_ms' => null], 'limblox' => $none], $trends['checks'][0]);
        $this->assertSame(['checks' => 1, 'failed' => 1, 'latency_ms' => null], $trends['checks'][24]['limblox']);

        $week = $this->getJson(self::URL.'/trends?range=7d')->json('data.checks');
        $this->assertCount(29, $week);
        $this->assertSame([2, 1], [array_sum(array_column(array_column($week, 'limblox'), 'checks')), array_sum(array_column(array_column($week, 'topix'), 'checks'))]);
    }

    public function test_the_average_leaves_failed_checks_out(): void
    {
        foreach ([[100, SyncRunStatus::Succeeded], [300, SyncRunStatus::Succeeded], [9000, SyncRunStatus::Failed]] as [$latency, $status]) {
            $this->createRun('topix', 'mlbb', $status, ['latency_ms' => $latency]);
        }

        $checks = $this->getJson(self::URL.'/trends')->json('data.checks');
        $this->assertSame(['checks' => 3, 'failed' => 1, 'latency_ms' => 200], end($checks)['topix']);
    }

    public function test_an_admin_refreshes_and_reads_the_real_result(): void
    {
        $this->mapped(['mlbb:55']);

        $runs = $this->postJson('/api/admin/suppliers/topix/refresh')->assertStatus(202)->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.status', 'queued')->assertJsonPath('data.0.is_manual', true)->json('data');

        $query = http_build_query(['ids' => array_column($runs, 'id')]);
        $results = $this->getJson("/api/admin/suppliers/topix/runs?{$query}")->assertStatus(200)->assertJsonCount(4, 'data')->json('data');
        $this->assertSame(['succeeded'], array_values(array_unique(array_column($results, 'status'))));
        // Runs of another supplier are not mixed in.
        $this->getJson("/api/admin/suppliers/limblox/runs?{$query}")->assertJsonCount(0, 'data');
    }

    public function test_the_button_cannot_start_a_second_check(): void
    {
        Queue::fake();
        $this->postJson('/api/admin/suppliers/topix/refresh')->assertStatus(202);
        $this->getJson(self::URL.'/summary')->assertJsonPath('data.suppliers.0.is_syncing', true)->assertJsonPath('data.suppliers.1.is_syncing', false);

        // Once per minute and supplier, for all admins together.
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson('/api/admin/suppliers/topix/refresh')->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error.code', 'RATE_LIMITED');
        $this->postJson('/api/admin/suppliers/limblox/refresh')->assertStatus(202);

        $this->travel(61)->seconds();
        $this->postJson('/api/admin/suppliers/topix/refresh')->assertStatus(409)->assertJsonPath('error.code', 'SYNC_IN_PROGRESS');
        // Four lists of Topix and three routes of LimbLox.
        Queue::assertPushed(SyncSupplierStockJob::class, 7);
    }

    public function test_it_rejects_wrong_questions(): void
    {
        foreach (['items?status=SOLD', 'items?supplier=nexus', 'items?freshness=old', 'items?per_page=101', 'items?q='.str_repeat('a', 101),
            'history?from=28-12-2026', 'history?from=2026-12-28&to=2026-12-27', 'trends?range=1y'] as $query) {
            $this->getJson(self::URL.'/'.$query)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        }
        $this->getJson('/api/admin/suppliers/topix/runs?ids[]=x')->assertStatus(400);
        $this->getJson('/api/admin/suppliers/nexus/runs')->assertStatus(404)->assertJsonPath('error.code', 'SUPPLIER_NOT_FOUND');
        $this->postJson('/api/admin/suppliers/nexus/refresh')->assertStatus(404)->assertJsonPath('error.code', 'SUPPLIER_NOT_FOUND');
    }

    /**
     * Customers see nothing of this before Phase 4.
     */
    public function test_a_sold_out_product_changes_nothing_for_customers_yet(): void
    {
        [$package] = $this->mapped(['mlbb:86']);
        $before = $this->getJson('/api/packages?game=mlbb')->json();
        $this->dispatchDue();

        $this->assertSame('OUT_OF_STOCK', $this->product('mlbb:86')->stock_status->value);
        $this->assertSame($before, $this->getJson('/api/packages?game=mlbb')->json());
        $this->assertTrue($package->fresh()->is_active);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function createRun(string $supplier, string $scope, SyncRunStatus $status, array $columns = []): void
    {
        SupplierSyncRun::create([
            'supplier_id' => Supplier::where('code', $supplier)->value('id'), 'scope' => $scope, 'status' => $status,
            'started_at' => now(), 'finished_at' => now(), ...$columns,
        ]);
    }

    /**
     * @return list<array{status: string, total: int}>
     */
    private function counts(int $outOfStock = 0, int $unknown = 0): array
    {
        return array_map(fn (string $status, int $total): array => ['status' => $status, 'total' => $total], [
            'IN_STOCK', 'LOW_STOCK', 'OUT_OF_STOCK', 'UNKNOWN', 'API_ERROR',
        ], [0, 0, $outOfStock, $unknown, 0]);
    }
}
