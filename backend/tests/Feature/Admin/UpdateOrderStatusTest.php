<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Payment\PaymentConfirmationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class UpdateOrderStatusTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2025-01-01 12:00:00');
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('role', 'admin')->firstOrFail();
        Sanctum::actingAs($this->admin);
        Queue::fake();
    }

    public function test_it_completes_an_order_in_manual_review(): void
    {
        $order = $this->createReviewedOrder();
        $this->travel(5)->minutes();

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'completed', 'note' => 'Sent by hand'])
            ->assertStatus(200)
            ->assertExactJson([
                'data' => [
                    'order_number' => 'TKH-20250101-0001',
                    'status' => 'completed',
                    'updated_at' => '2025-01-01T12:05:00Z',
                ],
            ]);

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame('2025-01-01T12:05:00Z', $order->completed_at->toIso8601ZuluString());
        $this->assertNull($order->supplier_ref);
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', 'completed');
        Queue::assertNothingPushed();
    }

    public function test_it_fails_an_order_in_manual_review(): void
    {
        $order = $this->createReviewedOrder();

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'failed'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'failed');

        $order->refresh();
        $this->assertSame(OrderStatus::Failed, $order->status);
        $this->assertNull($order->completed_at);
        // payment_expired would make the payment polling pick up the order again.
        $this->assertSame('late_payment', $order->failure_reason);
        Queue::assertNothingPushed();
    }

    #[DataProvider('forbiddenTransitions')]
    public function test_it_rejects_every_other_transition(OrderStatus $from, OrderStatus $to): void
    {
        $order = $this->createOrder(['status' => $from]);
        $before = $order->refresh()->getAttributes();
        $this->travel(5)->minutes();

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => $to->value])
            ->assertStatus(422)
            ->assertExactJson([
                'error' => [
                    'code' => 'VALIDATION_FAILED',
                    'message' => "Cannot change an order from {$from->value} to {$to->value}. Only manual_review can become completed or failed.",
                ],
            ]);
        $this->assertSame($before, $order->refresh()->getAttributes());
    }

    /**
     * @return iterable<string, array{OrderStatus, OrderStatus}>
     */
    public static function forbiddenTransitions(): iterable
    {
        foreach (OrderStatus::cases() as $from) {
            foreach (OrderStatus::cases() as $to) {
                if ($from !== OrderStatus::ManualReview || ! in_array($to, [OrderStatus::Completed, OrderStatus::Failed], true)) {
                    yield "{$from->value} to {$to->value}" => [$from, $to];
                }
            }
        }
    }

    public function test_a_second_change_does_not_overwrite_the_first(): void
    {
        $order = $this->createReviewedOrder();
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'completed'])->assertStatus(200);
        $this->travel(5)->minutes();

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'completed'])->assertStatus(422);
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'failed'])->assertStatus(422);

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame('2025-01-01T12:00:00Z', $order->completed_at->toIso8601ZuluString());
    }

    public function test_a_payment_does_not_reopen_a_settled_order(): void
    {
        $order = $this->createReviewedOrder();
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'failed'])->assertStatus(200);

        $this->assertSame('already_processed', $this->confirmPayment('first'));
        $this->assertSame('duplicate_payment', $this->confirmPayment('second'));
        $this->assertSame(OrderStatus::Failed, $order->refresh()->status);
    }

    public function test_it_logs_who_changed_the_order_and_why(): void
    {
        $order = $this->createReviewedOrder();
        $log = Log::spy();

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'failed', 'note' => 'Refunded by bank transfer']);

        $log->shouldHaveReceived('info')->once()->with('admin.order.status_changed', [
            'order_number' => 'TKH-20250101-0001',
            'from' => 'manual_review',
            'to' => 'failed',
            'note' => 'Refunded by bank transfer',
            'admin_id' => $this->admin->id,
        ]);
    }

    /**
     * The supplier may have delivered the order, so the log must say what the admin found there.
     */
    #[DataProvider('decisions')]
    public function test_an_unclear_order_is_settled_only_with_a_note(string $status): void
    {
        $order = $this->createOrder(['status' => OrderStatus::ManualReview, 'failure_reason' => 'delivery_unclear', 'fulfillment_supplier' => 'topix']);
        $before = $order->refresh()->getAttributes();

        foreach ([[], ['note' => null], ['note' => ''], ['note' => '   ']] as $note) {
            $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => $status, ...$note])
                ->assertStatus(400)
                ->assertJsonPath('error.code', 'VALIDATION_FAILED')
                ->assertJsonStructure(['error' => ['details' => ['note']]]);
        }
        $this->assertSame($before, $order->refresh()->getAttributes());

        $log = Log::spy();
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => $status, 'note' => 'Not in our Topix account'])->assertStatus(200);

        $this->assertSame($status, $order->refresh()->status->value);
        $log->shouldHaveReceived('info')->once()->withArgs(fn (string $event, array $context): bool => $event === 'admin.order.status_changed'
            && [$context['note'], $context['admin_id']] === ['Not in our Topix account', $this->admin->id]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function decisions(): array
    {
        return ['completed' => ['completed'], 'failed' => ['failed']];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('invalidBodies')]
    public function test_it_validates_the_body(array $body, string $field): void
    {
        $order = $this->createReviewedOrder();

        $this->patchJson("/api/admin/orders/{$order->id}/status", $body)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => [$field]]]);
        $this->assertSame(OrderStatus::ManualReview, $order->refresh()->status);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidBodies(): array
    {
        return [
            'no status' => [[], 'status'],
            'unknown status' => [['status' => 'refunded'], 'status'],
            'long note' => [['status' => 'completed', 'note' => str_repeat('a', 501)], 'note'],
        ];
    }

    public function test_it_reports_an_unknown_order(): void
    {
        $this->patchJson('/api/admin/orders/999/status', ['status' => 'completed'])
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'ORDER_NOT_FOUND');
    }

    /**
     * An order that expired and was then paid once.
     */
    private function createReviewedOrder(): Order
    {
        $order = $this->createOrder(['status' => OrderStatus::Failed, 'failure_reason' => 'payment_expired']);
        $this->assertSame('late_payment', $this->confirmPayment('first'));
        Queue::fake();

        return $order->refresh();
    }

    private function confirmPayment(string $transactionHash): string
    {
        $payment = [
            'external_ref' => 'TKH-20250101-0001',
            'amount' => '0.99',
            'currency' => 'USD',
            'transaction_hash' => $transactionHash,
            'md5_hash' => md5($transactionHash),
        ];

        return $this->app->make(PaymentConfirmationService::class)->confirm($payment, $payment)['handled_case'];
    }
}
