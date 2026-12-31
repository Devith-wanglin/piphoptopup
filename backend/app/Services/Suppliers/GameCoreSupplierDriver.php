<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Exceptions\DeliveryPendingException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Interfaces\SupplierInterface;
use App\Models\Order;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Inventory\SupplierBalanceService;
use App\Services\Payment\BakongService;
use App\Services\Supplier\SupplierClient;
use App\Support\ServiceMode;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Robux by username from GameCore. It steps in when Limblox cannot send an Instant Transfer, see RobuxFallbackService.
 * GameCorePinSupplier buys gift cards with the same requests.
 *
 * GameCore recognizes a repeat by its X-Idempotency-Key and its items. So the product and the name of its field are saved with the
 * order before the first request, and every further try sends the same items, also when an admin has changed the link since.
 */
class GameCoreSupplierDriver implements SupplierInterface
{
    private const string ORDERS_PATH = '/b2b/orders';

    private const string TEST_KEY_PREFIX = 'gc_test_';

    private const string REFERENCE_PREFIX = 'gamecore:';

    public function __construct(
        private readonly SupplierClient $client,
        private readonly GameCoreService $gamecore,
        private readonly GameCoreCatalog $catalog,
        private readonly SupplierBalanceService $balances,
    ) {}

    /**
     * Our own reference of an order. It shows that GameCore got the order, or gets it next.
     */
    public static function referenceOf(Order $order, SupplierProduct $product): string
    {
        return self::REFERENCE_PREFIX.implode(':', [$order->order_number, GameCoreCatalog::idOf($product), $product->details['username_field'] ?? '']);
    }

    public static function isReference(string $reference): bool
    {
        return str_starts_with($reference, self::REFERENCE_PREFIX);
    }

    /**
     * @return array{int, string} the product ID at GameCore, and the field for the username, which is empty for a gift card
     */
    public static function readReference(string $reference): array
    {
        [, , $productId, $field] = explode(':', $reference);

        return [(int) $productId, $field];
    }

    public function assertCanDeliver(Package $package): void
    {
        $this->assertReady();
        $offer = $this->catalog->offerOf($package) ?? throw new PermanentSupplierException(
            "OUT_OF_STOCK: GameCore does not sell {$package->primary_sku} now.",
            PermanentSupplierException::OUT_OF_STOCK,
        );
        $price = $this->checkedPrice($package, GameCoreCatalog::idOf($offer), $offer->details['username_field'] ?? '', $package->sell_price);
        $this->balances->assertEnough(GameCoreService::SUPPLIER, $price);
    }

    public function fulfill(Order $order): array
    {
        if ($order->fulfillment_ref === null) {
            $this->submit($order);
        }

        return ['success' => true, 'supplier_ref' => $order->fulfillment_ref, 'cost_usd' => $this->result($order)['cost_usd']];
    }

    /**
     * Send the order for the first time, or again with the same key after a try without a clear answer.
     *
     * @throws SupplierException
     */
    public function submit(Order $order): void
    {
        $this->assertReady($order);
        $reference = $order->fulfillment_request_ref ?? self::referenceOf($order, GameCoreCatalog::linkedProduct($order->package)
            ?? throw new PermanentSupplierException("UNKNOWN: {$order->package->primary_sku} is not linked to a product of GameCore with the same amount."));
        [$productId, $field] = self::readReference($reference);

        // Only before the first request. After it, a product that is gone can be the one that we have bought.
        if ($order->fulfillment_supplier === null) {
            $price = $this->checkedPrice($order->package, $productId, $field, $order->amount_usd);
        }

        $callback = rtrim((string) config('app.url'), '/').'/api/webhooks/gamecore';

        try {
            $answer = $this->client->order(
                GameCoreService::SUPPLIER,
                self::ORDERS_PATH,
                $order,
                [
                    'items' => [[
                        'productId' => $productId,
                        'quantity' => 1,
                        // GameCore wants an object, and an empty array would be a list in JSON.
                        'deliveryData' => $field === '' ? new stdClass : [$field => $order->player_id],
                    ]],
                    'externalOrderId' => $order->order_number,
                    // GameCore refuses the whole order when it cannot reach the address, such as localhost.
                    ...(str_starts_with($callback, 'https://') ? ['callbackUrl' => $callback] : []),
                ],
                function (array $answer): mixed {
                    GameCoreService::refuseTestOrder($answer);
                    $orders = $answer['data']['orders'] ?? null;

                    return is_array($orders) && count($orders) === 1 ? $orders[0]['code'] ?? null : null;
                },
                ['fulfillment_request_ref' => $reference],
            );
        } catch (PermanentSupplierException $e) {
            if (preg_match('/insufficient balance(?: \(available: (\d+(?:\.\d+)?)\))?/i', $e->getMessage(), $match) === 1) {
                $this->balances->correct(GameCoreService::SUPPLIER, $match[1] ?? '0', $price ?? (float) $order->amount_usd);
            }

            throw $e;
        }

        $this->balances->spend(GameCoreService::SUPPLIER, (string) $order->fulfillment_ref, (float) ($answer['data']['totalAmount'] ?? 0));
        Log::info('gamecore.order.accepted', ['order_number' => $order->order_number, 'gamecore_order' => $order->fulfillment_ref]);
    }

