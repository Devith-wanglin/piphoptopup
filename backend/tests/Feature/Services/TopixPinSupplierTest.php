<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Enums\PinCodeStatus;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\PinCode;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Roblox gift cards in Robux. Topix gives the code only as an answer to /track_order.
 */
class TopixPinSupplierTest extends TestCase
{
    use CreatesOrders, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string CODE = 'ABCD-1234-5678';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2025-01-01 12:00:00');
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
    }

    public function test_a_paid_order_buys_one_card_and_never_logs_its_code(): void
    {
        $this->fakeTopix(['/track_order' => $this->delivered()]);
        $order = $this->paidOrder();
        $logs = $this->recordLogs();

        $this->deliver($order);
        $this->deliver($order);

        [$request] = $this->requestsTo('/topix_reseller_topup_api');
        $this->assertCount(1, $this->requestsTo('/topix_reseller_topup_api'));
        $this->assertSame([
            'game' => 'roblox',
            'userid' => 'Builder_KH',
            'denom' => '50 Robux',
            'reference' => "TOPUKH-{$order->idempotencyKey()}",
            'api_key' => 'test-key',
        ], $request->data());
        $pin = PinCode::sole();
        $this->assertSame([PinCodeStatus::Used, $order->id, null, self::CODE], [$pin->status, $pin->order_id, $pin->value_usd, $pin->code]);
        $this->assertStringNotContainsString('5678', json_encode(DB::table('pin_codes')->sole()));
        $this->assertSame(
            [OrderStatus::Completed, "PIN-{$pin->id}", 'topix', 'TPX-1', 'pin_stock'],
            [$order->status, $order->supplier_ref, $order->fulfillment_supplier, $order->fulfillment_ref, $order->fulfillment_method],
        );
        $this->assertSame('0.80', $order->fulfillmentAttempts()->sole()->cost_usd);
        $this->assertStringContainsString('****5678', implode("\n", (array) $logs));
        $this->assertStringNotContainsString('1234-5678', implode("\n", (array) $logs));
        // No stock is low, because these cards never come from the stock.
        Bus::assertNotDispatched(NotifyAdminJob::class);
        Bus::assertDispatchedTimes(SendOrderTelegramNotificationJob::class, 1);
    }

    public function test_the_polling_finds_a_code_that_comes_later(): void
    {
        $this->fakeTopix(['/track_order' => Http::sequence([$this->tracked('pending'), $this->tracked('pending')])
            ->whenEmpty($this->delivered())]);
        $order = $this->paidOrder();

        $this->deliver($order);
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->artisan('topix:poll-pending')->expectsOutput('Checked: 1, settled: 0, errors: 0');
        $this->artisan('topix:poll-pending')->expectsOutput('Checked: 1, settled: 1, errors: 0');

        $this->assertHasCode($order);
        $this->assertCount(1, $this->requestsTo('/topix_reseller_topup_api'));
    }

    /**
     * Topix sends a webhook again after 10 and 60 seconds when our answer was not a success.
     */
    public function test_the_webhook_fetches_the_code_and_fails_as_long_as_there_is_none(): void
    {
        $this->fakeTopix(['/track_order' => Http::sequence([$this->tracked('pending')])
            ->pushFailedConnection()
            ->whenEmpty($this->delivered())]);
        $order = $this->paidOrder();
        $this->deliver($order);
        $report = ['order_reference' => $order->fulfillment_request_ref, 'order_status' => 'successful'];

        $this->sendTopixWebhook($report)->assertStatus(500);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);

        $this->sendTopixWebhook($report)->assertStatus(200);
        $this->sendTopixWebhook($report)->assertStatus(200);
        $this->assertHasCode($order);
        $this->assertDatabaseCount('pin_codes', 1);
    }

    public function test_a_late_report_also_completes_an_order_that_waits_for_an_admin(): void
    {
        $this->fakeTopix(['/track_order' => $this->delivered()]);
        $order = $this->sentOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear']);

        $this->sendTopixWebhook(['order_reference' => 'REF-1', 'order_status' => 'successful'])->assertStatus(200);

        $this->assertHasCode($order);
    }

    /**
     * The customer may have the money back already, so an admin has to decide.
     */
    public function test_a_late_report_brings_no_code_to_a_failed_order(): void
    {
        $this->fakeTopix(['/track_order' => $this->delivered()]);
        $order = $this->sentOrder(['status' => OrderStatus::Failed, 'failure_reason' => 'supplier_failed']);

        $this->sendTopixWebhook(['order_reference' => 'REF-1', 'order_status' => 'successful'])->assertStatus(200);

        $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
        $this->assertDatabaseCount('pin_codes', 0);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::DeliveryUnclear);
        Bus::assertNotDispatched(SendOrderTelegramNotificationJob::class);
    }

    public function test_a_card_that_topix_could_not_deliver_fails_and_the_admin_hears_about_it(): void
    {
        $this->fakeTopix(['/track_order' => $this->tracked('error')]);
        $order = $this->paidOrder();

        $this->deliver($order);
        $this->artisan('topix:poll-pending')->expectsOutput('Checked: 1, settled: 1, errors: 0');

        $this->assertSame([OrderStatus::Failed, 'supplier_failed'], [$order->fresh()->status, $order->fresh()->failure_reason]);
        $this->assertDatabaseCount('pin_codes', 0);
        Bus::assertNotDispatched(NotifyAdminJob::class);
        $message = $this->messageOf(Bus::dispatched(SendOrderTelegramNotificationJob::class)->sole());
        $this->assertSame(AdminAlert::DeliveryFailed->title(), $message[1]);
    }

    public function test_a_card_without_a_code_is_never_completed_and_does_not_block_other_orders(): void
    {
        $this->fakeTopix(['/track_order' => fn (Request $request): PromiseInterface => $this->tracked('successful', extra: ['sn' => 'SECRET-SN'])]);
        $order = $this->sentOrder();
        $topUp = $this->sentOrder(['fulfillment_ref' => 'TPX-2', 'fulfillment_request_ref' => 'REF-2'], sku: 'mlbb:55');
        $logs = $this->recordLogs();

        $this->artisan('topix:poll-pending')->expectsOutput('Checked: 2, settled: 1, errors: 1');

        $this->assertSame([OrderStatus::Processing, OrderStatus::Completed], [$order->fresh()->status, $topUp->fresh()->status]);
        $this->assertStringContainsString('"fields":["order_status","order_id","reference","message","sn"]', implode("\n", (array) $logs));
        $this->assertStringNotContainsString('SECRET-SN', implode("\n", (array) $logs));

        $this->travel(21)->minutes();
        $this->artisan('topix:poll-pending');

        $this->assertManualReview($order->refresh(), 'delivery_unclear', 'topix', 'TPX-1');
    }

    /**
     * Two customers with the same code would be a customer without a card.
     */
    public function test_a_code_that_we_already_have_goes_to_nobody_else(): void
    {
        PinCode::factory()->create(['code' => self::CODE, 'status' => PinCodeStatus::Used]);
        $this->fakeTopix(['/track_order' => $this->delivered()]);
        $order = $this->paidOrder();

        $this->deliver($order);

        $this->assertManualReview($order, 'delivery_unclear', 'topix', 'TPX-1');
        $this->assertDatabaseCount('pin_codes', 1);
    }

    public function test_an_admin_who_has_sent_the_code_completes_the_order_without_the_stock(): void
    {
        config(['services.roblox.pin_driver' => 'stock']);
        PinCode::factory()->create();
        $order = $this->sentOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed']);
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'completed'])->assertStatus(200);

        $this->assertDatabaseHas('pin_codes', ['status' => 'available']);
        $this->getJson("/api/orders/t/{$order->public_token}")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.delivered_pin', null);
    }

    public function test_a_bought_card_never_enters_the_stock(): void
    {
        $order = $this->sentOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear']);
        $pin = PinCode::factory()->reservedFor($order)->create(['value_usd' => null]);
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'failed'])->assertStatus(200);

        $this->assertSame([PinCodeStatus::Reserved, $order->id], [$pin->fresh()->status, $pin->fresh()->order_id]);
        $this->getJson('/api/admin/roblox/pins')->assertStatus(200)->assertJsonPath('data.0.value_usd', null);
    }

    private function delivered(): PromiseInterface
    {
        return $this->tracked('successful', extra: ['voucher' => self::CODE]);
    }

    private function assertHasCode(Order $order): void
    {
        $this->getJson("/api/orders/t/{$order->public_token}")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.delivered_pin', self::CODE);
        $this->assertSame(PinCodeStatus::Used, $order->pinCode()->sole()->status);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function paidOrder(array $attributes = [], string $sku = 'RBX-PIN-50 Robux'): Order
    {
        return $this->createOrder([
            'player_id' => 'Builder_KH',
            'zone_id' => null,
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
            ...$attributes,
        ], $this->topixPackage($sku));
    }

    /**
     * An order that Topix has accepted.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function sentOrder(array $attributes = [], string $sku = 'RBX-PIN-50 Robux'): Order
    {
        return $this->paidOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => 'topix',
            'fulfillment_ref' => 'TPX-1',
            'fulfillment_request_ref' => 'REF-1',
            ...$attributes,
        ], $sku);
    }
}
