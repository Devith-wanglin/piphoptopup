<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\StockStatus;
use App\Enums\SyncRunStatus;
use App\Exceptions\SyncInProgressException;
use App\Models\PackageSupplierMapping;
use App\Models\StockObservation;
use App\Models\SupplierSyncRun;
use App\Models\User;
use App\Services\Inventory\SupplierMappingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RacesProcesses;
use Tests\Support\SyncsStock;
use Tests\TestCase;

/**
 * Real processes with the row locks of MySQL. SQLite has none, so this only runs with a copy of phpunit.xml that has
 * DB_CONNECTION=mysql.
 */
class StockSyncRaceTest extends TestCase
{
    use DatabaseMigrations, FakesLimblox, FakesTopix, RacesProcesses, SyncsStock;

    private const int ROUNDS = 12;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL and pcntl.');
        }
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
    }

    /**
     * Four admins press the button while the scheduler comes.
     */
    public function test_only_one_check_of_a_supplier_is_open(): void
    {
        $adminId = User::firstOrFail()->id;
        Queue::fake();
        $press = function () use ($adminId): int {
            try {
                return count($this->sync()->refresh('topix', $adminId));
            } catch (SyncInProgressException) {
                return 0;
            }
        };
        $schedule = function (): int {
            $this->sync()->dispatchDue();

            return -1;
        };

        foreach (range(1, self::ROUNDS) as $ignored) {
            DB::table('supplier_sync_runs')->delete();
            $answers = $this->race([$press, $press, $press, $press, $schedule]);

            $this->assertSame(-1, $answers[4]);
            $this->assertNotContains(null, $answers);
            $open = SupplierSyncRun::whereNotNull('active_key')->whereRelation('supplier', 'code', 'topix')->pluck('scope');
            $this->assertSame($open->unique()->count(), $open->count());
            // Either one admin has started all four lists, or the scheduler was faster with one of them.
            $this->assertSame($open->count() === 4 ? [0, 0, 0, 4] : [0, 0, 0, 0], collect($answers)->take(4)->sort()->values()->all());
            $this->assertContains($open->count(), [1, 4]);
        }
    }

    /**
     * Redis can give a job to a second worker.
     */
    public function test_a_run_asks_the_supplier_once(): void
    {
        $this->mapped(['robux_viaid:100']);
        $file = tempnam(sys_get_temp_dir(), 'race');
        $this->fakeLimblox(['/instant/stock' => function () use ($file) {
            file_put_contents($file, '1', FILE_APPEND | LOCK_EX);
            usleep(20_000);

            return Http::response($this->limbloxStock());
        }]);

        foreach (range(1, self::ROUNDS) as $round) {
            $run = SupplierSyncRun::create(['supplier_id' => $this->supplierId('limblox'), 'scope' => 'instant_transfer', 'status' => SyncRunStatus::Queued]);
            $work = function () use ($run): int {
                $this->sync()->run($run->id);

                return 1;
            };
            $this->race([$work, $work, $work]);

            clearstatcache();
            $this->assertSame($round, filesize($file));
            $this->assertSame(SyncRunStatus::Succeeded, $run->fresh()->status);
        }

        $this->assertSame(1, StockObservation::count());
        unlink($file);
    }

    /**
     * An admin adds packages while a price list is saved.
     */
    public function test_new_mappings_and_a_price_list_do_not_block_each_other(): void
    {
        $this->fakeTopix(['/topix_api_denominations' => Http::response(array_fill_keys(range(1, 400), 1.5))]);

        foreach (range(1, self::ROUNDS) as $round) {
            $first = ($round - 1) * 6 + 1;
            $this->mapped(array_map(fn (int $i): string => "mlbb:{$i}", range($first, $first + 2)));
            $packages = array_map(fn (int $i) => $this->topixPackage("mlbb:{$i}"), range($first + 3, $first + 5));
            $run = SupplierSyncRun::create(['supplier_id' => $this->supplierId('topix'), 'scope' => 'mlbb', 'status' => SyncRunStatus::Queued]);

            $answers = $this->race([
                function () use ($run): int {
                    $this->sync()->run($run->id);

                    return 1;
                },
                ...array_map(fn ($package) => function () use ($package): int {
                    app(SupplierMappingService::class)->syncPackage($package);

                    return 1;
                }, $packages),
            ]);

            $this->assertSame([1, 1, 1, 1], $answers);
            $this->assertSame(SyncRunStatus::Succeeded, $run->fresh()->status);
            $this->assertSame([StockStatus::Unknown, 'listed'], $this->stockOf("mlbb:{$first}"));
        }

        $this->assertSame(self::ROUNDS * 6, PackageSupplierMapping::count());
    }

    private function supplierId(string $code): int
    {
        return DB::table('suppliers')->where('code', $code)->value('id');
    }
}
