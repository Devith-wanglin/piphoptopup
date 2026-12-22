<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\OrderStatus;
use App\Models\Game;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SchemaAndSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeders_are_idempotent(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('games', 1);

        $admin = User::where('email', 'admin@topupkh.com')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertSame('0.00', $admin->wallet_balance);
        $this->assertTrue(Hash::check('password', $admin->password));
    }

    public function test_order_relations_casts_and_defaults(): void
    {
        $this->seed(DatabaseSeeder::class);

        $game = Game::where('slug', 'mlbb')->firstOrFail();
        $package = $game->packages()->create([
            'name' => '56 Diamonds',
            'primary_sku' => 'MLBB-DIA-56',
            'cost_price' => '0.80',
            'sell_price' => '0.99',
        ]);
        $order = Order::create([
            'order_number' => 'TKH-20250101-0001',
            'game_id' => $game->id,
            'package_id' => $package->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
            'player_name' => 'ProGamerKH',
            'amount_usd' => '0.99',
            'amount_khr' => 4000,
            'payment_method' => 'bakong',
        ])->fresh();
        $transaction = $order->transactions()->create([
            'gateway' => 'bakong',
            'md5_hash' => md5('test'),
            'external_ref' => 'TKH-20250101-0001',
            'amount' => '0.99',
            'currency' => 'USD',
            'status' => 'verified',
            'raw_payload' => ['amount' => 0.99],
        ])->fresh();

        $this->assertSame(OrderStatus::PendingPayment, $order->status);
        $this->assertSame('0.99', $order->amount_usd);
        $this->assertSame(4000, $order->amount_khr);
        $this->assertNull($order->user);
        $this->assertTrue($order->game->is($game));
        $this->assertTrue($order->package->is($package));
        $this->assertSame(['amount' => 0.99], $transaction->raw_payload);
        $this->assertTrue($transaction->order->is($order));
        $this->assertTrue($package->fresh()->is_active);
        $this->assertSame(1, $game->orders()->count());
        $this->assertSame(1, $package->orders()->count());
    }
}
