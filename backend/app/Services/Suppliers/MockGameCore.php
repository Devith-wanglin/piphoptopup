<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Nexus in mock mode. It answers our requests with the JSON of the documentation, so everything around it runs like with the real
 * one: the catalog, the prices, the repeated orders and the gift card codes. Nothing leaves the computer.
 */
class MockGameCore
{
    private const string URL = 'https://gamecore.mock';

    private const int KEEP_SECONDS = 86400;

    private const float BALANCE = 50;

    /**
     * The amounts that the owner has seen in the account on 2 January 2027.
     */
    private const array AMOUNTS = [
        GameCoreCatalog::TOP_UP => [80, 100, 200, 300, 400, 500, 600, 700, 800, 900, 1000, 1500, 2000, 2500, 3000, 3500, 4000, 4500],
        GameCoreCatalog::CARD => [50, 100, 300, 500, 800, 2000, 2500, 4500, 5250, 10000, 11000],
    ];

    /**
     * Invented prices for one Robux, in USD.
     */
    private const array RATES = [GameCoreCatalog::TOP_UP => 0.00827, GameCoreCatalog::CARD => 0.0124];

    /**
     * Replaces the settings too, so that a real token in .env is never used here.
     */
    public static function install(): void
    {
        config(['services.gamecore' => ['enabled' => true, 'base_url' => self::URL, 'api_key' => '1:mock']]);
        Http::fake([self::URL.'/*' => self::answer(...)]);
    }

    private static function answer(Request $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $request->method() === 'POST' && $path === GameCoreCatalog::apiOf((string) $request['product']).'/orders' => self::order($request),
            str_starts_with($path, '/api/v3/orders/external/') => self::found(
                Cache::get('mock.gamecore.order.'.Cache::get('mock.gamecore.number.'.rawurldecode(basename($path)))),
            ),
            str_starts_with($path, '/api/v3/orders/') => self::found(Cache::get('mock.gamecore.order.'.basename($path))),
            str_ends_with($path, '/products') => Http::response(array_values(array_filter(
                self::products(),
                fn (array $product): bool => $path === GameCoreCatalog::apiOf($product['id']).'/products' && str_starts_with($product['id'], $request['categoryId'].':'),
            ))),
            $path === GameCoreCatalog::apiOf(basename($path)).'/products/'.basename($path) => self::found(self::product(basename($path))),
            $path === '/api/v2/shops/my/balance' => Http::response(['balance' => self::BALANCE]),
            default => self::found(null),
        };
    }

    private static function order(Request $request): PromiseInterface
    {
        $product = self::product((string) $request['product']);

        if ($product === null) {
            return self::refused('PRODUCT_NOT_FOUND', 'Product not found', 400);
        }
        if (isset($request['maxTotalPrice']) && $product['price'] > $request['maxTotalPrice']) {
            return self::refused('PRICE_CHANGED', 'The price is above maxTotalPrice', 409);
        }

        // The same number gets the same order, and no second one.
        $id = (int) Cache::remember("mock.gamecore.number.{$request['externalId']}", self::KEEP_SECONDS, fn (): int => random_int(1, 2_000_000_000));
        Cache::add("mock.gamecore.order.{$id}", [
            'id' => $id,
            'product' => $product['id'],
            'externalId' => $request['externalId'],
            'amount' => 1,
            'split' => null,
            'totalPrice' => $product['price'],
            'status' => 'completed',
            'deliveryData' => $request['deliveryData'],
            'cdKeys' => $product['type'] === 'gift_card' ? [['code' => 'TEST-'.strtoupper(Str::random(4).'-'.Str::random(4))]] : null,
            'accounts' => null,
            'createdAt' => now()->toIso8601ZuluString('millisecond'),
            'updatedAt' => now()->toIso8601ZuluString('millisecond'),
        ], self::KEEP_SECONDS);

        return Http::response(Cache::get("mock.gamecore.order.{$id}"), 201);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function product(string $id): ?array
    {
        return array_find(self::products(), fn (array $product): bool => $product['id'] === $id);
    }

    /**
     * All of them, and one of each category that this app cannot sell.
     *
     * @return list<array<string, mixed>>
     */
    private static function products(): array
    {
        $username = ['type' => 'text', 'id' => 'playerId', 'label' => 'Roblox username', 'required' => true];
        $password = ['type' => 'secret', 'id' => 'password', 'label' => 'Password', 'required' => true];
        $products = [
            self::describe(GameCoreCatalog::TOP_UP, '5000', '5000 Robux', 41.35, [$username, $password]),
            self::describe(GameCoreCatalog::CARD, 'premium', 'Roblox Premium', 5.24, []),
        ];

        foreach (self::AMOUNTS as $kind => $amounts) {
            foreach ($amounts as $amount) {
                $products[] = self::describe(
                    $kind, (string) $amount, "{$amount} Robux", round($amount * self::RATES[$kind], 2), $kind === GameCoreCatalog::TOP_UP ? [$username] : [],
                );
            }
        }

        return $products;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private static function describe(string $kind, string $suffix, string $name, float $price, array $fields): array
    {
        return [
            'id' => GameCoreCatalog::CATEGORIES[$kind].':'.$suffix,
            'name' => $name,
            'icon' => null,
            'price' => $price,
            'deliveryData' => $fields,
            'type' => $kind === GameCoreCatalog::CARD ? 'gift_card' : 'topup',
            'platform' => $kind === GameCoreCatalog::CARD ? 'other' : null,
            'haveInstruction' => false,
            'amountType' => ['type' => 'one'],
            'status' => 'available',
            'metadata' => ['region' => ['regions' => [], 'countries' => [], 'excludedCountries' => [], 'global' => true]],
        ];
    }

    private static function found(?array $data): PromiseInterface
    {
        return $data === null ? Http::response(['error' => 'Not found'], 404) : Http::response($data);
    }

    private static function refused(string $code, string $message, int $status): PromiseInterface
    {
        return Http::response(['errorCode' => $code, 'errorMessage' => $message], $status);
    }
}
