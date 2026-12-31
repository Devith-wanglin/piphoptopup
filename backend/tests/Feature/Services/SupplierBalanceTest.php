<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AlertStatus;
use App\Enums\AlertType;
use App\Enums\OrderStatus;
use App\Jobs\CheckSupplierBalanceJob;
use App\Jobs\DeliverAlertNotificationJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\AdminAuditLog;
use App\Models\InventoryAlert;
use App\Models\NotificationDelivery;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Alerts\AlertMessage;
use App\Services\Inventory\SupplierBalanceService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * The owner has to hear early that the wallet at Topix or Limblox runs empty.
 */
class SupplierBalanceTest extends TestCase
{
    use CreatesRobloxOrders, FakesLimblox, FakesTopix, RefreshDatabase, RunsDeliveries;

    private string $limblox = '9.93';

    private float $topix = 5.47;

    private string $orderStatus = 'completed';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        // Without the messages that are sent, but the jobs of an order still run.
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class, CheckSupplierBalanceJob::class, DeliverAlertNotificationJob::class]);
        config(['app.name' => 'TopUpKH']);
        $this->travelTo('2026-12-31 12:00:00');
        $this->fakeLimblox([
            '/balance' => fn () => Factory::response($this->limbloxBalance($this->limblox)),
            '/orders/*' => fn () => Factory::response($this->limbloxOrder($this->orderStatus)),
        ]);
        $this->fakeTopix(['/topix_api_balance' => fn () => Factory::response(['code' => '200', 'balance' => $this->topix, 'currency' => 'USD'])]);
    }

    public function test_both_balances_are_saved_without_an_alert_while_there_is_enough(): void
    {
        $this->check('topix', 'limblox');

        $this->assertSame([['topix', '5.4700'], ['limblox', '9.9300']], Supplier::orderBy('id')->get()->map(fn (Supplier $supplier): array => [$supplier->code, $supplier->balance_usd])->all());
        $this->assertSame('2026-12-31 12:00:00', Supplier::firstOrFail()->balance_checked_at->toDateTimeString());
        $this->assertDatabaseCount('inventory_alerts', 0);
    }

    public function test_a_low_balance_opens_one_alert_with_everything_the_owner_needs(): void
    {
        $this->topix = 4.999;
        $this->check('topix');
        $this->check('topix');

        $alert = InventoryAlert::sole();
        $this->assertSame([AlertType::LowBalance, 'HIGH', AlertStatus::Open, 'topix'], [$alert->type, $alert->severity->value, $alert->status, $alert->supplier->code]);
        $this->assertDatabaseCount('notification_deliveries', 1);
        Bus::assertDispatchedTimes(DeliverAlertNotificationJob::class, 1);

        $alert->update(['context' => [...$alert->context, 'balance_usd' => '4.12']]);
        $this->assertSame(implode("\n", [
            '<b>🔴 [TopUpKH] សមតុល្យអ្នកផ្គត់ផ្គង់ជិតអស់ / Low supplier balance</b>',
            'អ្នកផ្គត់ផ្គង់ / Supplier: <code>Topix</code>',
            'សមតុល្យ / Balance: <code>$4.12</code>',
            'កម្រិតជូនដំណឹង / Alert limit: <code>$5.00</code>',
            'ហ្គេម / Games: <code>MLBB / Free Fire</code>',
            'សូមបញ្ចូលលុយទៅ wallet របស់ Topix ឥឡូវនេះ ដើម្បីកុំឱ្យការលក់ឈប់។',
            'Please top up the Topix wallet now, so that the sale does not stop.',
        ]), AlertMessage::text($alert->fresh()));
    }

    /**
     * Exactly the limit is enough.
     */
    #[TestWith(['5.00', 0])]
    #[TestWith(['4.99', 1])]
    #[TestWith(['0.00', 1])]
    #[TestWith(['-1.00', 1])]
    public function test_only_a_balance_below_the_limit_is_low(string $balance, int $alerts): void
    {
        $this->limblox = $balance;

        $this->check('limblox');

        $this->assertDatabaseCount('inventory_alerts', $alerts);
    }

    /**
     * @param  list<array{int, string}>  $steps  minutes that pass, and the balance after them
     */
    #[DataProvider('reminders')]
    public function test_the_owner_is_reminded_but_not_flooded(array $steps, int $messages): void
    {
        foreach ($steps as [$minutes, $balance]) {
            $this->travel($minutes)->minutes();
            $this->limblox = $balance;
            $this->check('limblox');
        }

        $this->assertDatabaseCount('notification_deliveries', $messages);
        $this->assertSame(1, InventoryAlert::count());
    }

    /**
     * @return array<string, array{list<array{int, string}>, int}>
     */
    public static function reminders(): array
    {
        return [
            'nothing changes for almost six hours' => [[[0, '4.50'], [300, '4.50'], [59, '4.50']], 1],
            'after six hours' => [[[0, '4.50'], [360, '4.50']], 2],
            'and after six more, counted from the last message' => [[[0, '4.50'], [360, '4.50'], [355, '4.50'], [5, '4.50']], 3],
            'one dollar less' => [[[0, '4.50'], [5, '3.50']], 2],
            'less than one dollar less' => [[[0, '4.50'], [5, '3.51']], 1],
            'many small orders together' => [[[0, '4.50'], [5, '4.10'], [5, '3.70'], [5, '3.49']], 2],
            'below the last dollar' => [[[0, '1.20'], [5, '0.99']], 2],
            'only once below the last dollar' => [[[0, '1.20'], [5, '0.99'], [5, '0.80'], [5, '0.50']], 2],
            'more money that is not enough' => [[[0, '1.50'], [5, '4.80'], [5, '4.20']], 1],
        ];
    }

    public function test_the_owner_hears_once_that_the_money_has_arrived(): void
    {
        $this->limblox = '3.00';
        $this->check('limblox');
        $low = InventoryAlert::sole();

        $this->limblox = '25.00';
        $this->travel(5)->minutes();
        $this->check('limblox');
        $this->travel(7)->hours();
        $this->check('limblox');

        $this->assertSame(AlertStatus::Resolved, $low->fresh()->status);
        $restored = InventoryAlert::where('type', AlertType::BalanceRestored)->sole();
        $this->assertDatabaseCount('notification_deliveries', 2);
        $message = AlertMessage::text($restored);
        $this->assertStringStartsWith('<b>🟢 [TopUpKH] សមតុល្យត្រូវបានបញ្ចូលឡើងវិញ / Balance Restored</b>', $message);
        $this->assertStringContainsString('<code>LimbLox</code>', $message);
        $this->assertStringContainsString('<code>$25.00</code>', $message);
        $this->assertStringContainsString('<code>Roblox</code>', $message);

        // Low again is news again.
        $this->limblox = '2.00';
        $this->check('limblox');
        $this->assertDatabaseCount('notification_deliveries', 3);
        $this->assertSame(AlertStatus::Resolved, $restored->fresh()->status);
    }

    public function test_an_unknown_balance_changes_nothing(): void
    {
        $this->limblox = '3.00';
        $this->check('limblox');
        $this->limblox = 'unknown';

        $this->travel(5)->minutes();
        $this->check('limblox');

        $this->assertSame(['3.0000', '2026-12-31 12:00:00'], [$this->supplier()->balance_usd, $this->supplier()->balance_checked_at->toDateTimeString()]);
        $this->assertSame(1, InventoryAlert::whereIn('status', [AlertStatus::Open])->count());
    }

    /**
     * The drivers use the balance of the last minute before every order.
     */
    public function test_the_check_also_renews_the_balance_that_the_drivers_use(): void
    {
        Cache::put('limblox.balance', $this->limbloxBalance('0.10'), 60);

        $this->check('limblox');

        $this->assertSame('9.93', Cache::get('limblox.balance')['balanceUsd']);
    }

    public function test_the_scheduler_only_queues_a_check_for_every_supplier_with_a_key(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())->sole(fn (Event $event): bool => $event->description === 'suppliers:check-balances');
        $this->assertSame('*/5 * * * *', $event->expression);

        config(['services.topix.api_key' => null]);
        $event->run($this->app);

        $this->assertSame(['limblox'], Bus::dispatched(CheckSupplierBalanceJob::class)->map(fn (CheckSupplierBalanceJob $job): string => $job->supplier)->all());
        $this->assertSame('low', Bus::dispatched(CheckSupplierBalanceJob::class)->first()->queue);
        Http::assertNothingSent();
    }

    /**
     * After a delivery and after a refusal, for example because the balance was too low.
     */
    #[TestWith(['completed'])]
    #[TestWith(['failed'])]
    public function test_the_balance_is_checked_right_after_an_order(string $status): void
    {
        // The payment of a test is no real money, so it only works with the sandbox key.
        config(['services.limblox.api_key' => self::LIMBLOX_SANDBOX_KEY]);
        $this->topixPackage('robux_viaid:100');
        $this->orderStatus = $status;
        $order = $this->createRobloxOrder(['roblox_user_id' => 156], 'robux_viaid:100');

        $this->deliver($order);

        $this->assertSame($status === 'completed' ? OrderStatus::Completed : OrderStatus::ManualReview, $order->status);
        Bus::assertDispatched(CheckSupplierBalanceJob::class, fn (CheckSupplierBalanceJob $job): bool => $job->supplier === 'limblox');
    }

    public function test_an_admin_changes_the_limit_and_sees_every_balance(): void
    {
        Sanctum::actingAs($admin = User::where('role', 'admin')->firstOrFail());
        $this->limblox = '4.00';
        $this->check('topix', 'limblox');
        $this->getJson('/api/admin/alerts/summary')->assertJsonPath('data.low_balances', [
            ['code' => 'limblox', 'name' => 'LimbLox', 'balance_usd' => '4.00', 'low_balance_usd' => '5.00'],
        ]);

        $this->patchJson('/api/admin/suppliers/limblox', ['low_balance_usd' => '3.50'])->assertStatus(200)->assertJsonPath('data', [
            'balance_usd' => '4.00', 'checked_at' => '2026-12-31T12:00:00Z', 'low_balance_usd' => '3.50', 'is_low' => false, 'is_counted' => false,
        ]);

        $this->getJson('/api/admin/suppliers')->assertJsonPath('data.1.balance.low_balance_usd', '3.50')->assertJsonPath('data.0.balance.low_balance_usd', '5.00');
        $this->getJson('/api/admin/alerts/summary')->assertJsonPath('data.low_balances', []);
        // Nobody has added money, so there is no message about it.
        $this->assertSame([[AlertType::LowBalance, AlertStatus::Resolved]], InventoryAlert::all()->map(fn (InventoryAlert $alert): array => [$alert->type, $alert->status])->all());
        $this->assertSame(1, NotificationDelivery::count());
        $this->assertSame([$admin->id, ['before' => ['low_balance_usd' => null], 'after' => ['low_balance_usd' => '3.50']]], [
            AdminAuditLog::where('action', 'supplier.balance_limit')->sole()->admin_id, AdminAuditLog::where('action', 'supplier.balance_limit')->sole()->changes,
        ]);

        // A higher limit can make the balance low at once.
        $this->patchJson('/api/admin/suppliers/limblox', ['low_balance_usd' => '20'])->assertJsonPath('data.is_low', true);
        $this->assertSame(2, NotificationDelivery::count());
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[TestWith([[]])]
    #[TestWith([['low_balance_usd' => '-1']])]
    #[TestWith([['low_balance_usd' => '1.234']])]
    #[TestWith([['low_balance_usd' => 'much']])]
    public function test_the_limit_must_be_an_amount(array $body): void
    {
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());

        $this->patchJson('/api/admin/suppliers/limblox', $body)->assertStatus(400);
        $this->patchJson('/api/admin/suppliers/nexus', ['low_balance_usd' => '5'])->assertStatus(404)->assertJsonPath('error.code', 'SUPPLIER_NOT_FOUND');
        $this->assertNull($this->supplier()->low_balance_usd);
    }

    public function test_the_issue_in_the_action_center_is_in_khmer(): void
    {
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
        $this->limblox = '4.00';
        $this->check('limblox');
        $this->limblox = '40.00';
        $this->check('limblox');

        $issues = collect($this->getJson('/api/admin/action-center/issues?status=ALL')->json('data'));
        $texts = $issues->map(fn (array $issue): string => $issue['title'].$this->getJson("/api/admin/action-center/issues/{$issue['id']}")->json('data.description'))->implode("\n");

        $this->assertStringContainsString('សមតុល្យត្រូវបានបញ្ចូលឡើងវិញ', $texts);
        $this->assertStringContainsString('$40.00', $texts);
    }

    public function test_mock_mode_invents_a_balance_and_asks_nobody(): void
    {
        config(['services.mode' => 'mock', 'services.topix.api_key' => null, 'services.limblox.api_key' => null]);

        $this->check('topix', 'limblox');

        $this->assertSame(0, Supplier::whereNull('balance_usd')->count());
        Http::assertNothingSent();
    }

    private function check(string ...$suppliers): void
    {
        array_map($this->app->make(SupplierBalanceService::class)->check(...), $suppliers);
    }

    private function supplier(string $code = 'limblox'): Supplier
    {
        return Supplier::where('code', $code)->sole();
    }
}
