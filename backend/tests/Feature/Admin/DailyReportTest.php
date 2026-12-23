<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Models\Game;
use App\Models\Package;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class DailyReportTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2025-01-01 12:00:00');
        $this->seed(DatabaseSeeder::class);
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_it_adds_up_the_completed_orders_per_game(): void
    {
        $game = Game::create(['slug' => 'othergame', 'name' => 'Other Game', 'input_type' => 'uid', 'is_active' => true]);
        $coins = $game->packages()->create([
            'name' => '100 Coins',
            'primary_sku' => 'OTHER-100',
            'cost_price' => '1.00',
            'sell_price' => '1.50',
        ]);

        // As floats, 0.10 + 0.20 + 0.70 is 0.9999999999999999.
        $this->createCompletedOrder('0.10', '0.05');
        $this->createCompletedOrder('0.20', '0.10');
        $this->createCompletedOrder('0.70', '0.55');
        $this->createCompletedOrder('1.50', '1.75', package: $coins);

        $this->getReport('2025-01-01')->assertExactJson([
            'data' => [
                'date' => '2025-01-01',
                'currency' => 'USD',
                'orders_completed' => 4,
                'orders_manual_review' => 0,
                'orders_failed' => 0,
                'revenue_usd' => '2.50',
                'cost_usd' => '2.45',
                'profit_usd' => '0.05',
                'by_game' => [
                    'mlbb' => ['orders' => 3, 'revenue_usd' => '1.00', 'profit_usd' => '0.30'],
                    'othergame' => ['orders' => 1, 'revenue_usd' => '1.50', 'profit_usd' => '-0.25'],
                ],
            ],
        ]);
    }

    public function test_it_uses_the_cost_at_the_time_of_the_order(): void
    {
        $this->createCompletedOrder('0.99', '0.80');
        $this->createCompletedOrder('0.99', null);
        Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail()->update(['cost_price' => '0.90', 'sell_price' => '5.00']);

        $this->getReport('2025-01-01')
            ->assertJsonPath('data.revenue_usd', '1.98')
            ->assertJsonPath('data.cost_usd', '1.70')
            ->assertJsonPath('data.profit_usd', '0.28');
    }

    public function test_a_day_runs_from_midnight_to_midnight_in_cambodia(): void
    {
        $this->createCompletedOrder('1.00', '0.50', '2024-12-31 16:59:59');
        $this->createCompletedOrder('2.00', '0.50', '2024-12-31 17:00:00');
        $this->createCompletedOrder('4.00', '0.50', '2025-01-01 16:59:59');
        $this->createCompletedOrder('8.00', '0.50', '2025-01-01 17:00:00');

        $this->getReport('2024-12-31')->assertJsonPath('data.revenue_usd', '1.00');
        $this->getReport('2025-01-01')->assertJsonPath('data.revenue_usd', '6.00');
        $this->getReport('2025-01-02')->assertJsonPath('data.revenue_usd', '8.00');
    }

    public function test_completed_orders_count_on_the_day_of_completion_and_the_others_on_the_day_of_creation(): void
    {
        $this->createOrder(['status' => OrderStatus::Completed, 'created_at' => '2024-12-31 10:00:00', 'completed_at' => '2025-01-01 10:00:00']);
        $this->createOrder(['status' => OrderStatus::ManualReview, 'created_at' => '2024-12-31 10:00:00', 'paid_at' => '2025-01-01 10:00:00']);
        $this->createOrder(['status' => OrderStatus::ManualReview, 'created_at' => '2024-12-31 17:00:00']);
        $this->createOrder(['status' => OrderStatus::Failed, 'created_at' => '2025-01-01 16:59:59']);
        $this->createOrder(['status' => OrderStatus::Failed, 'created_at' => '2025-01-01 10:00:00', 'completed_at' => '2025-01-01 10:00:00']);
        $this->createOrder(['status' => OrderStatus::PendingPayment]);
        $this->createOrder(['status' => OrderStatus::Paid]);

        $this->getReport('2025-01-01')
            ->assertJsonPath('data.orders_completed', 1)
            ->assertJsonPath('data.orders_manual_review', 1)
            ->assertJsonPath('data.orders_failed', 2)
            ->assertJsonPath('data.revenue_usd', '0.99');
        $this->getReport('2024-12-31')
            ->assertJsonPath('data.orders_completed', 0)
            ->assertJsonPath('data.orders_manual_review', 1);
    }

    public function test_an_order_completed_by_an_admin_counts_today(): void
    {
        $order = $this->createOrder(['status' => OrderStatus::ManualReview, 'created_at' => '2024-12-31 10:00:00']);
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'completed'])->assertStatus(200);

        $this->getReport('2025-01-01')
            ->assertJsonPath('data.orders_completed', 1)
            ->assertJsonPath('data.profit_usd', '0.19');
        $this->getReport('2024-12-31')->assertJsonPath('data.orders_manual_review', 0);
    }

    public function test_a_day_without_orders_is_all_zero(): void
    {
        $response = $this->getReport('2025-01-05')
            ->assertJsonPath('data.orders_completed', 0)
            ->assertJsonPath('data.revenue_usd', '0.00')
            ->assertJsonPath('data.cost_usd', '0.00')
            ->assertJsonPath('data.profit_usd', '0.00');

        $this->assertStringContainsString('"by_game":{}', $response->getContent());
    }

    #[TestWith([''])]
    #[TestWith(['?date=01/01/2025'])]
    #[TestWith(['?date=2025-02-30'])]
    public function test_it_needs_a_valid_date(string $query): void
    {
        $this->getJson("/api/admin/reports/daily{$query}")
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['date']]]);
    }

    private function createCompletedOrder(
        string $amount,
        ?string $cost,
        string $completedAt = '2025-01-01 12:00:00',
        ?Package $package = null,
    ): void {
        $this->createOrder([
            'status' => OrderStatus::Completed,
            'amount_usd' => $amount,
            'cost_price_snapshot' => $cost,
            'completed_at' => $completedAt,
        ], $package);
    }

    private function getReport(string $date): TestResponse
    {
        return $this->getJson("/api/admin/reports/daily?date={$date}")->assertStatus(200);
    }
}