    /**
     * @return array{status: string, code: string|null, cost_usd: string|null, problem: string|null, product_id: int|null, external_id: string|null}
     *
     * @throws DeliveryPendingException while GameCore is still delivering
     * @throws PermanentSupplierException when GameCore could not deliver. It has given our money back by itself
     */
    public function result(Order $order): array
    {
        $code = (string) $order->fulfillment_ref;
        // A problem with a question about an accepted order only means that we have to wait longer.
        $result = $this->client->poll(fn (): array => $this->gamecore->order($code));

        if ($result['status'] === GameCoreService::FAILED) {
            // Without the supplier name the order goes to manual review as `supplier_failed`. The order number of GameCore stays,
            // so that an admin can still find it.
            $order->update(['fulfillment_supplier' => null]);

            throw new PermanentSupplierException(self::failureText($code, $result['problem']));
        }
        if ($result['status'] !== GameCoreService::COMPLETED) {
            throw new DeliveryPendingException("TIMEOUT: GameCore has not delivered {$code} yet.");
        }

        return $result;
    }

    public static function failureText(string $code, ?string $problem): string
    {
        return "UNKNOWN: GameCore could not deliver {$code} (".($problem ?? 'no reason given').').';
    }

    /**
     * Ask for the product once more, because its price and its fields can change at any time.
     *
     * @throws SupplierException
     */
    private function checkedPrice(Package $package, int $productId, string $field, string $sellPrice): float
    {
        $product = $this->gamecore->product($productId);
        $facts = GameCoreCatalog::describe($product);
        $kind = $package->isGiftCard() ? GameCoreCatalog::CARD : GameCoreCatalog::TOP_UP;

        if ($facts['kind'] !== $kind || $facts['amount'] !== GameCoreCatalog::amountOf($package) || (string) $facts['username_field'] !== $field) {
            throw new PermanentSupplierException(
                "UNKNOWN: the product {$productId} of GameCore has changed and is not {$package->primary_sku} any more. Load the catalog again.",
            );
        }

        $price = GameCoreCatalog::priceOf($product) ?? throw new PermanentSupplierException(
            "OUT_OF_STOCK: the product {$productId} of GameCore has no price now.",
            PermanentSupplierException::OUT_OF_STOCK,
        );

        if ($price > (float) $sellPrice) {
            throw new PermanentSupplierException(
                "UNKNOWN: GameCore asks {$price} USD for {$package->primary_sku}, and we sell it for {$sellPrice} USD.",
            );
        }

        return $price;
    }

    /**
     * What stops us from buying something new. Called before the payment and again before every order.
     *
     * @throws PermanentSupplierException
     */
    private function assertReady(?Order $order = null): void
    {
        $this->client->assertConfigured(GameCoreService::SUPPLIER);

        if (! GameCoreService::isEnabled()) {
            throw new PermanentSupplierException('GameCore is switched off (GAMECORE_ENABLED).');
        }
        // MockGameCore answers there.
        if (ServiceMode::isMock()) {
            return;
        }

        $testMoney = BakongService::testMoneyReason($order);
        $isTestKey = str_starts_with((string) config('services.gamecore.api_key'), self::TEST_KEY_PREFIX);

        if ($testMoney === null && $isTestKey) {
            throw new PermanentSupplierException('The test key of GameCore gives invented orders, but customers pay with real money. Use a live key.');
        }
        if ($testMoney !== null && ! $isTestKey) {
            throw new PermanentSupplierException("GameCore takes real money, but {$testMoney}. Use a live key only with real payments.");
        }
    }
}
