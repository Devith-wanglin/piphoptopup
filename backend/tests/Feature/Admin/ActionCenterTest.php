<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\AlertType;
use App\Enums\OrderStatus;
use App\Enums\TransactionStatus;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
use App\Models\Order;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class ActionCenterTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    private const string URL = '/api/admin/action-center/issues';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        Sanctum::actingAs($this->admin = User::where('role', 'admin')->firstOrFail());
    }

    public function test_it_aggregates_alerts_and_actionable_orders_by_priority_with_issue_age(): void
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->sole();
        $criticalAlert = $this->alert([
            'type' => AlertType::OutOfStock, 'severity' => AlertSeverity::Critical, 'supplier' => 'limblox',
            'package_id' => $package->id, 'detected_at' => now()->subMinutes(90),
            'context' => ['supplier' => 'limblox', 'product_code' => 'mlbb:56', 'status' => 'OUT_OF_STOCK', 'reason' => 'not_listed', 'quantity' => null, 'is_shared_pool' => false],
        ]);
        $highAlert = $this->alert([
            'type' => AlertType::LowStock, 'severity' => AlertSeverity::High, 'status' => AlertStatus::Acknowledged,
            'supplier' => 'limblox', 'detected_at' => now()->subMinutes(30),
        ]);
        $this->alert(['status' => AlertStatus::Resolved, 'resolved_at' => now(), 'detected_at' => now()->subDay()]);

        $unclear = $this->createOrder([
            'status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear', 'paid_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(15),
        ], $package);
        $failed = $this->createOrder([
            'status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed', 'paid_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(10),
        ], $package);
        $mismatch = $this->createOrder([
            'status' => OrderStatus::Completed, 'payment_mismatch_flag' => true, 'completed_at' => now()->subHour(),
            'updated_at' => now()->subMinutes(5),
        ], $package);
        $stuckPaid = $this->createOrder([
            'status' => OrderStatus::Paid, 'paid_at' => now()->subMinutes(40), 'fulfillment_supplier' => 'topix',
        ], $package);
        $stuckAlert = $this->alert([
            'type' => AlertType::OrderStuck, 'severity' => AlertSeverity::Critical, 'supplier' => 'topix',
            'order_id' => $stuckPaid->id, 'package_id' => $package->id, 'detected_at' => now()->subMinutes(35),
            'context' => ['supplier' => 'topix', 'order_number' => $stuckPaid->order_number, 'order_status' => 'paid', 'age_minutes' => 40],
        ]);

        $response = $this->getJson(self::URL)->assertStatus(200)
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 20, 'total' => 6, 'last_page' => 1]);
        $issues = $response->json('data');

        // CRITICAL first and oldest first, then HIGH, then MEDIUM.
        $this->assertSame([
            "alert-{$criticalAlert->id}", "alert-{$stuckAlert->id}", "order-{$unclear->id}",
            "alert-{$highAlert->id}", "order-{$failed->id}", "order-{$mismatch->id}",
        ], array_column($issues, 'id'));
        $this->assertSame(['CRITICAL', 'CRITICAL', 'CRITICAL', 'HIGH', 'HIGH', 'HIGH'], array_column($issues, 'severity'));

        $first = collect($issues)->firstWhere('id', "order-{$unclear->id}");
        $this->assertSame(['order', 'order_manual_review', 'OPEN', 'manual_review'], [
            $first['item_type'], $first['type'], $first['status'], $first['order']['status'],
        ]);
        $this->assertSame([$unclear->id, $unclear->order_number], [$first['order']['id'], $first['order']['order_number']]);
        $this->assertSame([$package->id, 'MLBB-DIA-56', 'mlbb'], [$first['package']['id'], $first['package']['primary_sku'], $first['package']['game']]);
        $this->assertSame(15, $first['age_minutes']);
        $this->assertSame('2026-12-28T11:45:00Z', $first['detected_at']);
        $this->assertMatchesRegularExpression('/\p{Script=Khmer}/u', $first['title']);
        $this->assertMatchesRegularExpression('/\p{Script=Khmer}/u', $first['description']);
        $this->assertMatchesRegularExpression('/\p{Script=Khmer}/u', $first['next_step']);
        $this->assertStringContainsString($unclear->order_number, $first['description']);
        $this->assertSame('manual_review', $first['context']['order_status']);
        $this->assertSame('delivery_unclear', $first['context']['failure_reason']);
        $this->assertSame(0, $first['notes_count']);
        $this->assertNull($first['supplier_product']);

        // The stuck paid order is one issue only: its alert. The order itself is not listed a second time.
        $this->assertNotContains("order-{$stuckPaid->id}", array_column($issues, 'id'));
        $stuck = collect($issues)->firstWhere('id', "alert-{$stuckAlert->id}");
        $this->assertSame(['alert', 'order_stuck', 'CRITICAL', $stuckPaid->id], [
            $stuck['item_type'], $stuck['type'], $stuck['severity'], $stuck['order']['id'],
        ]);
        $this->assertSame('topix', $stuck['supplier']);
        $this->assertSame(35, $stuck['age_minutes']);
        $this->assertStringContainsString($stuckPaid->order_number, $stuck['description']);

        $this->assertSame(['order', 'order_payment_mismatch', true], [
            $issues[5]['item_type'], $issues[5]['type'], $issues[5]['context']['payment_mismatch_flag'],
        ]);
        $this->assertSame('2026-12-28T11:55:00Z', $issues[5]['detected_at']);
    }

    /**
     * The owner once took the old text for an error in our settings.
     */
    public function test_an_empty_pool_is_explained_and_needs_no_repair(): void
    {
        $this->alert();
        $id = $this->getJson('/api/admin/action-center/issues')->assertStatus(200)->json('data.0.id');

        $issue = $this->getJson("/api/admin/action-center/issues/{$id}")->assertStatus(200)->json('data');

        $this->assertStringContainsString('Instant Transfer', $issue['description']);
        $this->assertStringNotContainsString('instant_transfer', $issue['description']);
        $this->assertStringContainsString('Group payout', $issue['next_step']);
    }

    public function test_the_summary_counts_active_issues_by_severity_and_type(): void
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->sole();
        $this->alert(['type' => AlertType::OutOfStock, 'severity' => AlertSeverity::Critical, 'supplier' => 'limblox', 'detected_at' => now()->subMinutes(20)]);
        $this->alert(['type' => AlertType::LowStock, 'severity' => AlertSeverity::Medium, 'supplier' => 'limblox', 'detected_at' => now()->subMinutes(10)]);
        $this->alert(['type' => AlertType::SupplierDegraded, 'status' => AlertStatus::Acknowledged, 'severity' => AlertSeverity::High, 'supplier' => 'limblox', 'detected_at' => now()->subMinutes(5)]);
        $this->alert(['status' => AlertStatus::Resolved, 'resolved_at' => now(), 'severity' => AlertSeverity::Critical, 'supplier' => 'limblox']);
        $this->alert(['type' => AlertType::OrderStuck, 'severity' => AlertSeverity::Low, 'supplier' => 'topix', 'detected_at' => now()->subMinutes(3)]);
        $this->createOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'late_payment', 'updated_at' => now()->subMinutes(2)], $package);
        $this->createOrder(['status' => OrderStatus::Completed, 'payment_mismatch_flag' => true, 'updated_at' => now()->subMinute()], $package);
        $this->createOrder(['status' => OrderStatus::Paid, 'paid_at' => now()->subMinutes(5)], $package);

        $this->getJson('/api/admin/action-center/summary')->assertStatus(200)->assertExactJson([
            'data' => [
                'active' => 6,
                'open' => 5,
                'acknowledged' => 1,
                'by_severity' => ['CRITICAL' => 1, 'HIGH' => 3, 'MEDIUM' => 1, 'LOW' => 1],
                'by_item_type' => ['alert' => 4, 'order' => 2],
                'by_type' => ['out_of_stock' => 1, 'low_stock' => 1, 'supplier_degraded' => 1, 'order_stuck' => 1, 'order_manual_review' => 1, 'order_payment_mismatch' => 1],
            ],
        ]);
    }

    public function test_it_filters_searches_and_pages_on_the_server(): void
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->sole();
        $alert = $this->alert(['type' => AlertType::OutOfStock, 'severity' => AlertSeverity::Critical, 'supplier' => 'limblox', 'package_id' => $package->id]);
        $low = $this->alert(['type' => AlertType::LowStock, 'severity' => AlertSeverity::Medium, 'supplier' => 'limblox', 'detected_at' => now()->subMinute()]);
        $order = $this->createOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'late_payment', 'updated_at' => now()->subMinute()], $package);
        $resolved = $this->alert(['status' => AlertStatus::Resolved, 'resolved_at' => now(), 'supplier' => 'limblox', 'detected_at' => now()->subHour()]);
        $ids = fn (string $query): array => array_column($this->getJson(self::URL.$query)->assertStatus(200)->json('data'), 'id');

        $this->assertSame(["alert-{$alert->id}", "order-{$order->id}", "alert-{$low->id}"], $ids(''));
        $this->assertSame(["alert-{$alert->id}"], $ids('?severity=CRITICAL'));
        $this->assertSame(["alert-{$alert->id}"], $ids('?item_type=alert&status=OPEN&severity=CRITICAL'));
        $this->assertSame(["order-{$order->id}"], $ids('?item_type=order'));
        $this->assertSame(["order-{$order->id}"], $ids("?q={$order->order_number}"));
        $this->assertSame(["alert-{$alert->id}", "order-{$order->id}"], $ids('?q=56+Diamonds'));
        $this->assertSame(["alert-{$resolved->id}"], $ids('?status=RESOLVED'));
        $this->assertSame(["order-{$order->id}"], array_column($this->getJson(self::URL.'?per_page=1&page=2')->json('data'), 'id'));
        $this->assertSame(['total' => 3, 'last_page' => 3], collect($this->getJson(self::URL.'?per_page=1&page=2')->json('meta'))->only(['total', 'last_page'])->all());

        foreach (['status=DONE', 'severity=HUGE', 'item_type=game', 'per_page=101', 'page=0'] as $bad) {
            $this->getJson(self::URL.'?'.$bad)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        }
    }

    public function test_notes_acknowledge_and_resolve_build_the_timeline_and_audit_log(): void
    {
        $alert = $this->alert(['type' => AlertType::OutOfStock, 'severity' => AlertSeverity::High, 'supplier' => 'limblox']);
        $issue = "alert-{$alert->id}";

        $this->postJson(self::URL."/{$issue}/notes", [])->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->postJson(self::URL."/{$issue}/notes", ['body' => str_repeat('a', 2001)])->assertStatus(400);
        $this->postJson(self::URL."/{$issue}/notes", ['body' => 'Called the supplier.'])
            ->assertStatus(201)
            ->assertJsonPath('data.id', $issue)
            ->assertJsonPath('data.notes_count', 1)
            ->assertJsonPath('data.timeline.1.kind', 'note')
            ->assertJsonPath('data.timeline.1.actor', $this->admin->name)
            ->assertJsonPath('data.timeline.1.body', 'Called the supplier.')
            ->assertJsonPath('data.timeline.0.kind', 'opened');
        $this->assertSame([$this->admin->id, 'issue.note_added'], [
            AdminAuditLog::where('action', 'issue.note_added')->sole()->admin_id,
            AdminAuditLog::where('action', 'issue.note_added')->sole()->action,
        ]);
        $this->assertSame('Called the supplier.', AdminAuditLog::where('action', 'issue.note_added')->sole()->changes['after']['note']);

        $this->patchJson(self::URL."/{$issue}/acknowledge")->assertStatus(200)
            ->assertJsonPath('data.status', 'ACKNOWLEDGED')
            ->assertJsonPath('data.acknowledged_by', $this->admin->name)
            ->assertJsonPath('data.timeline.2.kind', 'acknowledged');
        $this->assertSame('alert.acknowledged', AdminAuditLog::where('action', 'alert.acknowledged')->sole()->action);
        // A second click changes nothing and writes nothing.
        $this->patchJson(self::URL."/{$issue}/acknowledge")->assertStatus(200);
        $this->assertSame(1, AdminAuditLog::where('action', 'alert.acknowledged')->count());

        $this->patchJson(self::URL."/{$issue}/resolve", [])->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->patchJson(self::URL."/{$issue}/resolve", ['note' => 'Listed again.'])->assertStatus(200)
            ->assertJsonPath('data.status', 'RESOLVED')
            ->assertJsonPath('data.resolved_by', $this->admin->name)
            ->assertJsonPath('data.resolution_note', 'Listed again.')
            ->assertJsonPath('data.timeline.3.kind', 'resolved')
            ->assertJsonPath('data.timeline.3.body', 'Listed again.');
        $this->assertSame($this->admin->id, AdminAuditLog::where('action', 'alert.resolved')->sole()->admin_id);

        // A note is allowed after the resolution, but no second resolution.
        $this->postJson(self::URL."/{$issue}/notes", ['body' => 'Closing note.'])->assertStatus(201)->assertJsonPath('data.notes_count', 2);
        $this->patchJson(self::URL."/{$issue}/resolve", ['note' => 'Again'])->assertStatus(409)->assertJsonPath('error.code', 'ISSUE_STATE_INVALID');
        $this->patchJson(self::URL."/{$issue}/acknowledge")->assertStatus(409)->assertJsonPath('error.code', 'ISSUE_STATE_INVALID');

        $this->getJson(self::URL.'/alert-99999')->assertStatus(404)->assertJsonPath('error.code', 'ISSUE_NOT_FOUND');
        $this->getJson(self::URL.'/unknown-1')->assertStatus(404)->assertJsonPath('error.code', 'ISSUE_NOT_FOUND');
        $this->postJson(self::URL.'/order-99999/notes', ['body' => 'x'])->assertStatus(404);
    }

    /**
     * The most important rule of the Action Center: it never touches the order, its payment or its supplier delivery.
     */
    public function test_order_issue_actions_never_change_the_order_payment_or_supplier_delivery(): void
    {
        $order = $this->createOrder([
            'status' => OrderStatus::ManualReview,
            'failure_reason' => 'delivery_unclear',
            'paid_at' => now()->subMinutes(30),
            'fulfillment_supplier' => 'topix',
            'fulfillment_ref' => 'TPX-1',
            'fulfillment_request_ref' => 'REF-1',
            'payment_method' => 'anajakpay',
            'payment_ref' => 'PAY-1',
            'updated_at' => now()->subMinutes(10),
        ]);
        $transaction = Transaction::forceCreate([
            'order_id' => $order->id, 'gateway' => 'anajakpay', 'md5_hash' => 'hash-1', 'external_ref' => 'PAY-1',
            'amount' => $order->amount_usd, 'currency' => 'USD', 'status' => TransactionStatus::Verified,
        ]);
        $before = $order->fresh()->getAttributes();
        $transactionBefore = $transaction->fresh()->getAttributes();
        $issue = "order-{$order->id}";

        $this->postJson(self::URL."/{$issue}/notes", ['body' => 'Checking our Topix account.'])
            ->assertStatus(201)
            ->assertJsonPath('data.notes_count', 1)
            ->assertJsonPath('data.status', 'OPEN');
        $this->assertSame($this->admin->id, AdminAuditLog::where('action', 'issue.note_added')->sole()->admin_id);

        $this->patchJson(self::URL."/{$issue}/acknowledge")->assertStatus(200)
            ->assertJsonPath('data.status', 'ACKNOWLEDGED')
            ->assertJsonPath('data.acknowledged_by', $this->admin->name)
            ->assertJsonPath('data.timeline.2.kind', 'acknowledged');
        $ackLog = AdminAuditLog::where('action', 'issue.acknowledged')->sole();
        $this->assertSame([$this->admin->id, 'orders', $order->id], [$ackLog->admin_id, $ackLog->subject_type, $ackLog->subject_id]);
        $this->assertEquals(['issue_type' => 'order_manual_review', 'status' => 'OPEN'], $ackLog->changes['before']);
        $this->assertEquals(['issue_type' => 'order_manual_review', 'status' => 'ACKNOWLEDGED'], $ackLog->changes['after']);

        $this->patchJson(self::URL."/{$issue}/resolve", ['note' => 'Will deliver by hand later.'])->assertStatus(200)
            ->assertJsonPath('data.status', 'RESOLVED')
            ->assertJsonPath('data.resolved_by', $this->admin->name)
            ->assertJsonPath('data.resolution_note', 'Will deliver by hand later.')
            ->assertJsonPath('data.timeline.3.kind', 'resolved')
            ->assertJsonPath('data.timeline.3.body', 'Will deliver by hand later.');
        $resolveLog = AdminAuditLog::where('action', 'issue.resolved')->sole();
        $this->assertSame([$this->admin->id, 'order_manual_review', 'ACKNOWLEDGED', 'RESOLVED', 'Will deliver by hand later.'], [
            $resolveLog->admin_id, $resolveLog->changes['after']['issue_type'], $resolveLog->changes['before']['status'], $resolveLog->changes['after']['status'], $resolveLog->changes['after']['note'],
        ]);

        // The order, its payment and its supplier binding are exactly as they were.
        $this->assertEquals($before, $order->fresh()->getAttributes());
        $this->assertEquals($transactionBefore, $transaction->fresh()->getAttributes());
        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
        $this->assertSame('topix', $order->fresh()->fulfillment_supplier);
        $this->assertSame('TPX-1', $order->fresh()->fulfillment_ref);

        // Resolved issues leave the active feed but can still be read with status RESOLVED.
        $this->assertSame([], array_column($this->getJson(self::URL)->json('data'), 'id'));
        $this->assertSame([$issue], array_column($this->getJson(self::URL.'?status=RESOLVED')->json('data'), 'id'));
        $this->patchJson(self::URL."/{$issue}/resolve", ['note' => 'Again'])->assertStatus(409);
    }

    public function test_a_new_order_issue_type_starts_open(): void
    {
        $order = $this->createOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed', 'payment_mismatch_flag' => true]);
        $issue = "order-{$order->id}";

        $this->getJson(self::URL."/{$issue}")->assertJsonPath('data.type', 'order_payment_mismatch');
        $this->patchJson(self::URL."/{$issue}/resolve", ['note' => 'Refunded the difference.'])->assertStatus(200)->assertJsonPath('data.status', 'RESOLVED');

        // The payment problem is settled in the order page. The order is still in manual review: that is a new issue.
        $order->update(['payment_mismatch_flag' => false]);

        $this->getJson(self::URL."/{$issue}")->assertJsonPath('data.type', 'order_manual_review')->assertJsonPath('data.status', 'OPEN');
        $this->assertSame([$issue], array_column($this->getJson(self::URL)->json('data'), 'id'));
    }

    public function test_resolving_an_alert_never_changes_its_order(): void
    {
        $order = $this->createOrder([
            'status' => OrderStatus::Processing, 'paid_at' => now()->subMinutes(40), 'fulfillment_supplier' => 'limblox',
            'fulfillment_request_ref' => '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7e',
        ]);
        $before = $order->fresh()->getAttributes();
        $alert = $this->alert(['type' => AlertType::OrderStuck, 'severity' => AlertSeverity::Critical, 'supplier' => 'limblox', 'order_id' => $order->id]);

        $this->patchJson(self::URL."/alert-{$alert->id}/resolve", ['note' => 'Checked with Limblox.'])->assertStatus(200);

        $this->assertEquals($before, $order->fresh()->getAttributes());
        $this->assertSame([AlertStatus::Resolved, 'Checked with Limblox.'], [$alert->fresh()->status, $alert->fresh()->resolution_note]);
    }

    public function test_no_secret_reaches_the_action_center(): void
    {
        config(['services.telegram.bot_token' => 'secret-bot-token', 'services.limblox.api_key' => 'limblox-secret-key']);
        $alert = $this->alert(['type' => AlertType::SyncFailure, 'severity' => AlertSeverity::Medium, 'supplier' => 'limblox', 'context' => ['supplier' => 'limblox', 'scope' => 'instant_transfer', 'error_category' => 'timeout', 'consecutive_failures' => 2]]);
        $order = $this->createOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed']);

        $bodies = [
            $this->getJson('/api/admin/action-center/summary')->getContent(),
            $this->getJson(self::URL)->getContent(),
            $this->getJson(self::URL."/alert-{$alert->id}")->getContent(),
            $this->getJson(self::URL."/order-{$order->id}")->getContent(),
        ];

        foreach ($bodies as $body) {
            $this->assertStringNotContainsString('secret-bot-token', $body);
            $this->assertStringNotContainsString('limblox-secret-key', $body);
        }
        $this->assertMatchesRegularExpression('/\p{Script=Khmer}/u', $this->getJson(self::URL."/alert-{$alert->id}")->json('data.next_step'));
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
}
