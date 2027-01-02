<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\MappingState;
use App\Enums\StockStatus;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Inventory\SupplierMappingService;
use App\Services\Suppliers\GameCoreCatalog;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * The Nexus Shop API, which our code calls GameCore, with the answers of https://nexus.amadeustech.dev/docs/api (version 1.12.3, read
 * 2 January 2027) and the products of the real account (read 3 January 2027). No test may reach the real one: an order spends real money.
 * The address is a sandbox, because the tests pay with invented money.
 */
trait FakesGameCore
{
    use RunsLiveCode;

    private const string GAMECORE_URL = 'https://nexus-sandbox.test';

    private const string GAMECORE_LIVE_URL = 'https://nexus.test';

    private const string GAMECORE_TOKEN = '170:test-shop-token';

    /**
     * The number of the order at Nexus.
     */
    private const string GAMECORE_ORDER = '42';

    private const string GAMECORE_ORDERS_PATH = '/api/v3/orders';

    /**
     * Robux by username are only sold through the old version. An order can be read through both.
     */
    private const string GAMECORE_TOP_UPS_PATH = '/api/v1/orders';

    private const string GAMECORE_TOP_UP = 'roblox:robux-username:400';

    private const string GAMECORE_CARD = 'roblox:robux-code:800';

    /**
     * @param  array<string, mixed>  $settings  changes of services.gamecore
     */
    private function useGameCore(array $settings = []): void
    {
        config(['services.gamecore' => ['enabled' => true, 'base_url' => self::GAMECORE_URL, 'api_key' => self::GAMECORE_TOKEN, ...$settings]]);
    }

    /**
     * @param  array<string, PromiseInterface|ResponseSequence|callable>  $answers  by path, or by category for the two lists, instead of
     *                                                                              the usual ones. Both versions answer a new order like
     *                                                                              GAMECORE_ORDERS_PATH
     */
    private function fakeGameCore(array $answers = []): void
    {
        $answers = [
            ...array_map(Factory::response(...), self::gameCoreLists()),
            ...collect(self::gameCoreLists())->collapse()->mapWithKeys(fn (array $product): array => [
                self::gameCoreApi($product['id'])."/products/{$product['id']}" => Factory::response($product),
            ])->all(),
            self::GAMECORE_ORDERS_PATH => Factory::response(self::gameCoreOrder('pending'), 201),
            self::GAMECORE_ORDERS_PATH.'/'.self::GAMECORE_ORDER => Factory::response(self::gameCoreOrder()),
            self::GAMECORE_ORDERS_PATH.'/external/*' => Factory::response(['error' => 'Order not found'], 404),
            '/api/v2/shops/my/balance' => Factory::response(['balance' => 50]),
            ...$answers,
        ];
        $answers[self::GAMECORE_TOP_UPS_PATH] = $answers[self::GAMECORE_ORDERS_PATH];

        foreach ($answers as $path => $answer) {
            // The address has the colon of a category as %3A.
            $path = str_starts_with($path, '/') ? $path : self::gameCoreApi($path).'/products?*categoryId='.str_replace(':', '*', $path).'*';
            Http::fake([config('services.gamecore.base_url').$path => $answer]);
        }
    }

    /**
     * @param  string  $id  of a product or of a category
     */
    private static function gameCoreApi(string $id): string
    {
        return str_starts_with($id, 'roblox:robux-username') ? '/api/v1' : '/api/v3';
    }

    /**
     * @return array<string, list<array<string, mixed>>> by category
     */
    private static function gameCoreLists(): array
    {
        $field = self::gameCoreProduct()['deliveryData'][0];

        return [
            'roblox:robux-username' => [
                self::gameCoreProduct(),
                self::gameCoreProduct(['id' => 'roblox:robux-username:80', 'name' => '80 Robux', 'price' => 0.67]),
                // This one cannot be sold, because we have no password to send.
                self::gameCoreProduct(['id' => 'roblox:robux-username:600', 'name' => '600 Robux', 'price' => 4.97, 'deliveryData' => [
                    $field, [...$field, 'type' => 'secret', 'id' => 'password', 'label' => 'Password'],
                ]]),
            ],
            'roblox:robux-code' => [
                self::gameCoreCard(),
                self::gameCoreCard(['id' => 'roblox:robux-code:2000', 'name' => '2000 Robux', 'price' => 20.48, 'metadata' => ['region' => [
                    'regions' => ['NA'], 'countries' => ['US'], 'excludedCountries' => [], 'global' => false,
                ]]]),
            ],
        ];
    }

