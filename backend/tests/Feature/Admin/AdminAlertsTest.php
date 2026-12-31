<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\AlertType;
use App\Enums\DeliveryStatus;
use App\Enums\OrderStatus;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
use App\Models\NotificationDelivery;
use App\Models\Order;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class AdminAlertsTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    private const string URL = '/api/admin/alerts';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        Sanctum::actingAs($this->admin = User::where('role', 'admin')->firstOrFail());
    }

    public function test_the_summary_counts_the_open_and_critical_alerts(): void
    {
        $this->alert(['severity' => AlertSeverity::Critical]);
        $this->alert(['severity' => AlertSeverity::High]);
        $this->alert(['status' => AlertStatus::Acknowledged]);
        $this->alert(['status' => AlertStatus::Resolved, 'resolved_at' => now()]);
        $this->alert(['status' => AlertStatus::Suppressed, 'suppressed_at' => now()]);

        $this->getJson(self::URL.'/summary')
            ->assertStatus(200)
            ->assertExactJson(['data' => ['open' => 2, 'acknowledged' => 1, 'critical_open' => 1, 'low_balances' => []]]);
    }

    public function test_it_lists_alerts_with_their_relations_and_delivery(): void
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->sole();
        $order = $this->createOrder(['status' => OrderStatus::Processing, 'paid_at' => now()], $package);
        $alert = $this->alert([
            'package_id' => $package->id,
            'order_id' => $order->id,
            'context' => ['supplier' => 'limblox', 'order_number' => $order->order_number, 'quantity' => 0, 'is_shared_pool' => true],
        ]);
        $this->delivery($alert, ['status' => DeliveryStatus::Delivered, 'attempts' => 1, 'delivered_at' => now(), 'last_attempt_at' => now()]);
        $this->alert(['detected_at' => now()->subHour(), 'type' => AlertType::LowStock, 'severity' => AlertSeverity::Medium]);

        $response = $this->getJson(self::URL)->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 20, 'total' => 2, 'last_page' => 1]);

        $this->assertEquals([
            'id' => $alert->id,
            'type' => 'out_of_stock',
            'severity' => 'HIGH',
            'status' => 'OPEN',
            'supplier' => 'limblox',
            'package' => ['id' => $package->id, 'name' => '56 Diamonds', 'game' => 'mlbb', 'primary_sku' => 'MLBB-DIA-56'],
            'supplier_product' => null,
            'order' => ['id' => $order->id, 'order_number' => $order->order_number, 'status' => 'processing'],
            'context' => ['supplier' => 'limblox', 'order_number' => $order->order_number, 'quantity' => 0, 'is_shared_pool' => true],
            'detected_at' => '2026-12-28T12:00:00Z',
            'last_seen_at' => '2026-12-28T12:00:00Z',
            'acknowledged_at' => null,
            'acknowledged_by' => null,
            'resolved_at' => null,
            'resolved_by' => null,
            'resolution_note' => null,
            'delivery' => [
                'status' => 'DELIVERED', 'attempts' => 1, 'next_attempt_at' => null,
                'last_attempt_at' => '2026-12-28T12:00:00Z', 'delivered_at' => '2026-12-28T12:00:00Z',
            ],
        ], $response->json('data.0'));
        $this->assertArrayNotHasKey('deliveries', $response->json('data.0'));
    }

    public function test_it_filters_and_pages_on_the_server(): void
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->sole();
        $order = $this->createOrder(['status' => OrderStatus::Processing], $package);
        $stock = $this->alert(['supplier' => 'limblox', 'type' => AlertType::OutOfStock]);
        $stuck = $this->alert([
            'supplier' => 'topix', 'type' => AlertType::OrderStuck, 'severity' => AlertSeverity::Critical,
            'package_id' => $package->id, 'order_id' => $order->id, 'detected_at' => now()->subDay(),
        ]);
        $resolved = $this->alert(['status' => AlertStatus::Resolved, 'resolved_at' => now(), 'detected_at' => now()->subDays(2)]);
        $ids = fn (string $query): array => array_column($this->getJson(self::URL.$query)->assertStatus(200)->json('data'), 'id');

        $this->assertSame([$stock->id, $stuck->id, $resolved->id], $ids(''));
        $this->assertSame([$stock->id, $stuck->id], $ids('?status=OPEN'));
        $this->assertSame([$stuck->id], $ids('?severity=CRITICAL'));
        $this->assertSame([$stuck->id], $ids('?type=order_stuck'));
        $this->assertSame([$stock->id, $resolved->id], $ids('?supplier=limblox'));
        $this->assertSame([$stuck->id], $ids("?package_id={$package->id}"));
        $this->assertSame([$stuck->id], $ids('?q=56+Diamonds'));
        $this->assertSame([$stuck->id], $ids('?q=MLBB-DIA-56'));
        $this->assertSame([$stuck->id], $ids("?q={$order->order_number}"));
        $this->assertSame([$stuck->id], $ids('?from=2026-12-27&to=2026-12-27'));
        $this->assertSame([$stock->id], $ids('?from=2026-12-28&to=2026-12-28'));
        $this->assertSame([$resolved->id], $ids('?per_page=1&page=3'));

        foreach (['status=SOLD', 'severity=HIGHEST', 'supplier=nexus', 'from=28-12-2026', 'from=2026-12-28&to=2026-12-27', 'per_page=101'] as $bad) {
            $this->getJson(self::URL.'?'.$bad)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        }
    }

    public function test_the_detail_has_every_delivery_and_no_secret(): void
    {
        config(['services.telegram.bot_token' => 'secret-bot-token', 'services.limblox.api_key' => 'limblox-secret-key']);
        $alert = $this->alert(['context' => ['supplier' => 'limblox', 'product_code' => 'instant_transfer']]);
        $first = $this->delivery($alert, ['status' => DeliveryStatus::Failed, 'attempts' => 1, 'last_error' => 'Telegram could not be reached.', 'next_attempt_at' => now()->addMinute()]);
        $second = $this->delivery($alert, ['status' => DeliveryStatus::Pending, 'attempts' => 0, 'next_attempt_at' => now()]);

        $response = $this->getJson(self::URL."/{$alert->id}")->assertStatus(200)
            ->assertJsonPath('data.id', $alert->id)
            ->assertJsonPath('data.delivery.status', 'PENDING')
            ->assertJsonCount(2, 'data.deliveries')
            ->assertJsonPath('data.deliveries.0.id', $second->id)
            ->assertJsonPath('data.deliveries.1.id', $first->id)
            ->assertJsonPath('data.deliveries.1.last_error', 'Telegram could not be reached.')
            ->assertJsonPath('data.deliveries.1.channel', 'telegram')
            ->assertJsonPath('data.deliveries.1.next_attempt_at', '2026-12-28T12:01:00Z')
            ->assertJsonPath('data.deliveries.1.delivered_at', null);

        $this->assertStringNotContainsString('secret-bot-token', $response->getContent());
        $this->assertStringNotContainsString('limblox-secret-key', $response->getContent());
        $this->getJson(self::URL.'/99999')->assertStatus(404)->assertJsonPath('error.code', 'ALERT_NOT_FOUND');
    }

    public function test_an_admin_acknowledges_an_alert_and_it_is_audited(): void
    {
        $alert = $this->alert();

        $response = $this->patchJson(self::URL."/{$alert->id}/acknowledge")->assertStatus(200)
            ->assertJsonPath('data.status', 'ACKNOWLEDGED')
            ->assertJsonPath('data.acknowledged_by', $this->admin->name)
            ->assertJsonPath('data.acknowledged_at', '2026-12-28T12:00:00Z');

        $this->assertSame([AlertStatus::Acknowledged, $this->admin->id], [$alert->fresh()->status, $alert->fresh()->acknowledged_by]);
        $log = AdminAuditLog::where('action', 'alert.acknowledged')->sole();
        $this->assertSame([$this->admin->id, 'inventory_alerts', $alert->id, ['status' => 'OPEN'], ['status' => 'ACKNOWLEDGED']], [
            $log->admin_id, $log->subject_type, $log->subject_id, $log->changes['before'], $log->changes['after'],
        ]);

        // A second click changes nothing and writes nothing.
        $this->patchJson(self::URL."/{$alert->id}/acknowledge")->assertStatus(200)->assertJsonPath('data.status', 'ACKNOWLEDGED');
        $this->assertSame(1, AdminAuditLog::where('action', 'alert.acknowledged')->count());

        $resolved = $this->alert(['status' => AlertStatus::Resolved, 'resolved_at' => now()]);
        $this->patchJson(self::URL."/{$resolved->id}/acknowledge")->assertStatus(409)->assertJsonPath('error.code', 'ALERT_STATE_INVALID');
        $this->patchJson(self::URL.'/99999/acknowledge')->assertStatus(404)->assertJsonPath('error.code', 'ALERT_NOT_FOUND');
        $this->assertSame($response->json('data.id'), $alert->id);
    }

    public function test_an_admin_resolves_an_alert_with_a_note_and_it_is_audited(): void
    {
        $alert = $this->alert();

        $this->patchJson(self::URL."/{$alert->id}/resolve", [])->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED')->assertJsonStructure(['error' => ['details' => ['note']]]);
        $this->patchJson(self::URL."/{$alert->id}/resolve", ['note' => str_repeat('a', 501)])->assertStatus(400);

        $this->patchJson(self::URL."/{$alert->id}/resolve", ['note' => ' Stock is back in the price list. '])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'RESOLVED')
            ->assertJsonPath('data.resolved_by', $this->admin->name)
            ->assertJsonPath('data.resolved_at', '2026-12-28T12:00:00Z')
            ->assertJsonPath('data.resolution_note', 'Stock is back in the price list.');

        $fresh = $alert->fresh();
        $this->assertSame([AlertStatus::Resolved, null, $this->admin->id, 'Stock is back in the price list.'], [
            $fresh->status, $fresh->open_key, $fresh->resolved_by, $fresh->resolution_note,
        ]);
        $log = AdminAuditLog::where('action', 'alert.resolved')->sole();
        $this->assertSame([$this->admin->id, ['status' => 'OPEN', 'resolution_note' => null], ['status' => 'RESOLVED', 'resolution_note' => 'Stock is back in the price list.']], [
            $log->admin_id, $log->changes['before'], $log->changes['after'],
        ]);

        $this->patchJson(self::URL."/{$alert->id}/resolve", ['note' => 'Again'])->assertStatus(409)->assertJsonPath('error.code', 'ALERT_STATE_INVALID');
        $this->patchJson(self::URL.'/99999/resolve', ['note' => 'x'])->assertStatus(404);
    }

    /**
     * Resolving an alert never changes what the order or the payment says.
     */
    public function test_resolving_an_alert_does_not_change_its_order(): void
    {
        $order = $this->createOrder(['status' => OrderStatus::Processing, 'paid_at' => now()->subHour(), 'fulfillment_supplier' => 'topix']);
        $before = $order->fresh()->getAttributes();
        $alert = $this->alert(['type' => AlertType::OrderStuck, 'severity' => AlertSeverity::Critical, 'order_id' => $order->id, 'supplier' => 'topix']);

        $this->patchJson(self::URL."/{$alert->id}/resolve", ['note' => 'I sent it by hand.'])->assertStatus(200);

        $this->assertEquals($before, $order->fresh()->getAttributes());
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function alert(array $attributes = []): InventoryAlert
    {
        $code = $attributes['supplier'] ?? 'limblox';
        unset($attributes['supplier']);

        return InventoryAlert::create([
            'type' => AlertType::OutOfStock,
            'severity' => AlertSeverity::High,
            'status' => AlertStatus::Open,
            'open_key' => 'test:'.Str::uuid(),
            'supplier_id' => Supplier::where('code', $code)->value('id'),
            'context' => ['supplier' => $code, 'product_code' => 'instant_transfer', 'quantity' => 0, 'reason' => 'shared_pool', 'is_shared_pool' => true],
            'detected_at' => now(),
            'last_seen_at' => now(),
            'last_notified_at' => now(),
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function delivery(InventoryAlert $alert, array $attributes = []): NotificationDelivery
    {
        $status = $attributes['status'] ?? DeliveryStatus::Pending;

        return NotificationDelivery::create([
            'inventory_alert_id' => $alert->id,
            'channel' => 'telegram',
            'status' => $status,
            'attempts' => 0,
            'next_attempt_at' => $status === DeliveryStatus::Delivered ? null : now(),
            ...$attributes,
        ]);
    }
}
