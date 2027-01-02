<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\PinCodeStatus;
use App\Exceptions\PermanentSupplierException;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use App\Services\Supplier\RobloxPinDriver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class RobloxPinDriverTest extends TestCase
{
    use CreatesRobloxOrders, RefreshDatabase, RunsLiveCode;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.roblox.pin_driver' => 'stock']);
        Queue::fake([NotifyAdminJob::class]);
        $this->seed(DatabaseSeeder::class);
    }

    public function test_it_reserves_a_pin_for_the_order_and_never_logs_the_code(): void
    {
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logs): void {
            $logs[] = json_encode([$log->message, $log->context]);
        });
        $pin = PinCode::factory()->create(['code' => 'ABCD-1234-5678']);
        $order = $this->createRobloxOrder();

        $result = $this->driver()->fulfill($order);

        $this->assertSame(['success' => true, 'supplier_ref' => "PIN-{$pin->id}"], $result);
        $this->assertSame(PinCodeStatus::Reserved, $pin->fresh()->status);
        $this->assertSame($order->id, $pin->fresh()->order_id);
        $this->assertStringContainsString('****5678', implode($logs));
        $this->assertStringNotContainsString('1234', implode($logs));
    }

    public function test_it_fails_without_a_pin_of_the_value(): void
    {
        PinCode::factory()->create(['value_usd' => 25]);

        $this->assertFailure($this->createRobloxOrder(), 'out_of_stock', 'OUT_OF_STOCK');
    }

    public function test_it_fails_when_the_package_has_no_value(): void
    {
        PinCode::factory()->create();
        $order = $this->createRobloxOrder();
        Package::where('primary_sku', 'RBX-PIN-10')->update(['primary_sku' => 'RBX-TEN']);

        $this->assertFailure($order->fresh(), 'unsupported_value', 'UNSUPPORTED_VALUE: the SKU RBX-TEN');
        $this->assertDatabaseHas('pin_codes', ['status' => 'available']);
    }

    public function test_production_refuses_the_mock_driver(): void
    {
        config(['services.roblox.pin_driver' => 'mock']);
        PinCode::factory()->create();
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->assertFailure($this->createRobloxOrder(), null, 'must not run in production');
        $this->assertDatabaseHas('pin_codes', ['status' => 'available']);
    }

    /**
     * A developer may use the real Bakong on a computer, and then a customer would pay real money for an invented code.
     */
    public function test_real_payments_refuse_the_mock_driver_everywhere(): void
    {
        config(['services.roblox.pin_driver' => 'mock', 'services.bakong.driver' => 'real']);
        PinCode::factory()->create();

        $this->assertFailure($this->createRobloxOrder(), null, 'are invented');
        $this->assertDatabaseHas('pin_codes', ['status' => 'available']);
    }

    public function test_production_accepts_the_real_stock_and_development_the_mock(): void
    {
        PinCode::factory()->count(2)->create();
        config(['services.roblox.pin_driver' => 'mock']);
        $this->assertTrue($this->driver()->fulfill($this->createRobloxOrder())['success']);

        config(['services.roblox.pin_driver' => 'stock']);
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertTrue($this->driver()->fulfill($this->createRobloxOrder())['success']);
    }

    public function test_it_refuses_an_unknown_driver(): void
    {
        config(['services.roblox.pin_driver' => 'fazercards']);

        $this->assertFailure($this->createRobloxOrder(), null, '[fazercards] is not implemented');
    }

    public function test_it_warns_the_admin_once_per_day_when_few_pins_are_left(): void
    {
        PinCode::factory()->count(7)->create();

        $this->driver()->fulfill($this->createRobloxOrder());
        $this->driver()->fulfill($this->createRobloxOrder());
        Queue::assertNothingPushed();

        $this->driver()->fulfill($this->createRobloxOrder());
        $this->driver()->fulfill($this->createRobloxOrder());

        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::LowPinStock
            && $job->details === ['value' => '$10', 'available' => '4']);

        $this->travel(25)->hours();
        $this->driver()->fulfill($this->createRobloxOrder());
        Queue::assertPushed(NotifyAdminJob::class, 2);
    }

    private function driver(): RobloxPinDriver
    {
        return $this->app->make(RobloxPinDriver::class);
    }

    private function assertFailure(Order $order, ?string $reason, string $message): void
    {
        try {
            $this->driver()->fulfill($order);
            $this->fail('The driver delivered the order.');
        } catch (PermanentSupplierException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }
}
