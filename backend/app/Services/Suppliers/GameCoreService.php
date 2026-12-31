<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Services\Supplier\SupplierClient;
use Illuminate\Support\Facades\Log;

/**
 * The Product API of GameCore, one method per endpoint that we need. Written after https://gamecore-api.tech/en/docs (read
 * 31 December 2026) and not tried with a real account yet. SupplierClient adds the X-Api-Key header, and never an Origin
 * header: GameCore refuses that with 403.
 *
 * The documentation has no endpoint for our balance, see SupplierBalanceService.
 */
class GameCoreService
{
    public const string SUPPLIER = 'gamecore';

    /**
     * The slug of Roblox in their catalog.
     */
    public const string GAME = 'roblox';

    public const string COMPLETED = 'completed';

    public const string FAILED = 'failed';

    public const string PENDING = 'pending';

    /**
     * The first one also stands for an order of which only a part was delivered. The others are not reachable by the API.
     */
    private const array FAILED_STATUSES = ['failed', 'cancelled', 'refunded'];

    public function __construct(private readonly SupplierClient $client) {}

    /**
     * Whether we may buy something new. Orders that GameCore already has are finished without it.
     */
    public static function isEnabled(): bool
    {
        return (bool) config('services.gamecore.enabled') && filled(config('services.gamecore.api_key'));
    }

    /**
     * Everything of Roblox that our account can order now. A product that is sold out is missing.
     *
     * @return list<array<string, mixed>>
     *
     * @throws SupplierException
     */
    public function products(): array
    {
        // Without the locale, names can be in Russian.
        $products = $this->client->get(self::SUPPLIER, '/b2b/catalog/games/'.self::GAME.'/products', ['locale' => 'en'])['data'] ?? null;

        return is_array($products) && array_is_list($products)
            ? array_values(array_filter($products, is_array(...)))
            : throw new SupplierException('UNKNOWN: gamecore did not return a list of products.');
    }

    /**
     * One product with the price of this moment.
     *
     * @return array<string, mixed>
     *
     * @throws SupplierException
     */
    public function product(int $id): array
    {
        try {
            $product = $this->client->get(self::SUPPLIER, "/b2b/catalog/products/{$id}", ['locale' => 'en'])['data'] ?? null;
        } catch (PermanentSupplierException $e) {
            throw str_contains($e->getMessage(), 'status 404')
                ? new PermanentSupplierException("OUT_OF_STOCK: gamecore does not sell the product {$id} now.", PermanentSupplierException::OUT_OF_STOCK, $e)
                : $e;
        }

        return is_array($product)
            ? $product
            : throw new SupplierException("UNKNOWN: gamecore did not return the product {$id}.");
    }

    /**
     * What became of an order. Each of our orders is one item, and its status counts more than the one of the order. A status that
     * we do not know means that GameCore is still working on it.
     *
     * @return array{status: string, code: string|null, cost_usd: string|null, problem: string|null, product_id: int|null, external_id: string|null}
     *
     * @throws SupplierException
     */
    public function order(string $code): array
    {
        $answer = $this->client->get(self::SUPPLIER, '/b2b/orders/'.rawurlencode($code));
        $order = $answer['data'] ?? null;
        $items = is_array($order) ? $order['items'] ?? null : null;

        if (! is_array($order) || ! is_string($order['status'] ?? null) || ! is_array($items) || count($items) !== 1 || ! is_array($items[0] ?? null)) {
            throw new SupplierException("UNKNOWN: gamecore did not return the order {$code}.");
        }

        self::refuseTestOrder($answer);
        $item = $items[0];
        $status = match (true) {
            ($item['status'] ?? null) === 'completed' => self::COMPLETED,
            in_array($order['status'], self::FAILED_STATUSES, true) => self::FAILED,
            default => self::PENDING,
        };
        $problem = implode(': ', array_filter([$item['errorCode'] ?? null, $item['errorMessage'] ?? null], is_string(...)));

        return [
            'status' => $status,
            'code' => $status === self::COMPLETED ? $this->codeOf($item, $code) : null,
            'cost_usd' => is_numeric($order['totalAmount'] ?? null) ? (string) $order['totalAmount'] : null,
            'problem' => $problem === '' ? null : $problem,
            'product_id' => is_int($item['productId'] ?? null) ? $item['productId'] : null,
            'external_id' => is_string($order['externalOrderId'] ?? null) ? $order['externalOrderId'] : null,
        ];
    }

    /**
     * An account in test mode invents its deliveries. A customer who has paid real money must never get one.
     *
     * @param  array<string, mixed>  $answer
     *
     * @throws PermanentSupplierException
     */
    public static function refuseTestOrder(array $answer): void
    {
        $isTest = ($answer['isTest'] ?? $answer['data']['isTest'] ?? false) === true;

        if ($isTest && config('services.bakong.driver') !== 'mock') {
            throw new PermanentSupplierException('UNKNOWN: gamecore says that this is a test order, so nothing was delivered. Use a live key.');
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function codeOf(array $item, string $order): ?string
    {
        $keys = is_array($item['cdKeys'] ?? null) ? array_values($item['cdKeys']) : [];

        // A top-up has none.
        if ($keys === []) {
            return null;
        }

        $code = count($keys) === 1 && is_array($keys[0]) && is_string($keys[0]['code'] ?? null) ? trim($keys[0]['code']) : '';

        if ($code === '') {
            // Never the answer itself, because it has the code.
            Log::error('gamecore.code.unreadable', ['gamecore_order' => $order, 'keys' => count($keys)]);
        }

        return $code === '' ? null : $code;
    }
}
