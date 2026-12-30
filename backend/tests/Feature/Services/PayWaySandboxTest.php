<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Enums\PinCodeStatus;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\BuildsRouting;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesPayWay;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * The sandbox of PayWay reports orders as paid without real money. Every supplier takes real money, and the codes in our stock
 * are real too.
 */
class PayWaySandboxTest extends TestCase
{
    use BuildsRouting, CreatesOrders, FakesLimblox, FakesPayWay, FakesTopix, RefreshDatabase, RunsDeliveries;

    private const string NEXUS_ID = '3f2c0d4e-1111-4222-8333-444455556666';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        config(['services.topix.allow_mock_payments' => false, 'services.payway.base_url' => self::PAYWAY_SANDBOX, 'queue.default' => 'database']);
        $this->usePayWay();
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class]);
    }

    /**
     * The payment is found in the sandbox. The delivery can start before or after PAYWAY_BASE_URL has changed.
     */
    #[DataProvider('suppliersBeforeAndAfterTheChange')]
    public function test_an_order_that_was_paid_in_the_sandbox_is_never_delivered(string $supplier, string $payWayUrl): void
    {
        $order = $this->paidOrder($supplier);
        $this->assertTrue(Transaction::sole()->raw_payload['raw']['sandbox']);

        config(['services.payway.base_url' => $payWayUrl]);
        $this->work('high');

        $this->assertManualReview($order->refresh(), 'supplier_failed');
        $this->assertStringContainsString('paid in the sandbox of PayWay', $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertNothingBought();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function suppliersBeforeAndAfterTheChange(): iterable
    {
        foreach (array_keys(self::suppliers()) as $supplier) {
            yield "{$supplier}, still the sandbox" => [$supplier, self::PAYWAY_SANDBOX];
            yield "{$supplier}, the real address now" => [$supplier, 'https://payway.test'];
        }
    }

    /**
     * Shows that the orders above would arrive at the supplier without the sandbox.
     */
    #[DataProvider('suppliers')]
    public function test_an_order_that_was_paid_at_the_real_address_is_delivered(string $supplier): void
    {
        config(['services.payway.base_url' => 'https://payway.test']);
        $order = $this->paidOrder($supplier);
        $this->assertFalse(Transaction::sole()->raw_payload['raw']['sandbox']);

        $this->work('high');

        $order->refresh();
        $this->assertNotSame(OrderStatus::ManualReview, $order->status, (string) $order->fulfillmentAttempts()->value('error_message'));
        $this->assertNotNull($order->fulfillment_ref);
        $this->assertCount($supplier === 'our PIN stock' ? 0 : 1, $this->purchases());
        $this->assertSame($supplier === 'our PIN stock' ? 1 : 0, PinCode::where('code_hash', PinCode::hashOf('REAL-1'))->where('status', PinCodeStatus::Used)->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function suppliers(): array
    {
        $names = ['Topix', 'a gift card of Topix', 'Limblox', 'Smile.one', 'The Nexus', 'FazerCards', 'our PIN stock'];

        return array_combine($names, array_map(fn (string $name): array => [$name], $names));
    }

    /**
     * Nobody can tell where this order was paid, for example when its status was changed by hand.
     */
    public function test_an_order_without_a_payment_is_not_delivered_while_the_settings_have_the_sandbox(): void
    {
        $order = $this->abaOrder(attributes: ['status' => OrderStatus::Paid, 'paid_at' => now()], package: $this->packageOf('Topix'));

        $this->deliver($order);

        $this->assertManualReview($order, 'supplier_failed');
        $this->assertNothingBought();
    }

    #[TestWith([self::PAYWAY_SANDBOX])]
    #[TestWith(['https://payway.test'])]
    public function test_an_admin_cannot_give_a_code_of_our_stock_to_such_an_order(string $payWayUrl): void
    {
        $order = $this->paidOrder('our PIN stock');
        $this->work('high');
        config(['services.payway.base_url' => $payWayUrl]);
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'completed', 'note' => 'By hand'])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
        $this->assertNothingBought();
    }

    /**
     * The package was out of stock when the payment came, so the owner may choose the other supplier.
     */
    #[TestWith(['topix', self::PAYWAY_SANDBOX, self::PAYWAY_SANDBOX, false])]
    #[TestWith(['topix', self::PAYWAY_SANDBOX, 'https://payway.test', false])]
    #[TestWith(['topix', 'https://payway.test', 'https://payway.test', true])]
    #[TestWith(['limblox', self::PAYWAY_SANDBOX, self::PAYWAY_SANDBOX, false])]
    #[TestWith(['limblox', self::PAYWAY_SANDBOX, 'https://payway.test', false])]
    #[TestWith(['limblox', 'https://payway.test', 'https://payway.test', true])]
    public function test_the_owner_can_only_send_an_order_with_real_money_to_another_supplier(string $supplier, string $paidAt, string $payWayUrl, bool $isBought): void
    {
        config(['services.payway.base_url' => $paidAt]);
        $order = $this->paidOrder('Limblox');
        $order->update(['status' => OrderStatus::ManualReview, 'failure_reason' => 'out_of_stock']);
        config([
            'inventory.routing.enabled' => true,
            'services.roblox.supplier_driver' => $supplier === 'topix' ? 'limblox' : 'topix',
            'services.payway.base_url' => $payWayUrl,
        ]);
        $mappings = array_map(fn (string $code) => $this->verifySupplier($order->package, $code), ['topix' => 'topix', 'limblox' => 'limblox']);

        $this->withToken($this->tokenFor($this->routingOwner()))->postJson("/api/admin/orders/{$order->id}/routing-decisions", [
            'supplier' => $supplier,
            'package_supplier_mapping_id' => $mappings[$supplier]->id,
            'confirmed' => true,
            'customer_consent_note' => $supplier === 'topix' ? 'The customer agrees' : null,
        ])->assertJsonPath('data.status', $isBought ? 'submitted' : 'failed');

        $order->refresh();

        if ($isBought) {
            $this->assertSame([OrderStatus::Processing, $supplier], [$order->status, $order->fulfillment_supplier]);
            $this->assertCount(1, $this->purchases());

            return;
        }
        $this->assertSame([OrderStatus::ManualReview, null], [$order->status, $order->fulfillment_supplier]);
        $this->assertStringContainsString('paid in the sandbox of PayWay', $order->fulfillmentAttempts()->sole()->error_message);
        $this->assertNothingBought();
    }

    /**
     * For a developer who wants to test Topix with a few cents of the own balance.
     */
    #[TestWith(['Topix'])]
    #[TestWith(['a gift card of Topix'])]
    public function test_topix_allow_mock_payments_sends_such_an_order_anyway(string $supplier): void
    {
        config(['services.topix.allow_mock_payments' => true]);
        $order = $this->paidOrder($supplier);

        $this->work('high');

        $this->assertSame(['topix', 'TPX-1'], [$order->refresh()->fulfillment_supplier, $order->fulfillment_ref]);
        $this->assertCount(1, $this->purchases());
    }

    /**
     * It is only about Topix.
     */
    #[TestWith(['Limblox'])]
    #[TestWith(['Smile.one'])]
    #[TestWith(['The Nexus'])]
    #[TestWith(['FazerCards'])]
    #[TestWith(['our PIN stock'])]
    public function test_topix_allow_mock_payments_changes_nothing_for_the_others(string $supplier): void
    {
        config(['services.topix.allow_mock_payments' => true]);
        $order = $this->paidOrder($supplier);

        $this->work('high');

        $this->assertManualReview($order->refresh(), 'supplier_failed');
        $this->assertNothingBought();
    }

    /**
     * An order that this supplier delivers, paid at the address in PAYWAY_BASE_URL. Its delivery waits in the queue.
     */
    private function paidOrder(string $supplier): Order
    {
        $order = $this->abaOrder(attributes: ['roblox_user_id' => 156], package: $this->packageOf($supplier));
        $this->fakePayWay($this->payWayPayment('APPROVED', ['payment_amount' => (float) $order->amount_usd]));

        $this->sendPayWayWebhook()->assertStatus(200);

        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);

        return $order;
    }

    private function packageOf(string $supplier): Package
    {
        $seeded = fn (string $sku, array $changes): Package => tap(Package::where('primary_sku', $sku)->firstOrFail())->update($changes);

        switch ($supplier) {
            case 'Topix':
                $this->fakeTopix();

                return $this->topixPackage();
            case 'a gift card of Topix':
                $this->fakeTopix(['/track_order' => $this->tracked('successful', extra: ['voucher' => 'ABCD-1234-5678'])]);

                return $this->topixPackage('RBX-PIN-50 Robux');
            case 'Limblox':
                $this->useLimblox();
                $this->fakeLimblox();
                $this->fakeTopix();

                return $this->topixPackage('robux_viaid:100');
            case 'Smile.one':
                config(['services.supplier.driver' => 'smileone', 'services.smileone' => [
                    'base_url' => 'https://smile-one.test/br', 'uid' => '100', 'email' => 'shop@example.com', 'api_key' => 'test-key',
                ]]);
                Http::fake(['https://smile-one.test/br/smilecoin/api/createorder' => Http::response(['status' => 200, 'order_id' => 1])]);

                return $seeded('MLBB-DIA-56', ['primary_sku' => '13']);
            case 'The Nexus':
                config(['services.supplier.driver' => 'nexus', 'services.nexus.api_key' => 'test-key']);
                Http::fake([
                    'https://thenexus.store/api/reseller/v1/products*' => Http::response(['has_more' => false, 'products' => [[
                        'id' => self::NEXUS_ID, 'title' => '56 Diamonds', 'section' => 'order', 'delivery_kind' => 'id', 'player_field' => 'game_id',
                        'min_qty' => 1, 'reseller_price_usd' => 0.81, 'stock' => null, 'fields' => [
                            ['key' => 'game_id', 'label' => 'Player ID', 'required' => true], ['key' => 'zone_id', 'label' => 'Zone ID', 'required' => true],
                        ],
                    ]]]),
                    'https://thenexus.store/api/reseller/v1/batches' => Http::response([
                        'batch_code' => 'NXB-1', 'items' => [['order_code' => 'NX-1', 'state' => 'delivered']],
                    ], 201),
                ]);

                return $seeded('MLBB-DIA-56', ['primary_sku' => self::NEXUS_ID]);
            case 'FazerCards':
                config(['services.roblox.pin_driver' => 'stock', 'services.roblox.pin_supplier' => 'fazercards', 'services.fazercards.api_key' => 'test-key']);
                Http::fake([
                    'https://api.fzr.cards/api/v2/giftcards/cards*' => Http::response(['ok' => true, 'offers' => [[
                        'card_id' => 'card_10usd', 'name' => '800 Robux', 'price_usd' => '8.1500', 'stock' => 12, 'min_order_quantity' => 1, 'max_order_quantity' => 10,
                    ]]]),
                    'https://api.fzr.cards/api/v2/giftcards/order' => Http::response(['ok' => true, 'order' => [
                        'id' => 'ord-1', 'status' => 'completed', 'price_usd_per_unit' => '8.1500', 'total_usd' => '8.1500', 'cards' => ['ABCD-1234-5678'],
                    ]]),
                ]);

                return $seeded('RBX-PIN-10', ['backup_sku' => 'gc_roblox_1:card_10usd']);
            default:
                config(['services.roblox.pin_driver' => 'stock']);
                PinCode::factory()->create(['code' => 'REAL-1']);

                return Package::where('primary_sku', 'RBX-PIN-10')->firstOrFail();
        }
    }

    /**
     * @return list<Request> everything that would have cost us money
     */
    private function purchases(): array
    {
        return array_merge(...array_map(
            $this->requestsTo(...),
            ['/topix_reseller_topup_api', '/orders/smart', '/createorder', '/batches', '/giftcards/order'],
        ));
    }

    private function assertNothingBought(): void
    {
        $this->assertSame([], $this->purchases());
        $this->assertSame(0, PinCode::where('status', '!=', PinCodeStatus::Available)->count());
    }
}
