<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderStatus;
use App\Enums\PinCodeStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\FulfillmentAttempt;
use App\Models\Order;
use App\Models\PinCode;
use App\Services\Supplier\MockSmileOneDriver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\ReadsTelegramMessages;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class FulfillRobloxOrderTest extends TestCase
{
    use CreatesRobloxOrders, ReadsTelegramMessages, RefreshDatabase, RunsLiveCode;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.roblox.pin_driver' => 'stock', 'services.supplier.driver' => 'mock']);
        Queue::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
    }

    public function test_a_paid_order_gets_a_pin(): void
    {
        $this->mock(MockSmileOneDriver::class, fn (MockInterface $mock) => $mock->shouldNotReceive('fulfill'));
        $pin = PinCode::factory()->create();
        $order = $this->createRobloxOrder();

        FulfillOrderJob::dispatchSync($order);

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame("PIN-{$pin->id}", $order->supplier_ref);
        $this->assertSame('pin_stock', $order->fulfillment_method);
        $this->assertSame('stock', $order->fulfillment_supplier);
        $this->assertSame("PIN-{$pin->id}", $order->fulfillment_ref);
        $this->assertNull($order->delivered_pin);
        $this->assertTrue($order->pinCode->is($pin));
        $this->assertSame(PinCodeStatus::Used, $pin->fresh()->status);
        $this->assertSame('2025-01-01T12:00:00Z', $pin->fresh()->used_at->toIso8601ZuluString());

        $attempt = $order->fulfillmentAttempts->sole();
        $this->assertSame('pin_stock', $attempt->method);
        $this->assertSame(FulfillmentAttemptStatus::Success, $attempt->status);
        $this->assertSame('10.00', $attempt->cost_usd);
        $this->assertSame("PIN-{$pin->id}", $attempt->supplier_ref);
    }

    public function test_an_empty_stock_sends_the_order_to_manual_review_at_once(): void
    {
        $order = $this->createRobloxOrder();

        FulfillOrderJob::dispatchSync($order);

        $order->refresh();
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame('out_of_stock', $order->failure_reason);

        $attempt = FulfillmentAttempt::sole();
        $this->assertSame(FulfillmentAttemptStatus::Failed, $attempt->status);
        $this->assertStringContainsString('OUT_OF_STOCK', $attempt->error_message);
        Queue::assertNotPushed(NotifyAdminJob::class);
        $message = $this->messageOf(Queue::pushed(SendOrderTelegramNotificationJob::class)->sole());
        $this->assertSame(
            [AdminAlert::ManualReview->title(), $order->order_number, 'out_of_stock'],
            [$message[1], $message['Order'], $message['Reason']],
        );
        $this->assertArrayNotHasKey('Supplier', $message);
    }

    public function test_running_twice_uses_one_pin(): void
    {
        PinCode::factory()->count(6)->create();
        $order = $this->createRobloxOrder();

        FulfillOrderJob::dispatchSync($order);
        FulfillOrderJob::dispatchSync($order);

        $this->assertSame(5, PinCode::where('status', PinCodeStatus::Available)->count());
        $this->assertSame(1, FulfillmentAttempt::count());
    }

    /**
     * The worker can stop between the reservation and the end of the delivery.
     */
    public function test_a_second_try_uses_the_pin_that_is_already_reserved(): void
    {
        PinCode::factory()->create();
        $order = $this->createRobloxOrder(['status' => OrderStatus::Processing]);
        $reserved = PinCode::factory()->reservedFor($order)->create();

        FulfillOrderJob::dispatchSync($order);

        $this->assertSame(PinCodeStatus::Used, $reserved->fresh()->status);
        $this->assertSame(1, PinCode::where('status', PinCodeStatus::Available)->count());
    }

    public function test_other_games_still_use_their_supplier_and_record_the_attempt(): void
    {
        $order = $this->createOrder(['status' => OrderStatus::Paid]);

        FulfillOrderJob::dispatchSync($order);

        $order->refresh();
        $this->assertSame('api_direct', $order->fulfillment_method);
        $this->assertSame('mock', $order->fulfillment_supplier);
        $this->assertSame($order->supplier_ref, $order->fulfillment_ref);
        $this->assertSame($order->supplier_ref, FulfillmentAttempt::sole()->supplier_ref);
        $this->assertSame(1, Order::whereDoesntHave('pinCode')->count());
    }
}
