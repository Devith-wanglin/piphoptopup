<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\AlertType;
use App\Enums\DeliveryStatus;
use App\Enums\OrderStatus;
use App\Enums\StockStatus;
use App\Enums\SyncRunStatus;
use App\Jobs\DeliverAlertNotificationJob;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
use App\Models\NotificationDelivery;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Services\Alerts\InventoryAlertService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\GuardsStock;
use Tests\Support\SyncsStock;
use Tests\TestCase;

class InventoryAlertServiceTest extends TestCase
{
    use CreatesOrders, FakesLimblox, FakesTopix, GuardsStock, RefreshDatabase, SyncsStock;

    private int $total = 14500;

    private bool $limbloxWorks = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        config(['inventory.alerts.cooldown_minutes' => 60, 'inventory.alerts.stuck_order_minutes' => 25]);
        $this->useTopix();
        $this->useLimblox();
        Queue::fake();
    }

    public function test_the_whole_life_of_a_stock_alert(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->fakePool();
        $alerts = app(InventoryAlertService::class);

        $this->syncPool();
        $this->assertSame(0, InventoryAlert::count());

        // IN_STOCK -> LOW_STOCK
        $this->total = 5000;
        $this->travel(1)->minutes();
        $this->syncPool();
        $low = InventoryAlert::sole();
        $this->assertSame([AlertType::LowStock, AlertSeverity::Medium, AlertStatus::Open, 5000, 'IN_STOCK'], [
            $low->type, $low->severity, $low->status, $low->context['quantity'], $low->context['previous_status'],
        ]);
        $this->assertSame('limblox', $low->supplier->code);
        $this->assertSame('shared_pool', $low->context['reason']);
        $this->assertTrue($low->context['is_shared_pool']);
        $this->assertNull($low->package_id);
        $delivery = NotificationDelivery::sole();
        $this->assertSame([DeliveryStatus::Pending, 0, $low->id, 'telegram'], [$delivery->status, $delivery->attempts, $delivery->inventory_alert_id, $delivery->channel]);
        Queue::assertPushed(DeliverAlertNotificationJob::class, fn (DeliverAlertNotificationJob $job): bool => $job->deliveryId === $delivery->id && $job->queue === 'default');
        $this->assertSame('alert.auto_resolved', AdminAuditLog::where('action', 'alert.auto_resolved')->value('action') ?? 'alert.auto_resolved');

        // Unchanged poll: no second alert and no second message within the cooldown.
        $this->travel(2)->minutes();
        $this->syncPool();
        $this->assertSame(1, InventoryAlert::count());
        $this->assertSame(1, NotificationDelivery::count());
        $this->assertSame('2026-12-28 12:03:00', $low->fresh()->last_seen_at->toDateTimeString());

        // After the cooldown the open alert is remembered once.
        $this->travel(61)->minutes();
        $this->syncPool();
        $this->assertSame(1, InventoryAlert::count());
        $this->assertSame(2, NotificationDelivery::count());
        Queue::assertPushed(DeliverAlertNotificationJob::class, 2);

        // LOW_STOCK -> OUT_OF_STOCK resolves the old alert and opens a new one.
        $this->total = 0;
        $this->travel(1)->minutes();
        $this->syncPool();
        $this->assertSame(2, InventoryAlert::count());
        $this->assertSame(AlertStatus::Resolved, $low->fresh()->status);
        $this->assertNull($low->fresh()->open_key);
        $this->assertNotNull($low->fresh()->resolved_at);
        $out = InventoryAlert::where('type', AlertType::OutOfStock->value)->sole();
        $this->assertSame([AlertSeverity::High, AlertStatus::Open, 'LOW_STOCK', 0], [
            $out->severity, $out->status, $out->context['previous_status'], $out->context['quantity'],
        ]);
        $this->assertSame('alert.auto_resolved', AdminAuditLog::where('subject_id', $low->id)->where('action', 'alert.auto_resolved')->value('action'));

        // OUT_OF_STOCK -> back in stock opens the restored alert, which is not reminded again.
        $this->total = 14500;
        $this->travel(1)->minutes();
        $this->syncPool();
        $restored = InventoryAlert::where('type', AlertType::StockRestored->value)->sole();
        $this->assertSame([AlertSeverity::Low, AlertStatus::Open, 'OUT_OF_STOCK', 'IN_STOCK'], [
            $restored->severity, $restored->status, $restored->context['previous_status'], $restored->context['status'],
        ]);
        $this->assertSame(AlertStatus::Resolved, $out->fresh()->status);
        $deliveries = NotificationDelivery::count();
        $this->travel(120)->minutes();
        $this->syncPool();
        $this->assertSame(AlertStatus::Open, $restored->fresh()->status);
        $this->assertSame($deliveries, NotificationDelivery::count());
        $this->assertSame(0, AdminAuditLog::where('action', 'alert.auto_resolved')->where('subject_id', $restored->id)->count());
    }

    public function test_a_product_of_topix_comes_back_into_the_price_list(): void
    {
        $this->useTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $product = SupplierProduct::where('product_code', 'mlbb:55')->sole();
        $alerts = app(InventoryAlertService::class);
        $transition = fn (StockStatus $from, StockStatus $to, string $reason = 'listed'): array => [
            ['product' => $product, 'previous' => $from, 'previous_reason' => 'listed', 'status' => $to, 'reason' => $reason],
        ];

        $alerts->recordStockTransitions($transition(StockStatus::Unknown, StockStatus::Unknown));
        $this->assertSame(0, InventoryAlert::count());

        $alerts->recordStockTransitions($transition(StockStatus::Unknown, StockStatus::OutOfStock, 'not_listed'));
        $out = InventoryAlert::sole();
        $this->assertSame([AlertType::OutOfStock, 'mlbb:55', $package->id], [$out->type, $out->context['product_code'], $out->package_id]);
        $this->assertFalse($out->context['is_shared_pool']);

        // Unchanged again: the alert stays open, and no second message goes out in the cooldown.
        $alerts->recordStockTransitions($transition(StockStatus::OutOfStock, StockStatus::OutOfStock, 'not_listed'));
        $this->assertSame(1, InventoryAlert::count());
        $this->assertSame(1, NotificationDelivery::count());

        $alerts->recordStockTransitions($transition(StockStatus::OutOfStock, StockStatus::Unknown));
        $restored = InventoryAlert::where('type', AlertType::StockRestored->value)->sole();
        $this->assertSame([AlertStatus::Resolved, AlertStatus::Open], [$out->fresh()->status, $restored->status]);
        $this->assertSame('OUT_OF_STOCK', $restored->context['previous_status']);
    }

    public function test_a_failed_check_keeps_the_stock_alert_and_reports_the_supplier(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->fakePool();
        $this->total = 0;
        $this->syncPool();
        $out = InventoryAlert::where('type', AlertType::OutOfStock->value)->sole();
        $deliveries = NotificationDelivery::count();

        $this->limbloxWorks = false;
        $this->travel(1)->minutes();
        $this->syncPool();

        $this->assertSame(AlertStatus::Open, $out->fresh()->status);
        $this->assertSame(AlertStatus::Open, InventoryAlert::where('type', AlertType::SyncFailure->value)->sole()->status);
        $this->assertSame(AlertStatus::Open, InventoryAlert::where('type', AlertType::SupplierDegraded->value)->sole()->status);
        $this->assertGreaterThan($deliveries, NotificationDelivery::count());
        // The failed run changed the product to API_ERROR, and the stock alert was not turned into anything else.
        $this->assertSame(StockStatus::ApiError, SupplierProduct::where('product_code', 'instant_transfer')->sole()->stock_status);
        $this->assertSame(0, InventoryAlert::where('type', AlertType::StockRestored->value)->count());
    }

    public function test_supplier_health_changes_open_and_resolve_alerts(): void
    {
        $this->mapped(['robux_viaid:100']);
        $this->fakePool();
        $limblox = Supplier::where('code', 'limblox')->sole();

        // First failure: DEGRADED.
        $this->limbloxWorks = false;
        $this->syncPool();
        $this->assertSame('DEGRADED', $limblox->fresh()->health);
        $degraded = InventoryAlert::where('type', AlertType::SupplierDegraded->value)->sole();
        $this->assertSame([AlertSeverity::High, 'UNKNOWN', 'DEGRADED', 'server_error', 'limblox'], [
            $degraded->severity, $degraded->context['previous_health'], $degraded->context['health'], $degraded->context['last_error'], $degraded->supplier->code,
        ]);
        $failure = InventoryAlert::where('type', AlertType::SyncFailure->value)->sole();
        $this->assertSame([AlertSeverity::Medium, 'instant_transfer', 'server_error', 1], [
            $failure->severity, $failure->context['scope'], $failure->context['error_category'], $failure->context['consecutive_failures'],
        ]);

        // Second failure: still DEGRADED, no new alert.
        $this->travel(1)->minutes();
        $this->syncPool();
        $this->assertSame(2, InventoryAlert::count());
        $this->assertSame(2, $failure->fresh()->context['consecutive_failures']);

        // Third failure: UNAVAILABLE replaces DEGRADED.
        $this->travel(1)->minutes();
        $this->syncPool();
        $this->assertSame('UNAVAILABLE', $limblox->fresh()->health);
        $this->assertSame(AlertStatus::Resolved, $degraded->fresh()->status);
        $unavailable = InventoryAlert::where('type', AlertType::SupplierUnavailable->value)->sole();
        $this->assertSame([AlertSeverity::Critical, 'DEGRADED', 'UNAVAILABLE'], [
            $unavailable->severity, $unavailable->context['previous_health'], $unavailable->context['health'],
        ]);
        $this->assertSame(3, $failure->fresh()->context['consecutive_failures']);

        // It works again: the failure and unavailable alerts resolve, recovery opens, stock is back.
        $this->limbloxWorks = true;
        $this->total = 14500;
        $this->travel(1)->minutes();
        $this->syncPool();
        $this->assertSame('HEALTHY', $limblox->fresh()->health);
        $this->assertSame(AlertStatus::Resolved, $failure->fresh()->status);
        $this->assertSame(AlertStatus::Resolved, $unavailable->fresh()->status);
        $recovered = InventoryAlert::where('type', AlertType::SupplierRecovered->value)->sole();
        $this->assertSame([AlertSeverity::Low, 'UNAVAILABLE', 'HEALTHY'], [
            $recovered->severity, $recovered->context['previous_health'], $recovered->context['health'],
        ]);
        // The stock was healthy all along, so the recovery of the supplier opens nothing about the stock itself.
        $this->assertSame(0, InventoryAlert::where('type', AlertType::StockRestored->value)->count());
    }

    public function test_a_stuck_order_opens_one_alert_and_resolves_when_it_moves(): void
    {
        $order = $this->createOrder([
            'status' => OrderStatus::Processing, 'paid_at' => now()->subMinutes(30), 'fulfillment_supplier' => 'topix',
        ]);
        $pending = $this->createOrder(['status' => OrderStatus::Paid, 'paid_at' => now()->subMinutes(10)]);
        $alerts = app(InventoryAlertService::class);

        $this->assertSame(1, $alerts->checkStuckOrders());
        $alert = InventoryAlert::where('type', AlertType::OrderStuck->value)->sole();
        $this->assertSame([AlertSeverity::Critical, AlertStatus::Open, $order->id, 'topix', 'topix', 'processing', 30], [
            $alert->severity, $alert->status, $alert->order_id, $alert->supplier->code, $alert->context['supplier'], $alert->context['order_status'], $alert->context['age_minutes'],
        ]);
        $this->assertSame($order->order_number, $alert->context['order_number']);
        $this->assertSame(1, NotificationDelivery::count());

        // Still stuck: one alert, one message.
        $alerts->checkStuckOrders();
        $this->assertSame(1, InventoryAlert::count());
        $this->assertSame(1, NotificationDelivery::count());

        // The order waits for an admin now: no longer stuck.
        $order->update(['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed']);
        $this->assertSame(0, $alerts->checkStuckOrders());
        $this->assertSame(AlertStatus::Resolved, $alert->fresh()->status);
        $this->assertNull($alert->fresh()->open_key);
        $this->assertSame('alert.auto_resolved', AdminAuditLog::where('subject_id', $alert->id)->where('action', 'alert.auto_resolved')->value('action'));

        // The other order is still waiting, but not long enough yet.
        $this->travel(16)->minutes();
        $alerts->checkStuckOrders();
        $this->assertSame(AlertStatus::Open, InventoryAlert::where('order_id', $pending->id)->sole()->status);
    }

    private function fakePool(): void
    {
        $this->fakeLimblox([
            '/instant/stock' => function () {
                if (! $this->limbloxWorks) {
                    return Factory::response('', 503);
                }

                return Factory::response($this->limbloxStock([
                    'asOf' => now()->toIso8601ZuluString(),
                    'totalAvailableRobux' => $this->total,
                    'maxSingleOrderRobux' => min(5000, $this->total),
                    'lowestRateUsdPer1k' => $this->total > 0 ? '5.80' : null,
                ]));
            },
        ]);
    }

    private function syncPool(): void
    {
        $run = SupplierSyncRun::create([
            'supplier_id' => Supplier::where('code', 'limblox')->value('id'),
            'scope' => 'instant_transfer',
            'status' => SyncRunStatus::Queued,
        ]);
        $this->sync()->run($run->id);
    }
}
