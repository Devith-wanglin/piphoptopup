<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * What a customer goes through, from the order to the delivery. RobuxOrderTest does the same for Robux.
 */
class TopixOrderTest extends TestCase
{
    use FakesTopix, RefreshDatabase, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        config(['services.bakong.mock_paid' => true]);
    }

    /**
     * @param  array<string, string>  $player
     * @param  array<string, string>  $sent
     */
    #[DataProvider('topUps')]
    public function test_a_top_up_is_sent_after_the_payment_and_completed_by_the_polling(string $sku, array $player, array $sent): void
    {
        $this->fakeTopix(['/track_order' => $this->tracked('successful')]);
        $package = $this->topixPackage($sku);

        $token = $this->postJson('/api/orders', ['game' => $package->game->slug, 'package_id' => $package->id, ...$player])
            ->assertStatus(201)
            ->assertJsonPath('player_name', 'ProGamerKH')
            ->json('public_token');
        $this->assertSame([], $this->requestsTo('/topix_reseller_topup_api'));

        // The mock payment confirms the order, and the queue runs at once in the tests.
        $this->artisan('payments:poll-pending')->assertExitCode(0);
        $this->getJson("/api/orders/t/{$token}")->assertJsonPath('data.status', 'processing');
        $this->artisan('topix:poll-pending')->assertExitCode(0);

        $this->getJson("/api/orders/t/{$token}")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.supplier_ref', 'TPX-1')
            ->assertJsonMissingPath('data.delivered_pin');
        [$request] = $this->requestsTo('/topix_reseller_topup_api');
        $this->assertSame($sent, array_diff_key($request->data(), ['reference' => 0, 'api_key' => 0]));
    }

    /**
     * @return array<string, array{string, array<string, string>, array<string, string>}>
     */
    public static function topUps(): array
    {
        return [
            'Mobile Legends' => [
                'mlbb:55',
                ['player_id' => '123456789', 'zone_id' => '1234'],
                ['game' => 'mlbb', 'userid' => '123456789', 'serverid' => '1234', 'denom' => '55'],
            ],
            'Free Fire' => [
                'freefire_sg:100',
                ['player_id' => '1234567890'],
                ['game' => 'freefire_sg', 'userid' => '1234567890', 'denom' => '100'],
            ],
        ];
    }

    public function test_the_code_of_a_gift_card_is_there_right_after_the_payment(): void
    {
        $this->fakeTopix(['/track_order' => $this->tracked('successful', extra: ['voucher' => 'ABCD-1234-5678'])]);
        $package = $this->topixPackage('RBX-PIN-50 Robux');
        $this->getJson('/api/packages?game=roblox')->assertJsonFragment([
            'sku' => 'RBX-PIN-50 Robux', 'delivery_type' => 'pin_stock', 'delivery_time' => '1-3 minutes',
        ]);

        $created = $this->postJson('/api/orders', [
            'game' => 'roblox', 'package_id' => $package->id, 'player_id' => 'Builder_KH', 'age_verified' => true,
        ])->assertStatus(201)->assertJsonPath('delivery_type', 'pin_stock');
        $this->artisan('payments:poll-pending')->assertExitCode(0);

        $this->getJson("/api/orders/t/{$created->json('public_token')}")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.delivered_pin', 'ABCD-1234-5678');
        $byNumber = $this->getJson("/api/orders/{$created->json('order_number')}")->assertJsonPath('data.status', 'completed');
        $this->assertStringNotContainsString('5678', $byNumber->getContent());
    }

    public function test_nobody_can_pay_for_a_gift_card_that_topix_sells_at_a_higher_price(): void
    {
        $this->fakeTopix();
        $package = $this->topixPackage('RBX-PIN-50 Robux', price: '0.50');

        $this->postJson('/api/orders', [
            'game' => 'roblox', 'package_id' => $package->id, 'player_id' => 'Builder_KH', 'age_verified' => true,
        ])->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }
}
