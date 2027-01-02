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
use Illuminate\Support\Str;
use stdClass;

/**
 * Robux by username from Nexus. It steps in when Limblox cannot send an Instant Transfer, see RobuxFallbackService.
 * GameCorePinSupplier buys gift cards with the same requests.
 *
 * Nexus recognizes a repeat by its `externalId`, its product and its data. So the product and the name of its field are saved with the
 * order before the first request, and every further try sends the same, also when an admin has changed the link or Nexus has changed
 * the field since.
 *
 * But an order that has failed there does not count any more, and it can fail with DELIVERY_UNCONFIRMED: then the customer may have the
 * goods. So before every repeat, we ask for the order of the try before, and never send it again when there is one.
 */
class GameCoreSupplierDriver implements SupplierInterface
{
    private const string REFERENCE_PREFIX = 'gamecore:';

    private const string NO_MONEY_CODE = 'NOT_ENOUGH_SHOP_BALANCE';

    public function __construct(
        private readonly SupplierClient $client,
        private readonly GameCoreService $gamecore,
        private readonly GameCoreCatalog $catalog,
        private readonly SupplierBalanceService $balances,
    ) {}

    /**
     * Our own reference of an order. It shows that Nexus got the order, or gets it next.
     */
    public static function referenceOf(Order $order, SupplierProduct $product): string
    {
        return self::REFERENCE_PREFIX.implode(':', [$order->order_number, $product->product_code, $product->details['username_field'] ?? '']);
    }

    public static function isReference(string $reference): bool
    {
        return str_starts_with($reference, self::REFERENCE_PREFIX);
    }

    /**
     * @return array{string, string} the product ID at Nexus, and the field for the username, which is empty for a gift card
     */
    public static function readReference(string $reference): array
    {
        // The product ID has colons too.
        $parts = explode(':', $reference);

        return [implode(':', array_slice($parts, 2, -1)), (string) end($parts)];
    }

    public function assertCanDeliver(Package $package): void
    {
        $this->assertReady();
        $offer = $this->catalog->offerOf($package) ?? throw new PermanentSupplierException(
            "OUT_OF_STOCK: Nexus does not sell {$package->primary_sku} now.",
            PermanentSupplierException::OUT_OF_STOCK,
        );
        ['price' => $price] = $this->check($package, $offer->product_code, $package->sell_price);
        $balance = $this->gamecore->balance();

        if ($balance < $price) {
            $this->balances->reportTooLow(GameCoreService::SUPPLIER, (string) $balance, $price);

            throw new PermanentSupplierException("UNKNOWN: our balance at Nexus is {$balance} USD, but {$price} USD are needed.");
        }
    }

    public function fulfill(Order $order): array
    {
        if ($order->fulfillment_ref === null) {
            $this->submit($order);
        }

        return ['success' => true, 'supplier_ref' => $order->fulfillment_ref, 'cost_usd' => $this->result($order)['cost_usd']];
    }

    /**
     * Send the order for the first time, or again with the same number after a try without a clear answer.
     *
     * @throws SupplierException
     */
    public function submit(Order $order): void
    {
        $this->assertReady($order);
        $reference = $order->fulfillment_request_ref ?? self::referenceOf($order, GameCoreCatalog::linkedProduct($order->package)
            ?? throw new PermanentSupplierException("UNKNOWN: {$order->package->primary_sku} is not linked to a product of Nexus with the same amount."));
        [$productId, $field] = self::readReference($reference);

        // Only before the first request. After it, a product that is gone can be the one that we have bought.
        if ($order->fulfillment_supplier === null) {
            ['price' => $price, 'field' => $field] = $this->check($order->package, $productId, $order->amount_usd);
            $reference = Str::beforeLast($reference, ':').':'.$field;
            // RobuxFallbackService has saved the field of the last catalog, and claim() never replaces a saved reference.
            Order::whereKey($order->id)
                ->whereNull('fulfillment_supplier')
                ->whereNotNull('fulfillment_request_ref')
                ->update(['fulfillment_request_ref' => $reference]);
        }

        try {
            $this->client->order(
                GameCoreService::SUPPLIER,
                GameCoreCatalog::apiOf($productId).'/orders',
                $order,
                [
                    'product' => $productId,
                    // Nexus wants an object, and an empty array would be a list in JSON.
                    'deliveryData' => $field === '' ? new stdClass : [$field => $order->player_id],
                    // Not only the order number: another server with the same shop token can have the same one.
                    'externalId' => $order->idempotencyKey(),
                    'amount' => 1,
                    // Nexus then refuses the order instead of taking more than the customer has paid.
                    'maxTotalPrice' => (float) $order->amount_usd,
                ],
                fn (array $answer): mixed => $answer['id'] ?? null,
                ['fulfillment_request_ref' => $reference],
                fn (): ?string => $this->earlierOrder($order, $productId),
            );
        } catch (PermanentSupplierException $e) {
            if (str_contains($e->getMessage(), self::NO_MONEY_CODE)) {
                $this->balances->reportTooLow(GameCoreService::SUPPLIER, '?', $price ?? (float) $order->amount_usd);
            }

            throw $e;
        }

        Log::info('gamecore.order.accepted', ['order_number' => $order->order_number, 'gamecore_order' => $order->fulfillment_ref]);
    }

