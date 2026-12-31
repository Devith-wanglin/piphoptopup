<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\MappingState;
use App\Enums\StockStatus;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Inventory\SupplierMappingService;
use App\Services\Suppliers\GameCoreCatalog;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * GameCore with the answers of https://gamecore-api.tech/en/docs (read 31 December 2026). No test may reach the real one: an order
 * spends real money.
 */
trait FakesGameCore
{
    private const string GAMECORE_URL = 'https://gamecore.test';

    private const string GAMECORE_TEST_KEY = 'gc_test_0000';

    private const string GAMECORE_SECRET = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';

    private const string GAMECORE_ORDER = 'ash-XY7K3M';

    /**
     * @param  array<string, mixed>  $settings  changes of services.gamecore
     */
    private function useGameCore(array $settings = []): void
    {
        config(['services.gamecore' => [
            'enabled' => true,
            'base_url' => self::GAMECORE_URL,
            'api_key' => self::GAMECORE_TEST_KEY,
            'webhook_secret' => self::GAMECORE_SECRET,
            ...$settings,
        ]]);
    }

    /**
     * @param  array<string, PromiseInterface|ResponseSequence|callable>  $answers  by path, instead of the usual ones
     */
    private function fakeGameCore(array $answers = []): void
    {
        $answers = [
            '/b2b/catalog/games/roblox/products' => self::gameCoreAnswer(self::gameCoreProducts()),
            ...collect(self::gameCoreProducts())->mapWithKeys(fn (array $product): array => [
                "/b2b/catalog/products/{$product['id']}" => self::gameCoreAnswer($product),
            ])->all(),
            '/b2b/orders' => self::gameCoreAccepted(),
            '/b2b/orders/'.self::GAMECORE_ORDER => self::gameCoreAnswer(self::gameCoreOrder()),
            ...$answers,
        ];

        // The questions about the catalog have a query string.
        foreach ($answers as $path => $answer) {
            Http::fake([self::GAMECORE_URL.$path.(str_contains($path, 'catalog') ? '?*' : '') => $answer]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function gameCoreProducts(): array
    {
        return [
            self::gameCoreProduct(['id' => 170465685, 'name' => '400 Robux', 'wholesalePrice' => 3.31]),
            self::gameCoreProduct(['id' => 170465681, 'name' => '80 Robux', 'wholesalePrice' => 0.67]),
            self::gameCoreCard(['id' => 170452999, 'name' => '800 Robux', 'wholesalePrice' => 9.97]),
            self::gameCoreCard(['id' => 170452955, 'name' => '30 AUD', 'wholesalePrice' => 20.48, 'regions' => [['key' => 'australia', 'country' => 'AU']]]),
            self::gameCoreCard(['id' => 170452111, 'name' => '10 USD', 'wholesalePrice' => 10.29]),
            self::gameCoreProduct(['id' => 89698834, 'name' => '400 Robux (Login)', 'deliveryType' => 'login_required', 'deliveryDataSchema' => [
                ['id' => 'login', 'type' => 'text', 'label' => 'Login', 'required' => true],
                ['id' => 'password', 'type' => 'password', 'label' => 'Password', 'required' => true],
            ]]),
        ];
    }

    /**
     * Robux by username, in the form of the example "PUBG Mobile 660 UC".
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function gameCoreProduct(array $changes = []): array
    {
        return [
            'id' => 170465685,
            'name' => '400 Robux',
            'nameLocale' => 'en',
            'slug' => '400-robux',
            'icon' => null,
            'wholesalePrice' => 3.31,
            'currency' => 'USD',
            'deliveryType' => 'id_only',
            'region' => 'global',
            'regions' => [['key' => 'global', 'country' => null]],
            'server' => null,
            'platform' => null,
            'amountType' => ['type' => 'fixed', 'value' => 400],
            'inStock' => true,
            'deliveryDataSchema' => [['id' => 'username', 'type' => 'text', 'label' => 'Имя пользователя', 'required' => true]],
            ...$changes,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function gameCoreCard(array $changes = []): array
    {
        return self::gameCoreProduct(['deliveryType' => 'gift_card', 'deliveryDataSchema' => [], ...$changes]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $item  changes of its only item
     * @return array<string, mixed>
     */
    private static function gameCoreOrder(string $status = 'completed', array $changes = [], array $item = []): array
    {
        return [
            'code' => self::GAMECORE_ORDER,
            'externalOrderId' => 'TKH-20250101-0001',
            'gameId' => 'roblox',
            'gameName' => 'Roblox',
            'status' => $status,
            'totalAmount' => 3.31,
            'currency' => 'USD',
            'createdAt' => '2026-12-31T10:00:00.114Z',
            'completedAt' => $status === 'processing' ? null : '2026-12-31T10:00:17.432Z',
            'items' => [[
                'id' => 991204,
                'productId' => 170465685,
                'productName' => '400 Robux',
                'amount' => 1,
                'price' => 3.31,
                'status' => $status === 'processing' ? 'pending' : $status,
                'cdKeys' => [],
                'errorCode' => null,
                'errorMessage' => null,
                'completedAt' => null,
                ...$item,
            ]],
            ...$changes,
        ];
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function gameCoreAnswer(array $data): PromiseInterface
    {
        return Factory::response(['success' => true, 'data' => $data]);
    }

    private static function gameCoreAccepted(float $total = 3.31): PromiseInterface
    {
        return self::gameCoreAnswer([
            'paymentCode' => 'P-AB12CD',
            'totalAmount' => $total,
            'currency' => 'USD',
            'orders' => [['code' => self::GAMECORE_ORDER, 'gameId' => 'roblox', 'gameName' => 'Roblox', 'total' => $total, 'itemCount' => 1]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private static function gameCoreError(string $error, int $status, array $extra = []): PromiseInterface
    {
        return Factory::response(['success' => false, 'error' => $error, ...$extra], $status);
    }

    /**
     * Load the catalog, link the package and start its product, like an admin does it. Needs fakeGameCore().
     */
    private function startAtGameCore(Package $package, int $productId, string $balance = '50.00'): SupplierProduct
    {
        $this->app->make(GameCoreCatalog::class)->sync();
        Supplier::where('code', 'gamecore')->update(['balance_usd' => $balance]);
        $package->update(['backup_sku' => "gamecore:{$productId}"]);
        $this->app->make(SupplierMappingService::class)->syncPackage($package);
        $package->supplierMappings()->whereRelation('supplier', 'code', 'gamecore')->sole()->update(['state' => MappingState::Verified]);
        $product = SupplierProduct::where('product_code', "roblox:{$productId}")->sole();
        $product->update(['is_paused' => false]);

        return $product;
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
     * @param  array<string, mixed>  $data
     */
    private function sendGameCoreWebhook(array $data = [], string $event = 'order.completed', ?string $signature = null, ?int $timestamp = null): TestResponse
    {
        $body = json_encode([
            'event_id' => '7f3c1a9e-2b44-4d1a-9d4e-1c0f9a2b3c4d',
            'event_type' => $event,
            'occurred_at' => '2026-12-31T10:00:17.432Z',
            'data' => ['orderCode' => self::GAMECORE_ORDER, 'externalOrderId' => 'TKH-20250101-0001', ...$data],
        ], JSON_THROW_ON_ERROR);
        $timestamp ??= now()->timestamp;
        $signature ??= 'sha256='.hash_hmac('sha256', "{$timestamp}.{$body}", self::GAMECORE_SECRET);

        return $this->call('POST', '/api/webhooks/gamecore', server: $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $signature,
            'X-Webhook-Event' => $event,
        ]), content: $body);
    }
}
