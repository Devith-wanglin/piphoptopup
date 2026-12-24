<?php

declare(strict_types=1);

namespace App\Services\Roblox\Suppliers;

use App\Exceptions\DeliveryPendingException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Interfaces\PinSupplierInterface;
use App\Models\Order;
use App\Models\Package;
use App\Services\Supplier\SupplierClient;
use Illuminate\Support\Facades\Cache;

/**
 * Buys Roblox gift cards from FazerCards. Written after their public OpenAPI description (https://api.fzr.cards) and
 * not tried with a real account yet.
 *
 * FazerCards has many categories with Roblox cards and names most cards in Robux, so a value in USD does not say which
 * card to buy. An admin chooses it: `backup_sku` of the package is `category_id:card_id`, with the ids from
 * GET /giftcards and GET /giftcards/cards.
 */
class FazerCardsPinSupplier implements PinSupplierInterface
{
    private const string SUPPLIER = 'fazercards';

    /**
     * FazerCards asks to keep the catalogue for 5 to 15 minutes.
     */
    private const int OFFERS_CACHE_SECONDS = 300;

    private const int BALANCE_CACHE_SECONDS = 60;

    private const string STATUS_COMPLETED = 'completed';

    /**
     * Final, like `completed`, but there will be no code.
     */
    private const array FAILED_STATUSES = ['failed', 'refund'];

    public function __construct(private readonly SupplierClient $client) {}

    public function assertConfigured(): void
    {
        $this->client->assertConfigured(self::SUPPLIER);
    }

    public function assertCanBuy(Package $package): void
    {
        [$categoryId, $cardId] = $this->cardOf($package);
        $offers = Cache::remember(
            "fazercards.offers.{$categoryId}",
            self::OFFERS_CACHE_SECONDS,
            fn (): array => $this->offers($categoryId),
        );
        $price = $this->checkedPrice($offers, $cardId, $package->sell_price);
        $balance = Cache::remember('fazercards.balance', self::BALANCE_CACHE_SECONDS, $this->checkBalance(...));

        if ((float) $balance < (float) $price) {
            throw new SupplierException("UNKNOWN: the balance at FazerCards ({$balance} USD) is too low for a card of {$price} USD.");
        }
    }

    public function buyPin(Order $order): array
    {
        $purchase = $order->fulfillment_ref === null
            ? $this->createOrder($order)
            : $this->client->poll(fn (): array => $this->getOrderStatus($order->fulfillment_ref));

        if (in_array($purchase['status'], self::FAILED_STATUSES, true)) {
            $reference = $order->fulfillment_ref;
            $order->update(['fulfillment_supplier' => null, 'fulfillment_ref' => null]);

            throw new PermanentSupplierException("UNKNOWN: FazerCards could not deliver {$reference} ({$purchase['status']}).");
        }
        if ($purchase['code'] === null) {
            throw new DeliveryPendingException(
                "TIMEOUT: FazerCards has not delivered {$order->fulfillment_ref} yet (status {$purchase['status']}).",
            );
        }

        return ['code' => $purchase['code'], 'cost_usd' => $purchase['cost_usd']];
    }

    public function getOrderStatus(string $supplierRef): array
    {
        return $this->read($this->client->get(self::SUPPLIER, '/orders/'.rawurlencode($supplierRef)));
    }

    public function checkBalance(): string
    {
        $balance = $this->client->get(self::SUPPLIER, '/balance')['balance'] ?? null;

        return is_numeric($balance) ? (string) $balance : throw $this->unreadable('balance');
    }

    /**
     * @return array{status: string, code: string|null, cost_usd: string|null}
     */
    private function createOrder(Order $order): array
    {
        [$categoryId, $cardId] = $this->cardOf($order->package);

        // Only before the first request. After it, a missing card can be the one that we have bought.
        if ($order->fulfillment_supplier === null) {
            $this->checkedPrice($this->offers($categoryId), $cardId, $order->amount_usd);
        }

        return $this->read($this->client->order(
            self::SUPPLIER,
            '/giftcards/order',
            $order,
            ['category_id' => $categoryId, 'card_id' => $cardId, 'quantity' => 1],
            fn (array $answer): mixed => $answer['order']['id'] ?? null,
        ));
    }

    /**
     * @return array{string, string} category_id and card_id
     */
    private function cardOf(Package $package): array
    {
        $ids = explode(':', (string) $package->backup_sku, 2);

        return count($ids) === 2 && ! in_array('', $ids, true) ? $ids : throw new PermanentSupplierException(
            "UNKNOWN: the backup SKU of {$package->primary_sku} must be category_id:card_id of a FazerCards gift card.",
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function offers(string $categoryId): array
    {
        $offers = $this->client->get(self::SUPPLIER, '/giftcards/cards', ['category_id' => $categoryId])['offers'] ?? null;

        return is_array($offers) ? $offers : throw $this->unreadable('list of cards');
    }

    /**
     * The price in USD of one card, when it can be bought now and without a loss.
     *
     * @param  list<array<string, mixed>>  $offers
     */
    private function checkedPrice(array $offers, string $cardId, string $sellPrice): string
    {
        $offer = collect($offers)->firstWhere('card_id', '===', $cardId)
            ?? throw new PermanentSupplierException("UNKNOWN: FazerCards does not offer the card {$cardId} in this category.");

        if (! is_int($offer['stock'] ?? null) || ! is_numeric($offer['price_usd'] ?? null)) {
            throw $this->unreadable('stock or price');
        }
        if ($offer['stock'] < 1) {
            throw new PermanentSupplierException(
                "OUT_OF_STOCK: FazerCards has no card {$cardId} left.",
                PermanentSupplierException::OUT_OF_STOCK,
            );
        }
        if (($offer['min_order_quantity'] ?? 1) > 1) {
            throw new PermanentSupplierException("UNKNOWN: FazerCards does not sell the card {$cardId} one by one.");
        }
        if ((float) $offer['price_usd'] > (float) $sellPrice) {
            throw new PermanentSupplierException(
                "UNKNOWN: FazerCards asks {$offer['price_usd']} USD for the card {$cardId}, and we sell it for {$sellPrice} USD.",
            );
        }

        return (string) $offer['price_usd'];
    }

    /**
     * @param  array<mixed>  $answer
     * @return array{status: string, code: string|null, cost_usd: string|null}
     */
    private function read(array $answer): array
    {
        $status = $answer['order']['status'] ?? null;

        if (! is_string($status)) {
            throw $this->unreadable('status');
        }

        $cards = $answer['order']['cards'] ?? null;
        $code = $status === self::STATUS_COMPLETED && is_array($cards) && count($cards) === 1 ? trim((string) reset($cards)) : '';
        $cost = $answer['order']['total_usd'] ?? null;

        return [
            'status' => $status,
            'code' => $code === '' ? null : $code,
            'cost_usd' => is_numeric($cost) ? (string) $cost : null,
        ];
    }

    private function unreadable(string $part): SupplierException
    {
        return new SupplierException("UNKNOWN: the answer of FazerCards has no {$part}.");
    }
}
