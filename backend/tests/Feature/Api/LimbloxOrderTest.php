<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\AdminAlert;
use App\Exceptions\DeliveryUnavailableException;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use App\Services\Supplier\SmileOneService;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesRoblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * The order is created only when Limblox can sell this package to this account right now. The sandbox key is allowed
 * here, because the payment driver is the mock: in production, or with real payments, it is refused.
 */
class LimbloxOrderTest extends TestCase
{
    use FakesLimblox, FakesRoblox, FakesTopix, RefreshDatabase, RunsDeliveries;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox(['api_key' => self::LIMBLOX_SANDBOX_KEY]);
        config(['services.bakong.mock_paid' => true]);
        $this->package = $this->topixPackage('robux_viaid:100', '0.83');
    }

    public function test_a_customer_orders_robux_and_the_numeric_user_id_is_saved(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox();

        $created = $this->order($this->package, 'builder_kh')
            ->assertStatus(201)
            ->assertJson(['game' => 'roblox', 'delivery_type' => 'api_direct', 'player_id' => 'Builder_KH', 'player_name' => 'Builder']);

        $order = Order::sole();
        $this->assertSame(156, $order->roblox_user_id);
        $this->assertArrayNotHasKey('roblox_user_id', $created->json());
        $this->assertArrayNotHasKey('roblox_user_id', $created->json('data') ?? []);

        // The quote checks this recipient and this amount before the customer sees the QR.
        [$quote] = $this->requestsTo('/instant/quote');
        parse_str((string) parse_url($quote->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['robux' => '100', 'robloxUserId' => '156'], $query);
        $this->assertCount(1, $this->requestsTo('/balance'));
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    public function test_a_package_below_its_price_at_limblox_is_still_sold(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox(['/instant/quote' => Factory::response($this->limbloxQuote('buyable', ['priceUsd' => '0.82']))]);

        $this->order($this->package)->assertStatus(201);
        $this->assertSame(156, Order::sole()->roblox_user_id);
    }

    /**
     * @param  array<string, PromiseInterface>  $answers
     */
    #[DataProvider('problemsBeforeThePayment')]
    public function test_nobody_can_pay_when_limblox_cannot_deliver(array $answers, int $status, string $code): void
    {
        Exceptions::fake();
        $this->fakeRoblox();
        $this->fakeLimblox($answers);

        $this->order($this->package)->assertStatus($status)->assertJsonPath('error.code', $code);

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame([], $this->requestsTo('/orders/smart'));
    }

    /**
     * @return array<string, array{array<string, PromiseInterface>, int, string}>
     */
    public static function problemsBeforeThePayment(): array
    {
        return [
            'age check not done' => [['/instant/quote' => Factory::response(['kind' => 'not_eligible', 'reason' => 'age_check_required'])], 422, 'ACCOUNT_NOT_ELIGIBLE'],
            'receive limit reached' => [['/instant/quote' => Factory::response(['kind' => 'not_eligible', 'reason' => 'receive_limit_exceeded', 'retryAfter' => '2026-12-28T00:00:00.000Z'])], 422, 'ACCOUNT_RECEIVE_LIMIT'],
            'no instant stock' => [['/instant/quote' => Factory::response(['kind' => 'unavailable', 'reason' => 'no_stock'])], 409, 'OUT_OF_STOCK'],
            'amount above the maximum' => [['/instant/quote' => Factory::response(['kind' => 'unavailable', 'reason' => 'above_maximum', 'maxRobux' => 50])], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'amount below the minimum' => [['/instant/quote' => Factory::response(['kind' => 'unavailable', 'reason' => 'below_minimum'])], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'checkout is closed' => [['/instant/quote' => Factory::response(['kind' => 'unavailable', 'reason' => 'checkout_unavailable'])], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'price is above our sell price' => [['/instant/quote' => Factory::response(['kind' => 'buyable', 'robux' => 100, 'priceUsd' => '0.99', 'minRobux' => 10, 'maxRobux' => 5000])], 503, 'DELIVERY_UNAVAILABLE'],
            'a quote without a price' => [['/instant/quote' => Factory::response(['kind' => 'buyable', 'robux' => 100])], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'a quote of an unknown kind' => [['/instant/quote' => Factory::response(['kind' => 'maybe'])], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'a quote that is not JSON' => [['/instant/quote' => Factory::response('<html>Bad gateway</html>', 200)], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'a quote that times out' => [['/instant/quote' => Factory::failedConnection('cURL error 28: Operation timed out')], 503, 'SUPPLIER_CHECK_UNAVAILABLE'],
            'balance too low' => [['/balance' => Factory::response(['balanceUsd' => '0.50', 'dailyRemainingUsd' => '25.00'])], 503, 'DELIVERY_UNAVAILABLE'],
            'daily budget used up' => [['/balance' => Factory::response(['balanceUsd' => '50.00', 'dailyRemainingUsd' => '0.50'])], 503, 'DELIVERY_UNAVAILABLE'],
            'balance without the fields' => [['/balance' => Factory::response(['currency' => 'USD'])], 503, 'DELIVERY_UNAVAILABLE'],
            'balance that times out' => [['/balance' => Factory::failedConnection('cURL error 28: Operation timed out')], 503, 'DELIVERY_UNAVAILABLE'],
        ];
    }

    public function test_the_admin_hears_once_per_hour_that_the_balance_is_too_low(): void
    {
        Exceptions::fake();
        $this->fakeRoblox();
        $this->fakeLimblox(['/balance' => Factory::response(['balanceUsd' => '0.50', 'dailyRemainingUsd' => '25.00'])]);

        $this->order($this->package)->assertStatus(503);
        $this->order($this->package)->assertStatus(503);

        Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::LowSupplierBalance
            && $job->details === ['supplier' => 'limblox', 'balance' => '0.50 USD', 'needed' => '0.83 USD']);

        $this->travel(61)->minutes();
        $this->order($this->package)->assertStatus(503);
        Bus::assertDispatchedTimes(NotifyAdminJob::class, 2);
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame([], $this->requestsTo('/instant/quote'));
    }

    public function test_without_a_key_nobody_can_order_and_the_admin_hears_it(): void
    {
        Exceptions::fake();
        $this->fakeRoblox();
        config(['services.limblox.api_key' => '']);

        foreach (range(1, 2) as $try) {
            $this->order($this->package)->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
        }

        $this->assertDatabaseCount('orders', 0);
        Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::SupplierAccessDenied
            && $job->details === ['supplier' => 'limblox', 'problem' => 'LIMBLOX_API_KEY not set']);
    }

    public function test_a_sandbox_key_is_refused_in_production(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox();
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->assertRefused('sandbox key');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_sandbox_key_is_refused_while_customers_pay_real_money(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox();
        config(['services.bakong.driver' => 'anajakpay']);

        $this->assertRefused('sandbox key');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_live_key_is_refused_while_the_payment_driver_is_the_mock(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox();
        config(['services.limblox.api_key' => self::LIMBLOX_KEY]);

        $this->assertRefused('BAKONG_DRIVER is mock');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame([], $this->requestsTo('/balance'));
    }

    public function test_a_live_key_is_refused_while_the_lookup_invents_user_ids(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox();
        config([
            'services.limblox.api_key' => self::LIMBLOX_KEY,
            'services.bakong.driver' => 'anajakpay',
            'services.roblox.lookup_driver' => 'mock',
        ]);

        $this->assertRefused('ROBLOX_LOOKUP_DRIVER is mock');
        $this->assertSame([], $this->requestsTo('/balance'));
    }

    public function test_a_live_key_works_with_real_payments_and_the_roblox_lookup(): void
    {
        $this->fakeRoblox();
        $this->fakeLimblox();
        config([
            'services.limblox.api_key' => self::LIMBLOX_KEY,
            'services.bakong.driver' => 'anajakpay',
        ]);

        $this->app->make(SmileOneService::class)->assertCanDeliver($this->package->fresh(), '156');

        $this->assertCount(1, $this->requestsTo('/balance'));
        $this->assertCount(1, $this->requestsTo('/instant/quote'));
    }

    public function test_the_price_list_says_that_instant_transfer_arrives_in_seconds(): void
    {
        $this->topixPackage('mlbb:55', '0.99');

        $times = fn (string $game): array => array_column(
            $this->getJson("/api/packages?game={$game}")->json('packages'),
            'delivery_time',
            'sku',
        );

        $this->assertSame(['1-5 seconds', '5-60 seconds'], [$times('roblox')['RBX-PIN-10'], $times('roblox')['robux_viaid:100']]);
        $this->assertSame('1-3 minutes', $times('mlbb')['mlbb:55']);
    }

    private function assertRefused(string $message): void
    {
        Exceptions::fake();

        try {
            $this->app->make(SmileOneService::class)->assertCanDeliver($this->package->fresh(), '156');
            $this->fail('Limblox accepted a key that it must refuse.');
        } catch (DeliveryUnavailableException) {
            $this->assertStringContainsString($message, Exceptions::reported()[0]->getMessage());
        }
    }

    private function order(Package $package, string $username = 'Builder_KH'): TestResponse
    {
        return $this->postJson('/api/orders', [
            'game' => 'roblox',
            'package_id' => $package->id,
            'player_id' => $username,
            'age_verified' => true,
        ]);
    }
}
