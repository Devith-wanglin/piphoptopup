<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Payment\PaymentConfirmationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentConfirmationServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('cases')]
    public function test_it_reports_the_case_it_handled(OrderStatus $orderStatus, array $overrides, string $status, string $case): void
    {
        $this->createOrder($orderStatus);

        $this->assertSame(['status' => $status, 'handled_case' => $case], $this->confirm($overrides));
        // Every other case has its own alert, or is not a payment for an order.
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, $case === 'paid' ? 1 : 0);
    }

    /**
     * @return array<string, array{OrderStatus, array<string, mixed>, string, string}>
     */
    public static function cases(): array
    {
        return [
            'paid' => [OrderStatus::PendingPayment, [], 'ok', 'paid'],
            'wrong amount' => [OrderStatus::PendingPayment, ['amount' => '0.01'], 'ok', 'amount_mismatch'],
            'late' => [OrderStatus::Failed, [], 'ok', 'late_payment'],
            'settled order' => [OrderStatus::Completed, [], 'ok', 'duplicate_payment'],
            'unknown order' => [OrderStatus::PendingPayment, ['external_ref' => 'TKH-20250101-9999'], 'not_found', 'unknown_order'],
            'no amount' => [OrderStatus::PendingPayment, ['amount' => null], 'invalid', 'invalid_payload'],
            'other currency' => [OrderStatus::PendingPayment, ['currency' => 'THB'], 'invalid', 'invalid_payload'],
            'empty transaction hash' => [OrderStatus::PendingPayment, ['transaction_hash' => ''], 'invalid', 'invalid_payload'],
        ];
    }

    public function test_it_tells_a_repeated_confirmation_from_a_second_payment(): void
    {
        $this->createOrder(OrderStatus::PendingPayment);
        $this->confirm();

        $this->assertSame('already_processed', $this->confirm()['handled_case']);
        $this->assertSame('duplicate_payment', $this->confirm(['transaction_hash' => 'second'])['handled_case']);
        $this->assertSame('already_processed', $this->confirm(['transaction_hash' => 'second'])['handled_case']);
        $this->assertDatabaseCount('transactions', 2);
        Queue::assertPushed(SendOrderTelegramNotificationJob::class, 1);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{status: string, handled_case: string}
     */
    private function confirm(array $overrides = []): array
    {
        $payload = [
            'external_ref' => 'TKH-20250101-0001',
            'amount' => '0.99',
            'currency' => 'USD',
            'transaction_hash' => 'first',
            'md5_hash' => md5('qr'),
            ...$overrides,
        ];

        return $this->app->make(PaymentConfirmationService::class)->confirm($payload, $payload);
    }

    private function createOrder(OrderStatus $status): Order
    {
        $package = Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail();

        return Order::create([
            'order_number' => 'TKH-20250101-0001',
            'game_id' => $package->game_id,
            'package_id' => $package->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            'player_name' => 'Player6789',
            'amount_usd' => '0.99',
            'amount_khr' => 4000,
            'payment_method' => 'bakong',
            'status' => $status,
        ]);
    }
}
