<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Exceptions\IssueStateInvalidException;
use App\Models\AdminAuditLog;
use App\Models\AdminIssueNote;
use App\Models\User;
use App\Services\ActionCenter\ActionCenterService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesOrders;
use Tests\Support\RacesProcesses;
use Tests\TestCase;

/**
 * Real processes with MySQL. Runs only with a copy of phpunit.xml that has DB_CONNECTION=mysql.
 */
class ActionCenterRaceTest extends TestCase
{
    use CreatesOrders, DatabaseMigrations, RacesProcesses;

    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL and pcntl.');
        }
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        $this->adminId = (int) User::where('role', 'admin')->value('id');
    }

    public function test_four_admins_acknowledging_at_once_leave_one_acknowledgement(): void
    {
        $order = $this->createOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear', 'updated_at' => now()->subMinutes(10)]);
        $before = $order->fresh()->getAttributes();
        $issue = "order-{$order->id}";
        $acknowledge = function () use ($issue): int {
            try {
                app(ActionCenterService::class)->acknowledge($issue, $this->adminId);

                return 200;
            } catch (IssueStateInvalidException) {
                return 409;
            }
        };

        $answers = $this->race([$acknowledge, $acknowledge, $acknowledge, $acknowledge]);

        $this->assertSame([200, 200, 200, 200], $answers);
        $this->assertSame(1, AdminIssueNote::where('order_id', $order->id)->where('action', AdminIssueNote::ACKNOWLEDGED)->count());
        $this->assertSame(1, AdminAuditLog::where('action', 'issue.acknowledged')->where('subject_id', $order->id)->count());
        $this->assertEquals($before, $order->fresh()->getAttributes());
        $this->assertSame('ACKNOWLEDGED', app(ActionCenterService::class)->get($issue)['status']);
    }

    public function test_three_admins_resolving_at_once_resolve_once_and_never_touch_the_order(): void
    {
        $order = $this->createOrder([
            'status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed', 'paid_at' => now()->subMinutes(30),
            'fulfillment_supplier' => 'topix', 'updated_at' => now()->subMinutes(10),
        ]);
        $before = $order->fresh()->getAttributes();
        $issue = "order-{$order->id}";
        $resolve = function () use ($issue): int {
            try {
                app(ActionCenterService::class)->resolve($issue, $this->adminId, 'Checked with the supplier.');

                return 200;
            } catch (IssueStateInvalidException) {
                return 409;
            }
        };

        $answers = $this->race([$resolve, $resolve, $resolve]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame([200, 409, 409], $sorted);
        $this->assertSame(1, AdminIssueNote::where('order_id', $order->id)->where('action', AdminIssueNote::RESOLVED)->count());
        $this->assertSame(1, AdminAuditLog::where('action', 'issue.resolved')->where('subject_id', $order->id)->count());
        $this->assertEquals($before, $order->fresh()->getAttributes());
        $detail = app(ActionCenterService::class)->get($issue);
        $this->assertSame(['RESOLVED', 'Checked with the supplier.'], [$detail['status'], $detail['resolution_note']]);
    }
}
