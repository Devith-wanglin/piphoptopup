<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Services\Supplier\SupplierClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The supplier `gamecore` is the Nexus Shop API of Amadeus Tech, see Docs/integrations/gamecore.md. It is not The Nexus of
 * TheNexusSupplierDriver.
 *
 * One method per endpoint that we need, written after https://nexus.amadeustech.dev/docs/api (version 1.12.3, read 2 January 2027).
 * The products were read from the real account on 3 January 2027. Nothing was ordered yet. SupplierClient adds the shop token.
 */
class GameCoreService
{
    public const string SUPPLIER = 'gamecore';

    /**
     * What an admin reads. In the account of another company, they would not find the order, and would deliver it twice.
     */
    public const string NAME = 'Nexus';

    public const string COMPLETED = 'completed';

    public const string FAILED = 'failed';

    public const string PENDING = 'pending';

    /**
     * Nexus has not charged the order, but the customer may have got it.
     */
    public const string UNCLEAR = 'unclear';

    public const string UNCLEAR_CODE = 'DELIVERY_UNCONFIRMED';

    private const string SANDBOX_HOST = 'nexus-sandbox.';

    private const int BALANCE_CACHE_SECONDS = 60;

    public function __construct(private readonly SupplierClient $client) {}

    /**
     * Whether we may buy something new. Orders that Nexus already has are finished without it.
     */
    public static function isEnabled(): bool
    {
        return (bool) config('services.gamecore.enabled') && filled(config('services.gamecore.api_key'));
    }

    /**
     * The sandbox invents its deliveries. A customer who has paid real money must never get one.
     */
    public static function isSandbox(): bool
    {
        return str_starts_with((string) parse_url((string) config('services.gamecore.base_url'), PHP_URL_HOST), self::SANDBOX_HOST);
    }

    /**
     * Everything of one category that our shop can order now. A product that is sold out is missing.
     *
     * @param  string  $category  one of GameCoreCatalog::CATEGORIES
     * @return list<array<string, mixed>>
     *
     * @throws SupplierException
     */
    public function products(string $category): array
    {
        $products = $this->client->get(
            self::SUPPLIER,
            GameCoreCatalog::apiOf($category).'/products',
            ['categoryId' => $category, 'include' => 'metadata'],
        );

        return array_is_list($products)
            ? array_values(array_filter($products, is_array(...)))
            : throw new SupplierException("UNKNOWN: Nexus did not return a list of products for {$category}.");
    }

    /**
     * One product with the price of this moment.
     *
     * @return array<string, mixed>
     *
     * @throws SupplierException
     */
    public function product(string $id): array
    {
        try {
            $product = $this->client->get(self::SUPPLIER, GameCoreCatalog::apiOf($id)."/products/{$id}");
        } catch (SupplierException $e) {
            // The real 404 is only the text "404 Not Found", and no JSON.
            throw str_contains($e->getMessage(), 'status 404')
                ? new PermanentSupplierException("OUT_OF_STOCK: Nexus does not sell the product {$id} now.", PermanentSupplierException::OUT_OF_STOCK, $e)
                : $e;
        }

        return ($product['id'] ?? null) === $id
            ? $product
            : throw new SupplierException("UNKNOWN: Nexus did not return the product {$id}.");
    }

    /**
     * What became of an order. A status that we do not know means that Nexus is still working on it.
     *
     * @return array{status: string, code: string|null, cost_usd: string|null, problem: string|null, product_id: string|null, external_id: string|null}
     *
     * @throws SupplierException
     */
    public function order(string $id): array
    {
        $order = $this->client->get(self::SUPPLIER, '/api/v3/orders/'.rawurlencode($id));

        if (! is_int($order['id'] ?? null) || (string) $order['id'] !== $id || ! is_string($order['status'] ?? null)) {
            throw new SupplierException("UNKNOWN: Nexus did not return the order {$id}.");
        }

        $text = fn (string $field): ?string => is_string($order[$field] ?? null) ? $order[$field] : null;
        $problem = $text('errorCode');
        $status = match ($order['status']) {
            'completed' => self::COMPLETED,
            'failed' => $problem === self::UNCLEAR_CODE ? self::UNCLEAR : self::FAILED,
            default => self::PENDING,
        };

        return [
            'status' => $status,
            'code' => $status === self::COMPLETED ? $this->codeOf($order) : null,
            'cost_usd' => is_numeric($order['totalPrice'] ?? null) ? (string) $order['totalPrice'] : null,
            'problem' => $problem,
            'product_id' => $text('product'),
            'external_id' => $text('externalId'),
        ];
    }

    /**
     * The order that Nexus has for our own number. The documentation names this question only once and without an example, so it takes
     * one order and also a list of them. Everything else is no answer.
     *
     * @return array{id: string, product: string}|null null when Nexus has none
     *
     * @throws SupplierException
     */
    public function orderByExternalId(string $externalId): ?array
    {
        try {
            $answer = $this->client->get(self::SUPPLIER, '/api/v3/orders/external/'.rawurlencode($externalId));
        } catch (PermanentSupplierException $e) {
            return str_contains($e->getMessage(), 'status 404') ? null : throw $e;
        }

        $orders = array_is_list($answer) ? $answer : [$answer];

        foreach ($orders as $order) {
            if (! is_array($order) || ! is_int($order['id'] ?? null) || ! is_string($order['product'] ?? null)
                || ! is_string($order['status'] ?? null) || ($order['externalId'] ?? $externalId) !== $externalId) {
                throw new SupplierException("UNKNOWN: Nexus did not return the order with our number {$externalId}.");
            }
        }

        // The newest that has not failed, or else the newest.
        $order = collect($orders)->sortByDesc(fn (array $order): array => [$order['status'] !== 'failed', $order['id']])->first();

        return $order === null ? null : ['id' => (string) $order['id'], 'product' => $order['product']];
    }

    /**
     * Our money at Nexus, in USD.
     *
     * @param  bool  $isFresh  asks Nexus also when the last answer is only seconds old
     *
     * @throws SupplierException
     */
    public function balance(bool $isFresh = false): float
    {
        if ($isFresh) {
            Cache::forget('gamecore.balance');
        }

        return (float) Cache::remember('gamecore.balance', self::BALANCE_CACHE_SECONDS, function (): float {
            $balance = $this->client->get(self::SUPPLIER, '/api/v2/shops/my/balance')['balance'] ?? null;

            return is_numeric($balance) ? (float) $balance : throw new SupplierException('UNKNOWN: Nexus did not return a balance.');
        });
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function codeOf(array $order): ?string
    {
        $keys = is_array($order['cdKeys'] ?? null) ? array_values($order['cdKeys']) : [];

        // A top-up has none.
        if ($keys === []) {
            return null;
        }

        $code = count($keys) === 1 && is_array($keys[0]) && is_string($keys[0]['code'] ?? null) ? trim($keys[0]['code']) : '';

        if ($code === '') {
            // Never the answer itself, because it has the code.
            Log::error('gamecore.code.unreadable', ['gamecore_order' => $order['id'], 'keys' => count($keys)]);
        }

        return $code === '' ? null : $code;
    }
}
