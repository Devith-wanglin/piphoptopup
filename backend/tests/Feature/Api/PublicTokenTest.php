<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Models\Order;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class PublicTokenTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    #[DataProvider('statuses')]
    public function test_only_the_token_opens_an_order_and_the_answer_never_has_it(OrderStatus $status): void
    {
        $other = $this->createOrder(['player_id' => '987654321', 'player_name' => 'SomebodyElse']);
        $order = $this->createOrder(['status' => $status, 'expires_at' => now()->addMinutes(30)]);

        $answer = $this->getJson("/api/orders/t/{$order->public_token}")->assertStatus(200);

        $this->assertSame($order->order_number, $answer->json('data.order_number'));
        foreach ([$order->public_token, $other->public_token, $other->order_number, '987654321', 'SomebodyElse', 'cost_price'] as $secret) {
            $this->assertStringNotContainsString($secret, $answer->getContent());
        }

        // Order numbers can be guessed, so they open nothing.
        $byNumber = $this->getJson("/api/orders/{$order->order_number}")->assertStatus(404);
        foreach (['123456789', 'ProGamerKH', $order->public_token] as $detail) {
            $this->assertStringNotContainsString($detail, $byNumber->getContent());
        }
    }

    /**
     * @return iterable<string, array{OrderStatus}>
     */
    public static function statuses(): iterable
    {
        foreach (OrderStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    public function test_an_expired_order_fails_when_it_is_read_by_its_token(): void
    {
        $order = $this->createOrder(['expires_at' => now()->subSecond()]);

        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.failure_reason', 'payment_expired');
        $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
    }

    #[DataProvider('wrongTokens')]
    public function test_a_wrong_token_returns_404(string $token): void
    {
        $this->createOrder();

        $this->getJson("/api/orders/t/{$token}")
            ->assertStatus(404)
            ->assertExactJson(['error' => ['code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found']]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wrongTokens(): array
    {
        return [
            'unknown token' => ['3f0f8a52-6d0c-4b52-9b5e-0c6a3f3f2a11'],
            'not a token' => ['x'],
            'order number' => ['TKH-20250101-0001'],
            'order ID' => ['1'],
        ];
    }

    public function test_tokens_are_random_and_tell_nothing_about_the_next_one(): void
    {
        $this->travelTo('2025-01-01 12:00:00');
        $tokens = collect(range(1, 50))->map(fn (): string => $this->createOrder()->public_token);

        $this->assertCount(50, $tokens->unique());
        // Only version 4 is made of random bits. The first characters would repeat in a version that contains the time.
        $tokens->each(fn (string $token) => $this->assertTrue(Str::isUuid($token, 4)));
        $this->assertGreaterThan(45, $tokens->map(fn (string $token): string => substr($token, 0, 8))->unique()->count());
    }

    public function test_the_migration_gives_every_existing_order_its_own_token(): void
    {
        $migration = require database_path('migrations/2026_12_23_100000_add_public_token_to_orders_table.php');
        $orders = [$this->createOrder(), $this->createOrder(), $this->createOrder()];

        $migration->down();
        $this->assertObjectNotHasProperty('public_token', DB::table('orders')->first());
        $migration->up();

        $tokens = Order::orderBy('id')->pluck('public_token');
        $this->assertCount(3, $tokens->filter(fn (string $token): bool => Str::isUuid($token, 4))->unique());
        $this->getJson("/api/orders/t/{$tokens[1]}")->assertJsonPath('data.order_number', $orders[1]->order_number);
    }
}
