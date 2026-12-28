<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\AlertType;
use App\Enums\DeliveryStatus;
use App\Enums\StockStatus;
use App\Jobs\DeliverAlertNotificationJob;
use App\Models\InventoryAlert;
use App\Models\NotificationDelivery;
use App\Models\SupplierProduct;
use App\Services\Alerts\AlertOutbox;
use App\Services\Alerts\InventoryAlertService;
use App\Services\Notification\TelegramService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakesTopix;
use Tests\Support\RacesProcesses;
use Tests\Support\SyncsStock;
use Tests\TestCase;

/**
 * Real processes with MySQL and Redis (RACE_STORE=redis) or the database queue. Runs only with a copy of phpunit.xml that
 * has DB_CONNECTION=mysql.
 */
class AlertOutboxRaceTest extends TestCase
{
    use DatabaseMigrations, FakesTopix, RacesProcesses, SyncsStock;

    private const int PROCESSES = 6;

    private string $store;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL and pcntl.');
        }
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        $this->store = getenv('RACE_STORE') ?: 'database';
        config([
            'queue.default' => $this->store,
            'cache.default' => $this->store,
            'database.redis.options.prefix' => 'race-'.Str::random(12).'-',
            'services.telegram.driver' => 'real',
            'services.telegram.bot_token' => 'race-bot-token',
            'services.telegram.admin_chat_id' => '42',
            'inventory.alerts.cooldown_minutes' => 60,
        ]);
        $this->app->forgetInstance('redis');
    }

    /**
     * Six processes report the same out-of-stock product at the same moment. Only one open alert and one Telegram message.
     */
    public function test_concurrent_identical_observations_make_one_open_alert(): void
    {
        $this->mapped(['robux_viaid:100']);
        $productId = SupplierProduct::where('product_code', 'instant_transfer')->value('id');
        $report = function () use ($productId): int {
            $product = SupplierProduct::findOrFail($productId);
            app(InventoryAlertService::class)->recordStockTransitions([[
                'product' => $product, 'previous' => StockStatus::InStock, 'previous_reason' => 'shared_pool',
                'status' => StockStatus::OutOfStock, 'reason' => 'shared_pool',
            ]]);

            return 1;
        };

        foreach (range(1, 3) as $round) {
            $answers = $this->race(array_fill(0, self::PROCESSES, $report));

            $this->assertSame(array_fill(0, self::PROCESSES, 1), $answers, "Round {$round}");
            $this->assertSame(1, InventoryAlert::count(), "Round {$round}: ".InventoryAlert::get(['id', 'open_key', 'status', 'created_at'])->toJson());
            $alert = InventoryAlert::sole();
            $this->assertSame([AlertType::OutOfStock, AlertStatus::Open, "stock:{$productId}"], [$alert->type, $alert->status, $alert->open_key]);
            $this->assertSame(1, NotificationDelivery::count(), "Round {$round}");
            $this->assertSame(DeliveryStatus::Pending, NotificationDelivery::sole()->status);
            $this->assertSame(1, Queue::connection($this->store)->size('default'), "Round {$round}");

            // Clean up for the next round. Only the test database.
            DB::table('notification_deliveries')->delete();
            DB::table('inventory_alerts')->delete();
            Queue::connection($this->store)->clear('default');
        }
    }

    /**
     * A worker gets the delivery, starts the Telegram request and is killed before any answer. The row stays PENDING and
     * the one-minute sweep sends it again once the lock is free.
     */
    public function test_a_worker_killed_before_telegram_answers_is_repaired_by_the_sweep(): void
    {
        $this->mapped(['robux_viaid:100']);
        $product = SupplierProduct::where('product_code', 'instant_transfer')->sole();
        $alert = InventoryAlert::create([
            'type' => AlertType::OutOfStock,
            'severity' => AlertSeverity::High,
            'status' => AlertStatus::Open,
            'open_key' => "stock:{$product->id}",
            'supplier_id' => $product->supplier_id,
            'supplier_product_id' => $product->id,
            'context' => ['supplier' => 'limblox', 'product_code' => 'instant_transfer', 'status' => 'OUT_OF_STOCK', 'quantity' => 0],
            'detected_at' => now(),
            'last_seen_at' => now(),
            'last_notified_at' => now(),
        ]);
        $delivery = NotificationDelivery::create([
            'inventory_alert_id' => $alert->id,
            'channel' => 'telegram',
            'status' => DeliveryStatus::Pending,
            'attempts' => 0,
            'next_attempt_at' => now()->subMinute(),
        ]);
        $kill = true;
        Http::fake(['api.telegram.org/*' => function () use (&$kill) {
            if ($kill) {
                $this->stop();
            }

            return Factory::response(['ok' => true]);
        }]);

        $answers = $this->race([function () use ($delivery): int {
            (new DeliverAlertNotificationJob($delivery->id))->handle(app(TelegramService::class), app(AlertOutbox::class));

            return 1;
        }]);

        $this->assertSame([null], $answers);
        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Pending, 0], [$delivery->status, $delivery->attempts]);
        $this->assertSame(0, Queue::connection($this->store)->size('default'));
        $kill = false;

        // The worker is gone. Its lock runs out, and the next sweep finds the pending row.
        Cache::store($this->store)->lock("alert-delivery:{$delivery->id}", 40)->forceRelease();
        $this->travel(2)->minutes();

        $this->assertSame(1, app(AlertOutbox::class)->queueDue());
        $this->assertSame(1, Queue::connection($this->store)->size('default'));
        app(Kernel::class)->call('queue:work', ['connection' => $this->store, '--once' => true, '--queue' => 'default', '--sleep' => 0]);

        $delivery->refresh();
        $this->assertSame(DeliveryStatus::Delivered, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertNull($delivery->last_error);
        $this->assertSame(AlertStatus::Open, $alert->fresh()->status);
    }

    /**
     * The process that saved the alert is killed before it queues the Telegram job. A minute later the sweep does.
     */
    public function test_an_alert_saved_without_a_queued_job_is_sent_by_the_sweep(): void
    {
        Http::fake(['api.telegram.org/*' => Factory::response(['ok' => true])]);
        $this->mapped(['robux_viaid:100']);
        $product = SupplierProduct::where('product_code', 'instant_transfer')->sole();
        $alert = InventoryAlert::create([
            'type' => AlertType::SupplierDegraded,
            'severity' => AlertSeverity::High,
            'status' => AlertStatus::Open,
            'open_key' => "supplier_health:{$product->supplier_id}",
            'supplier_id' => $product->supplier_id,
            'context' => ['supplier' => 'limblox', 'health' => 'DEGRADED', 'previous_health' => 'HEALTHY'],
            'detected_at' => now(),
            'last_seen_at' => now(),
            'last_notified_at' => now(),
        ]);
        // Written in the same transaction, as InventoryAlertService does, but killed before the dispatch.
        $delivery = DB::transaction(fn (): NotificationDelivery => app(AlertOutbox::class)->enqueue($alert));
        $this->assertSame(0, Queue::connection($this->store)->size('default'));

        $this->travel(1)->minute();
        $this->assertSame(1, app(AlertOutbox::class)->queueDue());
        app(Kernel::class)->call('queue:work', ['connection' => $this->store, '--once' => true, '--queue' => 'default', '--sleep' => 0]);

        $this->assertSame(DeliveryStatus::Delivered, $delivery->fresh()->status);
        $this->assertSame(1, $delivery->fresh()->attempts);
        Http::assertSentCount(1);
    }
}
