<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RobuxRoutesMigrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * After a rollback the stock of the routes is still there. The sale of a new route must not start by itself then.
     */
    public function test_the_new_routes_are_stopped_also_when_the_migration_runs_again(): void
    {
        $migration = require database_path('migrations/2026_12_31_100000_add_robux_routes_and_supplier_balances.php');
        $paused = fn (): array => SupplierProduct::where('is_shared_pool', true)->orderBy('id')->pluck('is_paused', 'product_code')->all();
        $this->assertSame($expected = ['instant_transfer' => false, 'group_payout' => true, 'gamepass' => true], $paused());
        SupplierProduct::query()->update(['is_paused' => false]);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('orders', 'gamepass_id'));
        $this->assertFalse(Schema::hasColumn('supplier_products', 'is_paused'));
        $migration->up();

        $this->assertSame($expected, $paused());
    }
}