    /**
     * @return array{status: string, code: string|null, cost_usd: string|null, problem: string|null, product_id: string|null, external_id: string|null}
     *
     * @throws DeliveryPendingException while Nexus is still delivering
     * @throws PermanentSupplierException when Nexus could not deliver and has given our money back, or when it does not know that
     */
    public function result(Order $order): array
    {
        $code = (string) $order->fulfillment_ref;
        // A problem with a question about an accepted order only means that we have to wait longer.
        $result = $this->client->poll(fn (): array => $this->gamecore->order($code));

        if ($result['status'] === GameCoreService::FAILED) {
            // Without the supplier name the order goes to manual review as `supplier_failed`. The order number of Nexus stays,
            // so that an admin can still find it.
            $order->update(['fulfillment_supplier' => null]);

            throw new PermanentSupplierException(self::failureText($code, $result['problem']));
        }
        if ($result['status'] === GameCoreService::UNCLEAR) {
            // The supplier name stays, so the order goes to manual review as `delivery_unclear`, and nobody sends it again.
            throw new PermanentSupplierException("UNKNOWN: Nexus does not know whether {$code} was delivered ({$result['problem']}). Ask its support first.");
        }
        if ($result['status'] !== GameCoreService::COMPLETED) {
            throw new DeliveryPendingException("TIMEOUT: Nexus has not delivered {$code} yet.");
        }

        return $result;
    }

    public static function failureText(string $code, ?string $problem): string
    {
        return "UNKNOWN: Nexus could not deliver {$code} (".($problem ?? 'no reason given').').';
    }

    /**
     * The order that Nexus already has for a try before. When it has one, that one counts, whatever became of it.
     *
     * @throws DeliveryPendingException when Nexus does not answer
     * @throws PermanentSupplierException when it is an order for something else
     */
    private function earlierOrder(Order $order, string $productId): ?string
    {
        $earlier = $this->client->poll(fn (): ?array => $this->gamecore->orderByExternalId($order->idempotencyKey()));

        if ($earlier !== null && $earlier['product'] !== $productId) {
            throw new PermanentSupplierException("UNKNOWN: Nexus has {$earlier['id']} with our number, but for {$earlier['product']} and not for {$productId}.");
        }

        return $earlier['id'] ?? null;
    }

    /**
     * Ask for the product once more, because its price and the name of its field can change at any time.
     *
     * @return array{price: float, field: string} the field for the username, which is empty for a gift card
     *
     * @throws SupplierException
     */
    private function check(Package $package, string $productId, string $sellPrice): array
    {
        $product = $this->gamecore->product($productId);
        $facts = GameCoreCatalog::describe($product);
        $kind = $package->isGiftCard() ? GameCoreCatalog::CARD : GameCoreCatalog::TOP_UP;

        if ($facts['kind'] !== $kind || $facts['amount'] !== GameCoreCatalog::amountOf($package)) {
            throw new PermanentSupplierException(
                "UNKNOWN: the product {$productId} of Nexus has changed and is not {$package->primary_sku} any more. Load the catalog again.",
            );
        }

        $price = GameCoreCatalog::priceOf($product) ?? throw new PermanentSupplierException(
            "OUT_OF_STOCK: the product {$productId} of Nexus has no price now.",
            PermanentSupplierException::OUT_OF_STOCK,
        );

        if ($price > (float) $sellPrice) {
            throw new PermanentSupplierException(
                "UNKNOWN: Nexus asks {$price} USD for {$package->primary_sku}, and we sell it for {$sellPrice} USD.",
            );
        }

        return ['price' => $price, 'field' => (string) $facts['username_field']];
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
            throw new PermanentSupplierException('Nexus is switched off (GAMECORE_ENABLED).');
        }
        // MockGameCore answers there.
        if (ServiceMode::isMock()) {
            return;
        }

        $testMoney = BakongService::testMoneyReason($order);
        $isSandbox = GameCoreService::isSandbox();

        if ($testMoney === null && $isSandbox) {
            throw new PermanentSupplierException('The sandbox of Nexus gives invented orders, but customers pay with real money. Change GAMECORE_BASE_URL.');
        }
        if ($testMoney !== null && ! $isSandbox) {
            throw new PermanentSupplierException("Nexus takes real money, but {$testMoney}. Use its sandbox (GAMECORE_BASE_URL) until payments are real.");
        }
    }
}
