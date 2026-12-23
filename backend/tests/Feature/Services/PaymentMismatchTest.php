<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\User;
use App\Services\Payment\MockBakongDriver;
use App\Services\Payment\PaymentConfirmationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class PaymentMismatchTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.bakong.driver' => 'mock']);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
        Queue::fake();
    }

    public function test_polling_flags_an_order_that_was_paid_with_twice_the_amount(): void
    {
        $order = $this->pendingOrder();
        $this->gatewayAnswers('8000');

        $this->artisan('payments:poll-pending')->expectsOutput('Checked: 1, confirmed: 1, errors: 0')->assertSuccessful();

        $order->refresh();
        $this->assertTrue($order->payment_mismatch_flag);
        $this->assertSame(
            '[2025-01-01 19:00] Received 8000.00 KHR instead of 4000.00 KHR (transaction hash-1).',
            $order->payment_mismatch_notes,
        );
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertAdminWasTold(AdminAlert::AmountMismatch, [
            'order_number' => $order->order_number,
            'amount' => '8000.00 KHR',
            'transaction_hash' => 'hash-1',
            'expected' => '4000.00 KHR',
        ]);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    public function test_a_second_payment_flags_the_order_and_its_delivery_goes_on(): void
    {
        $order = $this->pendingOrder();
        $this->pay($order, 'hash-1');
        $this->assertFalse($order->fresh()->payment_mismatch_flag);
        $this->travel(5)->minutes();

        $this->pay($order, 'hash-2');
        $this->pay($order, 'hash-2');

        $order->refresh();
        $this->assertTrue($order->payment_mismatch_flag);
        $this->assertSame(
            '[2025-01-01 19:05] Received another payment of 4000.00 KHR (transaction hash-2).',
            $order->payment_mismatch_notes,
        );
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertAdminWasTold(AdminAlert::DuplicatePayment, [
            'order_number' => $order->order_number,
            'amount' => '4000.00 KHR',
            'transaction_hash' => 'hash-2',
        ]);
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    /**
     * @param  array<string, string>  $payment
     */
    #[DataProvider('latePayments')]
    public function test_a_late_payment_is_only_flagged_when_its_amount_is_wrong(array $payment, bool $isFlagged): void
    {
        $order = $this->createOrder(['status' => OrderStatus::Failed, 'failure_reason' => 'payment_expired']);

        $this->pay($order, 'hash-1', $payment);

        $this->assertSame($isFlagged, $order->fresh()->payment_mismatch_flag);
        $this->assertSame('late_payment', $order->fresh()->failure_reason);
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function latePayments(): array
    {
        return [
            'right amount' => [[], false],
            'right amount in USD' => [['amount' => '0.99', 'currency' => 'USD'], false],
            'too much' => [['amount' => '4000.01'], true],
            'too little' => [['amount' => '3999'], true],
        ];
    }

    public function test_an_admin_settles_the_problem_with_a_note(): void
    {
        $admin = $this->logIn();
        $order = $this->pendingOrder();
        $this->pay($order, 'hash-1');
        $this->pay($order, 'hash-2');
        $this->travel(10)->minutes();
        Log::spy();

        $notes = "[2025-01-01 19:00] Received another payment of 4000.00 KHR (transaction hash-2).\n"
            ."[2025-01-01 19:10] Settled by admin #{$admin->id}: Sent 4000 riel back";
        $this->patchJson("/api/admin/orders/{$order->id}/payment-mismatch", ['note' => 'Sent 4000 riel back'])
            ->assertStatus(200)
            ->assertExactJson(['data' => [
                'order_number' => $order->order_number,
                'payment_mismatch_flag' => false,
                'payment_mismatch_notes' => $notes,
                'updated_at' => '2025-01-01T12:10:00Z',
            ]]);

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->getJson("/api/admin/orders/{$order->id}")
            ->assertJsonPath('data.payment_mismatch_flag', false)
            ->assertJsonPath('data.payment_mismatch_notes', $notes);
        Log::shouldHaveReceived('info')->once()->with('admin.order.payment_mismatch_settled', [
            'order_number' => $order->order_number,
            'note' => 'Sent 4000 riel back',
            'admin_id' => $admin->id,
        ]);
    }

    public function test_a_third_payment_opens_a_settled_problem_again(): void
    {
        $this->logIn();
        $order = $this->pendingOrder();
        $this->pay($order, 'hash-1');
        $this->pay($order, 'hash-2');
        $this->patchJson("/api/admin/orders/{$order->id}/payment-mismatch", ['note' => 'Sent back'])->assertStatus(200);

        $this->pay($order, 'hash-3');

        $order->refresh();
        $this->assertTrue($order->payment_mismatch_flag);
        $this->assertCount(3, explode("\n", $order->payment_mismatch_notes));
    }

    public function test_only_an_open_problem_can_be_settled_and_only_with_a_note(): void
    {
        $this->logIn();
        $order = $this->pendingOrder();
        $url = "/api/admin/orders/{$order->id}/payment-mismatch";

        $this->patchJson($url, ['note' => 'Nothing to do'])
            ->assertStatus(422)
            ->assertExactJson(['error' => ['code' => 'VALIDATION_FAILED', 'message' => 'This order has no open payment problem']]);
        $this->patchJson($url, ['note' => ' '])->assertStatus(400)->assertJsonStructure(['error' => ['details' => ['note']]]);
        $this->patchJson('/api/admin/orders/999/payment-mismatch', ['note' => 'x'])->assertStatus(404);
        $this->assertNull($order->fresh()->payment_mismatch_notes);
    }

    public function test_guests_never_see_the_flag_or_the_notes(): void
    {
        $order = $this->pendingOrder();
        $this->pay($order, 'hash-1');
        $this->pay($order, 'hash-2');

        $answer = $this->getJson("/api/orders/t/{$order->public_token}")->assertStatus(200)->getContent();

        $this->assertStringNotContainsString('mismatch', $answer);
        $this->assertStringNotContainsString('hash-2', $answer);
    }

    private function pendingOrder(): Order
    {
        return $this->createOrder(['qr_string' => 'qr', 'expires_at' => now()->addMinutes(30)]);
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function pay(Order $order, string $hash, array $overrides = []): void
    {
        $payload = [
            'external_ref' => $order->order_number,
            'amount' => '4000',
            'currency' => 'KHR',
            'transaction_hash' => $hash,
            'md5_hash' => md5('qr'),
            ...$overrides,
        ];

        $this->app->make(PaymentConfirmationService::class)->confirm($payload, $payload);
    }

    private function gatewayAnswers(string $amount): void
    {
        $this->mock(MockBakongDriver::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('checkTransactionByMd5')->once()->andReturn([
                'found' => true,
                'external_ref' => null,
                'amount' => $amount,
                'currency' => 'KHR',
                'transaction_hash' => 'hash-1',
                'raw' => [],
            ]));
    }

    /**
     * @param  array<string, string>  $details
     */
    private function assertAdminWasTold(AdminAlert $alert, array $details): void
    {
        Queue::assertPushed(NotifyAdminJob::class, 1);
        Queue::assertPushed(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === $alert && $job->details === $details);
    }

    private function logIn(): User
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        return $admin;
    }
}
