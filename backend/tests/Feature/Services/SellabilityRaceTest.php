<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Enums\StockStatus;
use App\Jobs\FulfillOrderJob;
use App\Models\Order;
use App\Models\SupplierProduct;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\GuardsStock;
use Tests\Support\RacesProcesses;
use Tests\TestCase;

/**
 * Real processes with the row locks of MySQL. SQLite has none, so this only runs with a copy of phpunit.xml that has
 * DB_CONNECTION=mysql.
 */
class SellabilityRaceTest extends TestCase
{
    use CreatesOrders, DatabaseMigrations, FakesLimblox, FakesTopix, GuardsStock, RacesProcesses;

    private const int ROUNDS = 4;

    private string $store;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL and pcntl.');
        }
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        config(['inventory.guard' => 'enforce']);
        $this->useTopix();
    }

    private function useStore(): void
    {
        $this->store = getenv('RACE_STORE') ?: 'database';
        config([
            'queue.default' => $this->store,
            'cache.default' => $this->store,
            'database.redis.options.prefix' => 'race-'.Str::random(12).'-',
        ]);
        $this->app->forgetInstance('redis');
        // The jobs must really arrive in the queue.
        Bus::swap(Bus::getFacadeRoot()->dispatcher);
    }

    /**
     * Two workers take the same paid order while the product is out of stock. Neither sends it to the supplier, and
     * the order waits for an admin.
     */
    public function test_two_workers_never_send_a_paid_out_of_stock_order(): void
    {
        $this->useStore();
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::OutOfStock, 'not_listed');
        $order = $this->createOrder(['status' => OrderStatus::Paid, 'paid_at' => now()], $package);
        FulfillOrderJob::dispatch($order);

        $work = function (): int {
            app(Kernel::class)->call('queue:work', ['connection' => $this->store, '--once' => true, '--queue' => 'high', '--sleep' => 0]);

            return 0;
        };

        $this->assertSame([0, 0], $this->race([$work, $work]));

        $order->refresh();
        $this->assertSame([OrderStatus::ManualReview, 'out_of_stock', null, null], [
            $order->status, $order->failure_reason, $order->fulfillment_supplier, $order->fulfillment_ref,
        ]);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        // The one message to the admin about this failed order.
        $this->assertSame(1, Queue::connection($this->store)->size('default'));
    }

    /**
     * Two customers pay at the same moment while a stock sync writes the new status. Every answer is a sale or out of
     * stock, never an error of the database, and every order that was saved is a real one.
     */
    public function test_checkouts_and_a_stock_change_never_deadlock_or_save_a_blocked_order(): void
    {
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $checkout = function () use ($package): int {
            usleep(random_int(0, 15) * 1000);

            return $this->postJson('/api/orders', [
                'game' => 'mlbb', 'package_id' => $package->id, 'player_id' => '123456789', 'zone_id' => '1234',
            ])->status();
        };
        $change = function (): int {
            usleep(random_int(0, 15) * 1000);
            SupplierProduct::where('product_code', 'mlbb:55')->update([
                'stock_status' => StockStatus::OutOfStock->value, 'stock_reason' => 'not_listed', 'observed_at' => now(),
            ]);

            return 1;
        };
        foreach (range(1, self::ROUNDS) as $round) {
            $this->setStock('mlbb:55', StockStatus::Unknown, 'listed');
            $before = Order::count();

            [$first, $second, $changed] = $this->race([$checkout, $checkout, $change]);

            $this->assertSame(1, $changed);
            $this->assertContains($first, [201, 409], "Round {$round}");
            $this->assertContains($second, [201, 409], "Round {$round}");
            $saved = Order::count() - $before;
            $this->assertSame(($first === 201 ? 1 : 0) + ($second === 201 ? 1 : 0), $saved);
            $this->assertSame(0, Order::where('status', '!=', OrderStatus::PendingPayment->value)->count());
        }
    }
}