    /**
     * Robux by username.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function gameCoreProduct(array $changes = []): array
    {
        return [
            'id' => self::GAMECORE_TOP_UP,
            'name' => '400 Robux',
            'icon' => null,
            'price' => 3.31,
            'deliveryData' => [['id' => 'playerId', 'label' => 'Roblox username', 'required' => true, 'type' => 'text']],
            'type' => 'topup',
            'platform' => null,
            'haveInstruction' => false,
            'amountType' => ['type' => 'one'],
            'status' => 'available',
            'metadata' => null,
            ...$changes,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function gameCoreCard(array $changes = []): array
    {
        return self::gameCoreProduct([
            'id' => self::GAMECORE_CARD,
            'name' => '800 Robux',
            'price' => 9.97,
            'type' => 'gift_card',
            'deliveryData' => [],
            'metadata' => ['region' => ['regions' => [], 'countries' => [], 'excludedCountries' => [], 'global' => true]],
            ...$changes,
        ]);
    }

    /**
     * The 29 products that the owner saw in the account at Nexus (shop 170), by ID.
     *
     * @return array<string, array{string, string, int}> the ID, the SKU of our package and the Robux
     */
    public static function gameCoreIds(): array
    {
        $ids = [];

        foreach ([80, 100, 200, 300, 400, 500, 600, 700, 800, 900, 1000, 1500, 2000, 2500, 3000, 3500, 4000, 4500] as $robux) {
            $ids["roblox:robux-username:{$robux}"] = ["roblox:robux-username:{$robux}", "robux_viaid:{$robux}", $robux];
        }
        foreach ([50, 100, 300, 500, 800, 2000, 2500, 4500, 5250, 10000, 11000] as $robux) {
            $ids["roblox:robux-code:{$robux}"] = ["roblox:robux-code:{$robux}", "RBX-PIN-{$robux} Robux", $robux];
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function gameCoreOrder(string $status = 'completed', array $changes = []): array
    {
        return [
            'id' => (int) self::GAMECORE_ORDER,
            'product' => self::GAMECORE_TOP_UP,
            'externalId' => null,
            'amount' => 1,
            'requestedQuantity' => null,
            'deliveredQuantity' => null,
            'split' => null,
            'totalPrice' => 3.31,
            'status' => $status,
            'deliveryData' => ['playerId' => 'Builder_KH'],
            'cdKeys' => null,
            'accounts' => null,
            'createdAt' => '2027-01-02T10:00:00.114Z',
            'updatedAt' => '2027-01-02T10:00:17.432Z',
            ...$changes,
        ];
    }

    /**
     * The answer to the search for an order by our own number, which is the end of the address.
     *
     * @param  array<string, mixed>  ...$orders  changes of the orders that Nexus has for it
     */
    private static function gameCoreFound(bool $isList, array ...$orders): Closure
    {
        return function (Request $request) use ($isList, $orders): PromiseInterface {
            $found = array_map(fn (array $changes): array => self::gameCoreOrder(changes: ['externalId' => basename($request->url()), ...$changes]), $orders);

            return Factory::response($isList ? $found : $found[0]);
        };
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private static function gameCoreError(string $code, int $status, array $extra = []): PromiseInterface
    {
        return Factory::response(['errorCode' => $code, 'errorMessage' => 'A fixed sentence', ...$extra], $status);
    }

    /**
     * Load the catalog, link the package and start its product, like an admin does it. Needs fakeGameCore().
     */
    private function startAtGameCore(Package $package, string $productId): SupplierProduct
    {
        $this->app->make(GameCoreCatalog::class)->sync();
        $package->update(['backup_sku' => "gamecore:{$productId}"]);
        $this->app->make(SupplierMappingService::class)->syncPackage($package);
        $package->supplierMappings()->whereRelation('supplier', 'code', 'gamecore')->sole()->update(['state' => MappingState::Verified]);
        $product = SupplierProduct::where('product_code', $productId)->sole();
        $product->update(['is_paused' => false]);

        return $product;
    }

    /**
     * @return list<Request> what we have asked Nexus to buy, each through the version that sells it
     */
    private function gameCoreOrders(): array
    {
        $orders = array_values(array_filter(
            [...$this->requestsTo(self::GAMECORE_ORDERS_PATH), ...$this->requestsTo(self::GAMECORE_TOP_UPS_PATH)],
            fn (Request $request): bool => $request->method() === 'POST',
        ));

        foreach ($orders as $order) {
            $this->assertStringEndsWith(self::gameCoreApi($order['product']).'/orders', $order->url());
        }

        return $orders;
    }

    /**
     * @return list<string> the paths of all requests to Nexus about orders, in the order in which they were sent
     */
    private function gameCoreOrderPaths(): array
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), self::GAMECORE_ORDERS_PATH))
            ->map(fn (array $pair): string => $pair[0]->method().' '.substr((string) strtok($pair[0]->url(), '?'), strlen((string) config('services.gamecore.base_url').self::GAMECORE_ORDERS_PATH)))
            ->values()
            ->all();
    }

    /**
     * The pool of Instant Transfer that the last stock check has found.
     *
     * @param  array<string, mixed>  $changes
     */
    private function setLimbloxPool(int $robux, array $changes = []): void
    {
        SupplierProduct::where('product_code', 'instant_transfer')->update([
            'stock_status' => $robux === 0 ? StockStatus::OutOfStock : StockStatus::InStock,
            'quantity' => $robux,
            'max_per_order' => $robux,
            'observed_at' => now(),
            ...$changes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendGameCoreWebhook(?array $payload = null, ?string $signature = null): TestResponse
    {
        $body = json_encode($payload ?? ['type' => 'statusChange', 'order' => self::gameCoreOrder()], JSON_THROW_ON_ERROR);

        return $this->postGameCoreWebhook($body, $signature ?? hash_hmac('sha256', $body, self::GAMECORE_TOKEN));
    }

    private function postGameCoreWebhook(string $body, ?string $signature): TestResponse
    {
        return $this->call('POST', '/api/webhooks/gamecore', server: $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            ...($signature === null ? [] : ['Sign' => $signature]),
        ]), content: $body);
    }
}
