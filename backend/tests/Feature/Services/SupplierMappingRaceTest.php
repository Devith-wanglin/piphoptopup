<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\MappingState;
use App\Exceptions\MappingOutdatedException;
use App\Models\AdminAuditLog;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Models\User;
use App\Services\Admin\AdminPackageService;
use App\Services\Inventory\SupplierMappingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakesTopix;
use Tests\Support\RacesProcesses;
use Tests\TestCase;

/**
 * Real processes with the row locks of MySQL. SQLite has none, so this only runs with a copy of phpunit.xml that has
 * DB_CONNECTION=mysql.
 */
class SupplierMappingRaceTest extends TestCase
{
    use DatabaseMigrations, FakesTopix, RacesProcesses;

    private const int ROUNDS = 15;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL and pcntl.');
        }
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * All packages need the same pool of LimbLox, which nobody has saved yet.
     */
    public function test_packages_that_are_mapped_at_the_same_time_share_one_pool(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            DB::table('package_supplier_mappings')->delete();
            DB::table('supplier_products')->delete();
            $packages = array_map(fn (int $i): Package => $this->topixPackage('robux_viaid:'.($round * 10 + $i)), range(1, 6));

            $answers = $this->race(array_map(fn (Package $package) => function () use ($package): int {
                app(SupplierMappingService::class)->syncPackage($package);

                return 1;
            }, $packages));

            $this->assertSame(array_fill(0, 6, 1), $answers);
            $this->assertSame([12, 7], [PackageSupplierMapping::count(), DB::table('supplier_products')->count()]);
        }
    }

    public function test_the_same_package_is_mapped_once(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $package = $this->topixPackage("robux_viaid:{$round}00");
            $map = function () use ($package): int {
                app(SupplierMappingService::class)->syncPackage($package);

                return 1;
            };

            $this->assertSame([1, 1, 1, 1], $this->race([$map, $map, $map, $map]));
            $this->assertSame(2, $package->supplierMappings()->count());
        }
    }

    /**
     * One admin verifies 100 Robux while another one changes the package to 200 Robux. In every order, 200 Robux are never
     * verified, because nobody has checked them.
     */
    public function test_nobody_verifies_a_product_that_another_admin_is_replacing(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();

        foreach (range(1, self::ROUNDS) as $round) {
            $package = $this->topixPackage('robux_viaid:100');
            app(SupplierMappingService::class)->syncPackage($package);
            $mapping = $package->supplierMappings()->whereRelation('supplier', 'code', 'limblox')->sole();

            [$verified, $changed] = $this->race([
                function () use ($mapping, $admin, $round): int {
                    usleep(random_int(0, 4) * 1000);
                    try {
                        app(SupplierMappingService::class)->update($mapping->id, $admin->id, MappingState::Verified, 'robux_viaid:100', null, "Round {$round}");

                        return 200;
                    } catch (MappingOutdatedException) {
                        return 409;
                    }
                },
                function () use ($package): int {
                    // Loading the first process takes a little longer, so that both orders happen.
                    usleep(random_int(0, 12) * 1000);
                    app(AdminPackageService::class)->update((string) $package->id, ['primary_sku' => 'robux_viaid:200']);

                    return 200;
                },
            ]);

            $this->assertContains($verified, [200, 409]);
            $this->assertSame(200, $changed);
            $mapping->refresh();
            $this->assertSame([MappingState::Unverified, 200, null, null], [$mapping->state, $mapping->pool_units, $mapping->verified_at, $mapping->note]);
            $this->assertSame(
                $verified === 200 ? 1 : 0,
                AdminAuditLog::where('action', 'mapping.updated')->where('subject_id', $mapping->id)->count(),
            );
        }
    }
}
