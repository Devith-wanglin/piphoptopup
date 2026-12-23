<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\OrderStatus;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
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
        $this->assertDatabaseCount('games', 3);
        $this->assertDatabaseCount('packages', 26);

        $admin = User::where('email', 'admin@topupkh.com')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertSame('0.00', $admin->wallet_balance);
        $this->assertTrue(Hash::check('password', $admin->password));
    }

    public function test_free_fire_is_seeded_with_the_packages_of_the_prd(): void
    {
        $this->seed(DatabaseSeeder::class);

        $packages = Game::where('slug', 'freefire')->firstOrFail()->packages()->orderBy('id')->get();

        $this->assertSame([
            '25 Diamonds', '100 Diamonds', '210 Diamonds', '310 Diamonds', '520 Diamonds', '1060 Diamonds',
            '1080 Diamonds', '2180 Diamonds', '5600 Diamonds',
            'Weekly Membership', 'Monthly Membership', 'Booyah Pass Card', 'Level Up Pass',
        ], $packages->pluck('name')->all());
        $this->assertSame(
            ['Level Up Pass' => '1x per account'],
            $packages->whereNotNull('badge_note')->pluck('badge_note', 'name')->all(),
        );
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

    public function test_order_payment_columns_are_nullable_and_hide_the_cost_snapshot(): void
    {
        $this->seed(DatabaseSeeder::class);

        $package = Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail();
        $attributes = [
            'game_id' => $package->game_id,
            'package_id' => $package->id,
            'player_id' => '123456789',
            'player_name' => 'ProGamerKH',
            'amount_usd' => '0.99',
            'amount_khr' => 4000,
            'payment_method' => 'bakong',
        ];
        $bare = Order::create(['order_number' => 'TKH-20250101-0001', ...$attributes])->fresh();
        $full = Order::create([
            'order_number' => 'TKH-20250101-0002',
            ...$attributes,
            'cost_price_snapshot' => $package->cost_price,
            'qr_string' => str_repeat('0', 500),
            'qr_image_url' => 'https://example.com/qr.png',
            'expires_at' => '2025-01-01 12:30:00',
            'failure_reason' => 'payment_expired',
        ])->fresh();

        foreach (['cost_price_snapshot', 'qr_string', 'qr_image_url', 'expires_at', 'failure_reason'] as $column) {
            $this->assertNull($bare->{$column});
        }
        $this->assertSame('0.80', $full->cost_price_snapshot);
        $this->assertSame('2025-01-01T12:30:00Z', $full->expires_at->toIso8601ZuluString());
        $this->assertSame('payment_expired', $full->failure_reason);
        $this->assertArrayNotHasKey('cost_price_snapshot', $full->toArray());
    }
}
