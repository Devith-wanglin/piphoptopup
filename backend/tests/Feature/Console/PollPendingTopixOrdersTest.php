<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

class PollPendingTopixOrdersTest extends TestCase
{
    use CreatesOrders, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string COMMAND = 'topix:poll-pending';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2025-01-01 12:00:00');
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
    }

    #[DataProvider('answers')]
    public function test_the_answer_of_topix_settles_an_order(string $answer, OrderStatus $status, int $settled): void
    {
        $this->fakeTopix(['/track_order' => $this->tracked($answer)]);
        $order = $this->sentOrder();

        $this->artisan(self::COMMAND)->expectsOutput("Checked: 1, settled: {$settled}, errors: 0")->assertSuccessful();

        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame('TPX-1', $this->requestsTo('/track_order')[0]['order_id']);
    }

    /**
     * @return array<string, array{string, OrderStatus, int}>
     */
    public static function answers(): array
    {
        return [
            'delivered' => ['successful', OrderStatus::Completed, 1],
            'failed' => ['error', OrderStatus::Failed, 1],
            'cancelled' => ['cancelled', OrderStatus::Failed, 1],
            'still working' => ['pending', OrderStatus::Processing, 0],
            'not documented' => ['on_hold', OrderStatus::Processing, 0],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('ordersWithoutAQuestion')]
    public function test_topix_is_only_asked_about_orders_whose_report_is_missing(array $attributes): void
    {
        $this->fakeTopix();
        $this->sentOrder($attributes);

        $this->artisan(self::COMMAND)->expectsOutput('Checked: 0, settled: 0, errors: 0')->assertSuccessful();

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function ordersWithoutAQuestion(): array
    {
        return [
            'completed' => [['status' => OrderStatus::Completed]],
            'waits for an admin' => [['status' => OrderStatus::ManualReview]],
            'at another supplier' => [['fulfillment_supplier' => 'nexus']],
            'not accepted yet' => [['fulfillment_ref' => null]],
        ];
    }

    #[DataProvider('queues')]
    public function test_each_run_asks_about_two_orders_and_the_next_run_continues(int $orders, array $asked): void
    {
        for ($i = 1; $i <= $orders; $i++) {
            $this->sentOrder(['fulfillment_ref' => "TPX-{$i}"]);
        }
        $this->fakeTopix(['/track_order' => fn (): PromiseInterface => $this->tracked('pending')]);

        foreach (range(1, 3) as $run) {
            $this->artisan(self::COMMAND)->assertSuccessful();
        }

        $this->assertSame(
            $asked,
            array_map(fn (Request $request): string => $request['order_id'], $this->requestsTo('/track_order')),
        );
    }

    /**
     * @return array<string, array{int, list<string>}>
     */
    public static function queues(): array
    {
        return [
            'one order' => [1, ['TPX-1', 'TPX-1', 'TPX-1']],
            'a full run has no empty run after it' => [2, ['TPX-1', 'TPX-2', 'TPX-1', 'TPX-2', 'TPX-1', 'TPX-2']],
            'three orders' => [3, ['TPX-1', 'TPX-2', 'TPX-3', 'TPX-1', 'TPX-2']],
        ];
    }

    /**
     * Topix allows 20 questions per minute, and customers who are ordering need some of them.
     */
    public function test_a_minute_of_polling_leaves_questions_for_customers(): void
    {
        foreach (range(1, 5) as $i) {
            $this->sentOrder(['fulfillment_ref' => "TPX-{$i}"]);
        }
        $this->fakeTopix(['/track_order' => fn (): PromiseInterface => $this->tracked('pending')]);

        foreach (range(1, 6) as $run) {
            $this->artisan(self::COMMAND)->assertSuccessful();
        }

        $this->assertLessThanOrEqual(12, count($this->requestsTo('/track_order')));
    }

    #[DataProvider('problems')]
    public function test_a_problem_at_topix_ends_the_run(PromiseInterface|callable $answer, int $asked): void
    {
        $this->fakeTopix(['/track_order' => $answer]);
        $orders = [$this->sentOrder(), $this->sentOrder(['fulfillment_ref' => 'TPX-2'])];

        $this->artisan(self::COMMAND)->expectsOutput("Checked: {$asked}, settled: 0, errors: {$asked}")->assertSuccessful();

        foreach ($orders as $order) {
            $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        }
    }

    /**
     * @return array<string, array{PromiseInterface|callable, int}>
     */
    public static function problems(): array
    {
        return [
            'timeout' => [Factory::failedConnection(), 1],
            'too many requests' => [Factory::response(['code' => '429', 'message' => 'Slow down'], 429), 1],
            // This says something about the order and not about Topix.
            'unknown order' => [Factory::response(['code' => '404', 'message' => 'Order not found'], 404), 2],
        ];
    }

    #[DataProvider('patience')]
    public function test_an_admin_takes_over_when_topix_needs_too_long(string $sku, string $lastTime, string $tooLate): void
    {
        $this->fakeTopix(['/track_order' => $this->tracked('pending')]);
        $order = $this->sentOrder(sku: $sku);

        $this->travelTo($lastTime);
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);

        $this->travelTo($tooLate);
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertManualReview($order->refresh(), 'delivery_unclear', 'topix', 'TPX-1');
        $this->assertSame('TIMEOUT: Topix has not delivered TPX-1 yet.', $order->fulfillmentAttempts()->sole()->error_message);
    }

    /**
     * The orders were paid on 2025-01-01 at 11:50.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function patience(): array
    {
        return [
            'diamonds' => ['mlbb:55', '2025-01-01 12:10:00', '2025-01-01 12:10:01'],
            'Robux, which Roblox can hold back for a week' => ['robux_viaid:100', '2025-01-09 11:50:00', '2025-01-09 11:50:01'],
        ];
    }

    public function test_an_admin_also_takes_over_when_topix_never_answers(): void
    {
        $this->fakeTopix(['/track_order' => Http::failedConnection()]);
        $order = $this->sentOrder(['paid_at' => '2025-01-01 11:30:00']);

        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertManualReview($order->refresh(), 'delivery_unclear', 'topix', 'TPX-1');
    }

    public function test_the_admin_hears_about_a_failed_order(): void
    {
        $this->fakeTopix(['/track_order' => $this->tracked('error')]);
        $this->sentOrder();

        $this->artisan(self::COMMAND)->assertSuccessful();

        Bus::assertNotDispatched(NotifyAdminJob::class);
        $message = $this->messageOf(Bus::dispatched(SendOrderTelegramNotificationJob::class)->sole());
        $this->assertSame(AdminAlert::DeliveryFailed->title(), $message[1]);
    }

    /**
     * The order is failed already, so the polling does not ask again. The webhook of Topix brings the alert.
     */
    public function test_an_alert_that_cannot_be_queued_does_not_stop_the_other_orders(): void
    {
        $this->fakeTopix(['/track_order' => $this->tracked('error')]);
        $orders = [
            $this->sentOrder(['fulfillment_request_ref' => 'REF-1']),
            $this->sentOrder(['order_number' => 'TKH-20250101-0002', 'fulfillment_ref' => 'TPX-2', 'fulfillment_request_ref' => 'REF-2']),
        ];

        $this->withoutQueue(fn () => $this->artisan(self::COMMAND)->expectsOutput('Checked: 2, settled: 0, errors: 2'));

        foreach ($orders as $order) {
            $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
            $this->sendTopixWebhook(['order_reference' => $order->fulfillment_request_ref, 'order_status' => 'error'])->assertStatus(200);
        }
        Bus::assertDispatchedTimes(SendOrderTelegramNotificationJob::class, 2);
    }

    public function test_it_is_scheduled_every_ten_seconds_without_overlapping(): void
    {
        $events = array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event): bool => $event->description === self::COMMAND,
        );

        $this->assertCount(1, $events);
        $event = reset($events);
        $this->assertSame(10, $event->repeatSeconds);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    /**
     * An order that Topix has accepted.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function sentOrder(array $attributes = [], string $sku = 'mlbb:55'): Order
    {
        return $this->createOrder([
            'status' => OrderStatus::Processing,
            'paid_at' => '2025-01-01 11:50:00',
            'fulfillment_supplier' => 'topix',
            'fulfillment_ref' => 'TPX-1',
            ...$attributes,
        ], $this->topixPackage($sku));
    }
}
