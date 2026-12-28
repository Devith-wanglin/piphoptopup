<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\MappingState;
use App\Enums\OrderStatus;
use App\Enums\StockStatus;
use App\Enums\TransactionStatus;
use App\Models\Order;
use App\Models\Package;
use App\Models\Transaction;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\GuardsStock;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Before an order is sent to a supplier, the stock is checked again. A paid order whose package cannot be sold waits
 * for an admin: no supplier order is made, and the payment and the order stay.
 */
class SellabilitySubmissionTest extends TestCase
{
    use CreatesOrders, FakesLimblox, FakesTopix, GuardsStock, RefreshDatabase, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-28 12:00:00');
        config(['inventory.guard' => 'enforce']);
        $this->useTopix();
        $this->useLimblox(['api_key' => self::LIMBLOX_SANDBOX_KEY]);
    }

    public function test_a_paid_topix_order_goes_to_manual_review_when_the_product_left_the_price_list(): void
    {
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::OutOfStock, 'not_listed');
        $order = $this->paid($package);
        $payment = $order->transactions()->sole();

        $this->deliver($order);

        $this->assertManualReview($order, 'out_of_stock');
        $this->assertSame([], $this->requestsTo('/topix_reseller_topup_api'));
        // The payment and the time of the payment stay as they were.
        $this->assertTrue($order->fresh()->paid_at->equalTo($order->paid_at));
        $this->assertSame($payment->only(['id', 'external_ref', 'amount', 'status']), $order->transactions()->sole()->only(['id', 'external_ref', 'amount', 'status']));
        $this->assertSame('verified', $order->transactions()->sole()->status->value);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('staleOrFailedLists')]
    public function test_a_paid_topix_order_waits_for_an_admin_when_the_price_list_cannot_be_trusted(array $changes): void
    {
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::Unknown, 'listed', $changes);
        $order = $this->paid($package);

        $this->deliver($order);

        $this->assertManualReview($order, 'supplier_check_unavailable');
        $this->assertSame([], $this->requestsTo('/topix_reseller_topup_api'));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function staleOrFailedLists(): array
    {
        return [
            'an old list' => [['observed_at' => '2026-12-28 10:29:00']],
            'a failed check' => [['stock_status' => StockStatus::ApiError, 'stock_reason' => 'timeout', 'observed_at' => '2026-12-28 11:59:00']],
        ];
    }

    public function test_log_only_mode_sends_the_order_and_writes_it_to_the_log(): void
    {
        $this->fakeTopix();
        config(['inventory.guard' => 'log']);
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::OutOfStock, 'not_listed');
        $order = $this->paid($package);
        $guards = new \ArrayObject;
        $this->listenToGuard($guards);

        $this->deliver($order);

        $this->assertSame([OrderStatus::Processing, 'topix', null], [$order->fresh()->status, $order->fresh()->fulfillment_supplier, $order->fresh()->failure_reason]);
        $this->assertCount(1, $this->requestsTo('/topix_reseller_topup_api'));
        $this->assertSame('would_block', $guards[0]['action']);
        $this->assertSame('submission', $guards[0]['stage']);
        $this->assertSame('OUT_OF_STOCK', $guards[0]['code']);
    }

    public function test_the_guard_does_nothing_while_it_is_off(): void
    {
        $this->fakeTopix();
        config(['inventory.guard' => 'off']);
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::OutOfStock, 'not_listed');
        $order = $this->paid($package);

        $this->deliver($order);

        $this->assertSame([OrderStatus::Processing, 'TPX-1'], [$order->fresh()->status, $order->fresh()->fulfillment_ref]);
        $this->assertCount(1, $this->requestsTo('/topix_reseller_topup_api'));
    }

    public function test_an_order_that_was_already_sent_is_never_stopped_by_the_guard(): void
    {
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::OutOfStock, 'not_listed');
        $order = $this->paid($package, [
            'status' => OrderStatus::Processing,
            'fulfillment_supplier' => 'topix',
            'fulfillment_request_ref' => 'TOPUKH-1-x',
            'fulfillment_ref' => 'TPX-1',
        ]);
        $guards = new \ArrayObject;
        $this->listenToGuard($guards);

        $this->deliver($order);

        $this->assertSame([OrderStatus::Processing, null], [$order->fresh()->status, $order->fresh()->failure_reason]);
        $this->assertSame([], $guards->getArrayCopy());
    }

    public function test_a_paid_robux_order_goes_to_manual_review_when_the_pool_is_empty(): void
    {
        $this->fakeLimblox();
        $order = $this->robuxOrder();
        $this->setStock('instant_transfer', StockStatus::OutOfStock, 'shared_pool', ['quantity' => 0, 'max_per_order' => 0]);

        $this->deliver($order);

        $this->assertManualReview($order, 'out_of_stock');
        $this->assertSame([], $this->requestsTo('/orders/smart'));
        $this->assertSame([], $this->requestsTo('/instant/quote'));
    }

    public function test_a_paid_robux_order_is_delivered_when_the_pool_has_enough(): void
    {
        $this->fakeLimblox();
        $order = $this->robuxOrder();
        $this->setStock('instant_transfer', StockStatus::InStock, 'shared_pool', ['quantity' => 14500, 'max_per_order' => 5000]);

        $this->deliver($order);

        $this->assertSame([OrderStatus::Completed, 'limblox'], [$order->fresh()->status, $order->fresh()->fulfillment_supplier]);
        $this->assertCount(1, $this->requestsTo('/orders/smart'));
        $this->assertSame([], $this->requestsTo('/instant/quote'));
    }

    /**
     * Decision D2, at the moment before sending: a stale or failed pool is decided by a live quote.
     *
     * @param  array<string, mixed>  $stock
     * @param  array<string, mixed>|null  $answer  null for the usual buyable quote
     */
    #[DataProvider('liveQuotes')]
    public function test_a_stale_or_failed_pool_asks_the_live_quote_before_sending(array $stock, ?array $answer, ?string $reason, OrderStatus $status): void
    {
        $this->fakeLimblox($answer === null ? [] : ['/instant/quote' => $answer['answer']]);
        $order = $this->robuxOrder();
        $this->setStock('instant_transfer', ...$stock);
        $guards = new \ArrayObject;
        $this->listenToGuard($guards);

        $this->deliver($order);

        $this->assertCount(1, $this->requestsTo('/instant/quote'));
        if ($reason === null) {
            $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
            $this->assertCount(1, $this->requestsTo('/orders/smart'));
        } else {
            $this->assertManualReview($order, $reason);
            $this->assertSame([], $this->requestsTo('/orders/smart'));
            $this->assertSame('blocked', $guards[0]['action']);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, array{answer: mixed}|null, string|null, OrderStatus}>
     */
    public static function liveQuotes(): array
    {
        $stale = [StockStatus::InStock, 'shared_pool', ['quantity' => 14500, 'max_per_order' => 5000, 'observed_at' => '2026-12-28 11:54:00']];
        $failed = [StockStatus::ApiError, 'timeout', ['quantity' => 14500, 'max_per_order' => 5000, 'observed_at' => '2026-12-28 11:59:00']];
        $noStock = ['answer' => Factory::response(['kind' => 'unavailable', 'reason' => 'no_stock'])];

        return [
            'stale, quote is buyable' => [$stale, null, null, OrderStatus::Completed],
            'failed check, quote is buyable' => [$failed, null, null, OrderStatus::Completed],
            'stale, quote has no stock' => [$stale, $noStock, 'out_of_stock', OrderStatus::ManualReview],
            'failed check, quote has no stock' => [$failed, $noStock, 'out_of_stock', OrderStatus::ManualReview],
            'stale, quote fails' => [$stale, ['answer' => Factory::failedConnection()], 'supplier_check_unavailable', OrderStatus::ManualReview],
            'stale, quote says amount above maximum' => [
                $stale, ['answer' => Factory::response(['kind' => 'unavailable', 'reason' => 'above_maximum'])], 'supplier_check_unavailable', OrderStatus::ManualReview,
            ],
        ];
    }

    public function test_an_unverified_mapping_stops_the_order_before_the_supplier(): void
    {
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $mapping = $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::Unknown, 'listed');
        $mapping->update(['state' => MappingState::Unverified]);
        $order = $this->paid($package);

        $this->deliver($order);

        $this->assertManualReview($order, 'supplier_check_unavailable');
        $this->assertSame([], $this->requestsTo('/topix_reseller_topup_api'));
    }

    public function test_a_package_that_was_switched_off_stops_the_order(): void
    {
        $this->fakeTopix();
        $package = $this->topixPackage('mlbb:55');
        $this->verifyMapping($package, 'topix');
        $this->setStock('mlbb:55', StockStatus::Unknown, 'listed');
        $order = $this->paid($package);
        $package->update(['is_active' => false]);

        $this->deliver($order);

        $this->assertManualReview($order, 'supplier_check_unavailable');
        $this->assertSame([], $this->requestsTo('/topix_reseller_topup_api'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function paid(Package $package, array $attributes = []): Order
    {
        $order = $this->createOrder([
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
            'payment_method' => 'anajakpay',
            'payment_ref' => 'PAY-1',
            ...$attributes,
        ], $package);
        Transaction::forceCreate([
            'order_id' => $order->id,
            'gateway' => 'anajakpay',
            'md5_hash' => 'hash-'.$order->id,
            'external_ref' => 'PAY-1',
            'amount' => $order->amount_usd,
            'currency' => 'USD',
            'status' => TransactionStatus::Verified,
        ]);

        return $order->fresh();
    }

    private function robuxOrder(): Order
    {
        $package = $this->topixPackage('robux_viaid:100', '0.83');
        $this->verifyMapping($package, 'limblox');

        return $this->paid($package, [
            'player_id' => 'Builder_KH',
            'zone_id' => null,
            'player_name' => 'Builder',
            'age_verified' => true,
            'roblox_user_id' => 156,
        ]);
    }

    /**
     * @param  \ArrayObject<int, array<string, mixed>>  $guards
     */
    private function listenToGuard(\ArrayObject $guards): void
    {
        Event::listen(MessageLogged::class, function (MessageLogged $log) use ($guards): void {
            if ($log->message === 'inventory.guard') {
                $guards[] = $log->context;
            }
        });
    }
}
