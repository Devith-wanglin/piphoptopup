<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderNotification;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesAnajakPay;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * From the payment at AnajakPay to the delivery by Topix, with everything that can find the payment. Both cost real money,
 * so TOPIX_ALLOW_MOCK_PAYMENTS is off.
 */
class AnajakPayOrderTest extends TestCase
{
    use CreatesOrders, FakesAnajakPay, FakesTopix, RefreshDatabase, RunsDeliveries;

    /**
     * @param  array<string, string|null>  $player
     */
    #[DataProvider('products')]
    public function test_a_paid_order_is_bought_once_and_completed(string $sku, array $player, string $game, ?string $code = null): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        config(['services.topix.allow_mock_payments' => false]);
        $this->useAnajakPay();
        $this->fakeAnajakPay($this->paymentIs('success'));
        $this->fakeTopix(['/track_order' => $this->tracked('successful', extra: array_filter(['voucher' => $code]))]);
        $order = $this->anajakPayOrder(attributes: $player, package: $this->topixPackage($sku));

        // The customer looks at the page, the gateway sends its webhook twice, and the scheduler runs.
        $this->getJson("/api/orders/t/{$order->public_token}")->assertJsonPath('data.status', $code ? 'completed' : 'processing');
        $this->sendAnajakPayWebhook()->assertStatus(200);
        $this->sendAnajakPayWebhook()->assertStatus(200);
        $this->artisan('payments:poll-pending')->assertSuccessful();
        $this->artisan('topix:poll-pending')->assertSuccessful();

        $this->getJson("/api/orders/t/{$order->public_token}")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.delivered_pin', $code);
        $bought = $this->requestsTo('/topix_reseller_topup_api');
        $this->assertCount(1, $bought);
        $this->assertSame($game, $bought[0]['game']);
        $this->assertDatabaseCount('transactions', 1);
        Bus::assertNotDispatched(NotifyAdminJob::class);
        foreach (OrderNotification::cases() as $notification) {
            $this->assertCount(1, Bus::dispatched(
                SendOrderTelegramNotificationJob::class,
                fn (SendOrderTelegramNotificationJob $job): bool => $job->notification === $notification,
            ), $notification->name);
        }
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string|null>, 2: string, 3?: string}>
     */
    public static function products(): array
    {
        return [
            'Mobile Legends' => ['mlbb:55', ['player_id' => '123456789', 'zone_id' => '1234'], 'mlbb'],
            'Free Fire' => ['freefire_sg:100', ['player_id' => '1234567890', 'zone_id' => null], 'freefire_sg'],
            'Robux' => ['robux_viaid:100', ['player_id' => 'Builder_KH', 'zone_id' => null], 'robux_viaid'],
            'Roblox gift card' => ['RBX-PIN-50 Robux', ['player_id' => 'Builder_KH', 'zone_id' => null], 'roblox', 'ABCD-1234-5678'],
        ];
    }
}
