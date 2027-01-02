<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\RobuxRoute;
use App\Jobs\CheckSupplierBalanceJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use App\Models\Game;
use App\Models\Package;
use App\Services\Suppliers\TopixCatalog;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Topix with the answers of https://topix.one/topix-api-docs.pdf. No test may reach the real one: it has no test mode.
 */
trait FakesTopix
{
    use RunsLiveCode;

    private const string TOPIX_URL = 'https://api.topix.one';

    private const string TOPIX_SECRET = 'whsec_test';

    /**
     * Needs the seeded games.
     */
    private function useTopix(): void
    {
        config([
            'services.supplier.driver' => 'topix',
            'services.mlbb.lookup_driver' => 'topix',
            'services.freefire.lookup_driver' => 'topix',
            'services.roblox.lookup_driver' => 'topix',
            'services.bakong.driver' => 'mock',
            'services.topix' => [
                'base_url' => self::TOPIX_URL,
                'api_key' => 'test-key',
                'webhook_secret' => self::TOPIX_SECRET,
                'origin' => 'https://shop.example.com',
                'prefix' => 'TOPUKH',
                'allow_mock_payments' => true,
            ],
        ]);
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class, CheckSupplierBalanceJob::class]);
    }

    /**
     * @param  array<string, PromiseInterface|ResponseSequence|callable>  $answers  by path, instead of the usual ones
     */
    private function fakeTopix(array $answers = []): void
    {
        $answers = [
            '/topix_api_balance' => Http::response(['code' => '200', 'balance' => 173.14, 'currency' => 'USD', 'username' => 'shop']),
            '/topix_game_fields' => fn (Request $request): PromiseInterface => Http::response(['code' => '200', 'info' => [
                'fields' => ['mlbb' => ['userid', 'serverid'], 'roblox' => []][$request['game']] ?? ['userid'],
                'notes' => 'Global accounts only',
            ]]),
            '/topix_api_denominations' => Http::response(['55' => 0.80, '100' => 0.90, 'Weekly Elite Pack' => 0.71, '50 Robux' => 0.567]),
            '/checkid' => Http::response(['code' => '200', 'username' => 'ProGamerKH', 'message' => 'User ID is valid']),
            '/topix_reseller_topup_api' => $this->accepted(),
            ...$answers,
        ];

        foreach ($answers as $path => $answer) {
            Http::fake([self::TOPIX_URL.$path => $answer]);
        }
    }

    private function accepted(): PromiseInterface
    {
        return Http::response(['status' => 'success', 'order_id' => 'TPX-1', 'message' => 'Order submitted', 'reference' => 'ignored']);
    }

    /**
     * What Topix answers when it gets the same reference again.
     */
    private function duplicate(): PromiseInterface
    {
        return Http::response(['status' => 'error', 'code' => '409', 'message' => 'Duplicate reference', 'order_id' => 'TPX-1'], 409);
    }

    /**
     * @param  array<string, string>  $extra  a gift card that was delivered has its code in `voucher`
     */
    private function tracked(string $status, string $message = 'Sorry', array $extra = []): PromiseInterface
    {
        return Http::response([
            'order_status' => $status, 'order_id' => 'TPX-1', 'reference' => 'ignored', 'message' => $message, ...$extra,
        ]);
    }

    /**
     * The order that Topix names for a duplicate reference really is ours.
     *
     * @param  array<string, string>  $extra
     */
    private function trackedAsOurs(string $status, array $extra = []): Closure
    {
        return fn (): PromiseInterface => $this->tracked($status, extra: [
            'reference' => Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/topix_reseller_topup_api'))->last()[0]['reference'],
            ...$extra,
        ]);
    }

    private function topixPackage(string $sku = 'mlbb:55', string $price = '0.99'): Package
    {
        $isGiftCard = TopixCatalog::isGiftCard($sku);
        $isRoblox = $isGiftCard || RobuxRoute::ofSku($sku) !== null;
        $slug = $isRoblox ? Game::ROBLOX : array_search(strtok($sku, ':'), TopixCatalog::GAMES, true);

        return Game::where('slug', $slug)->firstOrFail()->packages()->create([
            'name' => "Package {$sku}",
            'primary_sku' => $sku,
            'delivery_type' => $isGiftCard ? Package::GIFT_CARD : Package::TOP_UP,
            'cost_price' => '0.80',
            'sell_price' => $price,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendTopixWebhook(array $payload, ?string $signature = null, string $query = ''): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', "/api/webhooks/topix{$query}", server: $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            ...array_filter(['X-Topix-Signature' => $signature ?? $this->topixSignature($body)]),
        ]), content: $body);
    }

    private function topixSignature(string $body, ?int $timestamp = null, string $secret = self::TOPIX_SECRET): string
    {
        $timestamp ??= now()->timestamp;

        return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
    }
}
