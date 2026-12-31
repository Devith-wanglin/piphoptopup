<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * GameCore in mock mode. It answers our requests with the JSON of the documentation, so everything around it runs like with the real
 * one: the catalog, the prices, the idempotency key and the gift card codes. Nothing leaves the computer.
 */
class MockGameCore
{
    private const string URL = 'https://gamecore.mock';

    private const int KEEP_SECONDS = 86400;

    /**
     * Two kinds of a real catalog: Robux by username, and codes. The last three cannot be sold by this app.
     */
    private const array PRODUCTS = [
        [80, '80 Robux', 'id_only', 0.67], [200, '200 Robux', 'id_only', 1.66], [400, '400 Robux', 'id_only', 3.31],
        [800, '800 Robux', 'id_only', 6.62], [1000, '1000 Robux', 'id_only', 8.27], [2000, '2000 Robux', 'id_only', 16.53],
        [4500, '4500 Robux', 'id_only', 37.18],
        [10100, '100 Robux', 'gift_card', 1.32], [10400, '400 Robux', 'gift_card', 5.09], [10800, '800 Robux', 'gift_card', 9.97],
        [11000, '1000 Robux', 'gift_card', 12.34], [20010, '10 USD', 'gift_card', 10.29], [20030, '30 AUD', 'gift_card', 20.48],
        [30400, '400 Robux (Login)', 'login_required', 3.05], [30500, '500 Robux', 'service', 4.12], [30600, 'Premium', 'gift_card', 5.24],
    ];

    /**
     * Replaces the settings too, so that a real key in .env is never used here.
     */
    public static function install(): void
    {
        config(['services.gamecore' => ['enabled' => true, 'base_url' => self::URL, 'api_key' => 'gc_test_mock', 'webhook_secret' => 'mock']]);
        Http::fake([self::URL.'/*' => self::answer(...)]);
    }

    private static function answer(Request $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $request->method() === 'POST' && $path === '/b2b/orders' => self::order($request),
            str_starts_with($path, '/b2b/orders/') => self::found(Cache::get('mock.gamecore.order.'.basename($path)), 'Order not found'),
            $path === '/b2b/catalog/games/roblox/products' => self::found(array_map(self::product(...), self::PRODUCTS), ''),
            str_starts_with($path, '/b2b/catalog/products/') => self::found(self::productById((int) basename($path)), 'Product not found'),
            default => self::refused('Not found', 404),
        };
    }

    private static function order(Request $request): PromiseInterface
    {
        $key = $request->header('X-Idempotency-Key')[0] ?? '';
        $item = $request['items'][0] ?? [];
        $product = self::productById((int) ($item['productId'] ?? 0));

        if ($key === '') {
            return self::refused('X-Idempotency-Key header is required', 400);
        }
        if ($product === null) {
            return self::refused('Product not found or unavailable', 400);
        }

        // The same key gets the same order, and no second one.
        $code = Cache::remember("mock.gamecore.key.{$key}", self::KEEP_SECONDS, fn (): string => 'mock-'.strtoupper(Str::random(6)));
        $isCard = $product['deliveryType'] === 'gift_card';
        Cache::add("mock.gamecore.order.{$code}", [
            'code' => $code,
            'externalOrderId' => $request['externalOrderId'] ?? null,
            'gameId' => 'roblox',
            'gameName' => 'Roblox',
            'status' => 'completed',
            'totalAmount' => $product['wholesalePrice'],
            'currency' => 'USD',
            'createdAt' => now()->toIso8601ZuluString('millisecond'),
            'completedAt' => now()->toIso8601ZuluString('millisecond'),
            'items' => [[
                'id' => 1,
                'productId' => $product['id'],
                'productName' => $product['name'],
                'amount' => 1,
                'price' => $product['wholesalePrice'],
                'status' => 'completed',
                'cdKeys' => $isCard ? [['code' => 'TEST-'.strtoupper(Str::random(4).'-'.Str::random(4))]] : [],
                'errorCode' => null,
                'errorMessage' => null,
                'completedAt' => now()->toIso8601ZuluString('millisecond'),
            ]],
        ], self::KEEP_SECONDS);

        return Http::response(['success' => true, 'isTest' => true, 'data' => [
            'paymentCode' => 'P-MOCK',
            'totalAmount' => $product['wholesalePrice'],
            'currency' => 'USD',
            'orders' => [['code' => $code, 'gameId' => 'roblox', 'gameName' => 'Roblox', 'total' => $product['wholesalePrice'], 'itemCount' => 1]],
        ]]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function productById(int $id): ?array
    {
        $product = array_find(self::PRODUCTS, fn (array $product): bool => $product[0] === $id);

        return $product === null ? null : self::product($product);
    }

    /**
     * @param  array{int, string, string, float}  $product
     * @return array<string, mixed>
     */
    private static function product(array $product): array
    {
        [$id, $name, $type, $price] = $product;

        return [
            'id' => $id,
            'name' => $name,
            'nameLocale' => 'en',
            'slug' => Str::slug($name),
            'icon' => null,
            'wholesalePrice' => $price,
            'currency' => 'USD',
            'deliveryType' => $type,
            'region' => 'global',
            'regions' => [['key' => 'global', 'country' => null]],
            'server' => null,
            'platform' => null,
            'amountType' => ['type' => 'fixed', 'value' => (int) $name],
            'inStock' => true,
            'deliveryDataSchema' => match ($type) {
                'id_only' => [['id' => 'username', 'type' => 'text', 'label' => 'Roblox username', 'required' => true]],
                'login_required' => [
                    ['id' => 'login', 'type' => 'text', 'label' => 'Login', 'required' => true],
                    ['id' => 'password', 'type' => 'password', 'label' => 'Password', 'required' => true],
                ],
                default => [],
            },
        ];
    }

    private static function found(?array $data, string $error): PromiseInterface
    {
        return $data === null ? self::refused($error, 404) : Http::response(['success' => true, 'data' => $data]);
    }

    private static function refused(string $error, int $status): PromiseInterface
    {
        return Http::response(['success' => false, 'error' => $error], $status);
    }
}
