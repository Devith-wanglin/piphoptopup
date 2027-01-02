<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Jobs\CheckSupplierBalanceJob;
use App\Jobs\NotifyAdminJob;
use App\Jobs\SendOrderTelegramNotificationJob;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Limblox with the answers of https://limblox.com/api (OpenAPI 1.0, read 27 December 2026). No test may reach the real
 * one: every order spends real money from the balance.
 */
trait FakesLimblox
{
    use RunsLiveCode;

    private const string LIMBLOX_URL = 'https://limblox.test/api/v1';

    private const string LIMBLOX_KEY = 'sk_test_limblox_key';

    private const string LIMBLOX_SANDBOX_KEY = 'lmbx_test_limblox_key';

    private const string LIMBLOX_WEBHOOK_SECRET = 'whsec_test_limblox';

    private const string LIMBLOX_ORDER_ID = 'k5j9h3g7f1d4s8a2p6o0i4uy';

    private const string LIMBLOX_REFERENCE = 'K5J9H3G7';

    /**
     * Switches Robux Send to Limblox. Mobile Legends and Free Fire keep the supplier of the global setting.
     *
     * @param  array<string, mixed>  $settings  changes of services.limblox
     */
    private function useLimblox(array $settings = []): void
    {
        config([
            'services.roblox.supplier_driver' => 'limblox',
            'services.roblox.lookup_driver' => 'roblox',
            'services.limblox' => [
                'base_url' => self::LIMBLOX_URL,
                'api_key' => self::LIMBLOX_KEY,
                'webhook_secret' => self::LIMBLOX_WEBHOOK_SECRET,
                ...$settings,
            ],
        ]);
        Bus::fake([NotifyAdminJob::class, SendOrderTelegramNotificationJob::class, CheckSupplierBalanceJob::class]);
    }

    /**
     * @param  array<string, PromiseInterface|ResponseSequence|callable>  $answers  by path, instead of the usual ones
     */
    private function fakeLimblox(array $answers = []): void
    {
        $wildcard = $answers['/orders/*'] ?? Http::response($this->limbloxOrder('completed'));
        unset($answers['/orders/*']);

        // The wildcard comes last, so that a test can answer one order ID in its own way.
        $answers = [
            '/balance' => Http::response($this->limbloxBalance()),
            '/instant/quote' => Http::response($this->limbloxQuote()),
            '/instant/stock' => Http::response($this->limbloxStock()),
            '/stock' => Http::response($this->limbloxGroupStock()),
            '/quote' => Http::response($this->limbloxGroupQuote()),
            '/gamepass/quote' => fn (Request $request): PromiseInterface => Http::response($this->limbloxGamepassQuote((int) $request['robux'])),
            '/recipients/*' => Http::response($this->limbloxGroups()),
            '/orders/smart' => $this->limbloxAccepted(),
            ...$answers,
            '/orders/*' => $wildcard,
        ];

        foreach ($answers as $path => $answer) {
            // The quote carries a query string, so every path ends with a wildcard.
            Http::fake([self::LIMBLOX_URL.$path.(str_ends_with($path, '*') ? '' : '*') => $answer]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendLimbloxWebhook(
        array $payload,
        ?string $signature = null,
        ?int $timestamp = null,
        string $id = 'msg_test_1',
        string $event = 'order.completed',
    ): TestResponse {
        $body = json_encode(['event' => $event, ...$payload], JSON_THROW_ON_ERROR);
        $timestamp ??= now()->timestamp;

        return $this->call('POST', '/api/webhooks/limblox', server: $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            ...array_filter([
                'webhook-id' => $id,
                'webhook-timestamp' => (string) $timestamp,
                'webhook-signature' => $signature ?? $this->limbloxSignature($body, $id, $timestamp),
            ]),
        ]), content: $body);
    }

    private function limbloxSignature(
        string $body,
        string $id = 'msg_test_1',
        ?int $timestamp = null,
        string $secret = self::LIMBLOX_WEBHOOK_SECRET,
    ): string {
        $timestamp ??= now()->timestamp;

        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $secret, true));
    }

    /**
     * @return array<string, string>
     */
    private function limbloxBalance(string $balance = '50.00', string $remaining = '25.00'): array
    {
        return [
            'balanceUsd' => $balance,
            'withdrawableBalanceUsd' => $balance,
            'currency' => 'USD',
            'dailySpendCapUsd' => '100.00',
            'dailySpentUsd' => number_format(100 - (float) $remaining, 2, '.', ''),
            'dailyRemainingUsd' => $remaining,
        ];
    }

    /**
     * The example of the documentation.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function limbloxStock(array $changes = []): array
    {
        return [
            'asOf' => '2026-12-05T18:00:00.000Z',
            'route' => 'instant_transfer',
            'totalAvailableRobux' => 14500,
            'minOrderRobux' => 10,
            'maxSingleOrderRobux' => 5000,
            'lowestRateUsdPer1k' => '5.80',
            'levels' => [
                ['rate' => '5.80', 'availableRobux' => 9000, 'maxSingleOrderRobux' => 5000],
                ['rate' => '6.00', 'availableRobux' => 5500, 'maxSingleOrderRobux' => 3000],
            ],
            ...$changes,
        ];
    }

    /**
     * The real answer of 30 December 2026, when Instant Transfer was sold out.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function limbloxGroupStock(array $changes = []): array
    {
        return [
            'asOf' => '2026-12-30T20:09:01.902Z',
            'route' => 'group_payout',
            'totalAvailableRobux' => 122426,
            'maxSingleOrderRobux' => 50000,
            'lowestRateUsdPer1k' => '6.75',
            'levels' => [
                ['rate' => '6.50', 'availableRobux' => 441, 'maxSingleOrderRobux' => 441, 'smallestMinimumRobux' => 100, 'listingCount' => 1],
                ['rate' => '6.75', 'availableRobux' => 6794, 'maxSingleOrderRobux' => 2372, 'smallestMinimumRobux' => 100, 'listingCount' => 4],
                ['rate' => '7.99', 'availableRobux' => 18700, 'maxSingleOrderRobux' => 18700, 'smallestMinimumRobux' => 1000, 'listingCount' => 1],
                ['rate' => '8.00', 'availableRobux' => 91797, 'maxSingleOrderRobux' => 50000, 'smallestMinimumRobux' => 100, 'listingCount' => 2],
            ],
            ...$changes,
        ];
    }

    /**
     * The real answers of 30 December 2026: a quote that is too large names the largest order.
     *
     * @return array<string, mixed>
     */
    private function limbloxGamepassQuote(int $robux): array
    {
        return $robux > 14206
            ? ['kind' => 'unavailable', 'reason' => 'no_stock', 'maxRobux' => 14206]
            : ['kind' => 'buyable', 'robux' => $robux, 'gamepassPriceRobux' => (int) ceil($robux / 0.7), 'priceUsd' => number_format($robux * 0.00857, 2, '.', '')];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function limbloxGroupQuote(string $kind = 'buyable', array $changes = []): array
    {
        return [...match ($kind) {
            'buyable' => ['kind' => 'buyable', 'audience' => 'eligible', 'priceUsd' => '0.68', 'otherGroups' => 0],
            'not_eligible' => ['kind' => 'not_eligible', 'suggestions' => [], 'joinableGroups' => 9, 'preorder' => null],
            // Without a reason, unlike the other routes.
            'unavailable' => ['kind' => 'unavailable', 'audience' => 'not_eligible', 'largestAmount' => 50000, 'smallestMinimum' => 100],
        }, ...$changes];
    }

    /**
     * An account that is in no group, as Limblox really answered on 30 December 2026.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function limbloxGroups(array $changes = []): array
    {
        $group = fn (string $id, string $name, float $rate, int $robux): array => [
            'groupId' => $id,
            'groupName' => $name,
            'verifiedBadge' => false,
            'availableRobux' => $robux,
            'minimumRobux' => 100,
            'ratePer1kUsd' => $rate,
            'estimatedWaitDays' => 14,
            'joinUrl' => "https://www.roblox.com/communities/{$id}",
        ];

        return [
            'robloxUserId' => '156',
            'checkedAt' => '2026-12-30T21:14:04.821Z',
            'requestedRobux' => 100,
            'eligibleGroups' => [],
            'pendingGroups' => [],
            'recommendedGroupsToJoin' => [
                $group('34241253', '~Style Savvy~', 6.75, 2372),
                $group('33591484', '~Otaku Threads~', 6.75, 1046),
                $group('111', 'Too expensive', 12, 50000),
                $group('222', 'Big Group', 8, 50000),
                $group('333', 'Fourth', 8, 41797),
            ],
            ...$changes,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function limbloxQuote(string $kind = 'buyable', array $changes = []): array
    {
        $quote = match ($kind) {
            'buyable' => [
                'kind' => 'buyable',
                'robux' => 100,
                'priceUsd' => '0.58',
                'minRobux' => 10,
                'maxRobux' => 5000,
                'deliveryEstimate' => [
                    'deliveryMode' => 'instant_seconds',
                    'minSeconds' => 5,
                    'maxSeconds' => 60,
                    'customerSummary' => 'Arrives in seconds',
                    'requiresGroupJoin' => false,
                    'robloxPending' => false,
                ],
            ],
            'not_eligible' => ['kind' => 'not_eligible', 'reason' => 'age_check_required'],
            'unavailable' => ['kind' => 'unavailable', 'reason' => 'no_stock'],
        };

        return [...$quote, ...$changes];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function limbloxOrder(string $status = 'completed', array $changes = []): array
    {
        return [
            'id' => self::LIMBLOX_ORDER_ID,
            'reference' => self::LIMBLOX_REFERENCE,
            'route' => 'instant_transfer',
            'status' => $status,
            'robux' => 100,
            'robloxUserId' => '156',
            'priceUsd' => '0.58',
            'refundState' => 'none',
            'group' => null,
            'eligibleAt' => null,
            'createdAt' => '2026-12-27T10:00:00.000Z',
            'updatedAt' => '2026-12-27T10:00:09.000Z',
            'failureReason' => null,
            'ratePer1k' => 5.8,
            'externalId' => 'TKH-20250101-0001',
            'metadata' => null,
            ...$changes,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function limbloxAccepted(string $status = 'awaiting_payment', array $changes = [], int $code = 201): PromiseInterface
    {
        return Http::response([
            'order' => $this->limbloxOrder($status, $changes),
            'deliveryEstimate' => [
                'deliveryMode' => 'instant_seconds',
                'minSeconds' => 5,
                'maxSeconds' => 60,
                'customerSummary' => 'Arrives in seconds',
                'requiresGroupJoin' => false,
                'robloxPending' => false,
            ],
        ], $code);
    }

    /**
     * An error in the shape of the official error catalogue.
     *
     * @param  array<string, mixed>  $extra
     */
    private function limbloxError(string $tag, int $status, array $extra = []): PromiseInterface
    {
        $errors = [
            'InvalidInput' => ['category' => 'validation', 'code' => 'validation.invalid_input', 'detail' => 'The request input is invalid.', 'retryable' => false],
            'Unauthorized' => ['category' => 'authentication', 'code' => 'auth.unauthorized', 'detail' => 'Missing or invalid API key', 'retryable' => false],
            'InsufficientBalance' => ['category' => 'validation', 'code' => 'validation.invalid_input', 'detail' => 'Top up your Limblox balance before placing this order.', 'retryable' => false],
            'Forbidden' => ['category' => 'authorization', 'code' => 'auth.forbidden', 'detail' => 'You do not have access to perform this action.', 'retryable' => false],
            'InsufficientScope' => ['category' => 'authorization', 'code' => 'auth.forbidden', 'detail' => 'You do not have access to perform this action.', 'retryable' => false, 'requiredScopes' => ['orders.write'], 'missingScopes' => ['orders.write']],
            'RecipientNotFound' => ['category' => 'not_found', 'code' => 'not_found.resource', 'detail' => 'The requested resource was not found.', 'retryable' => false],
            'OrderNotFound' => ['category' => 'not_found', 'code' => 'not_found.resource', 'detail' => 'The requested resource was not found.', 'retryable' => false],
            'ResourceNotFound' => ['category' => 'not_found', 'code' => 'not_found.resource', 'detail' => 'The requested resource was not found.', 'retryable' => false],
            'IdempotencyConflict' => ['category' => 'conflict', 'code' => 'conflict.resource', 'detail' => 'This action conflicts with the current resource state.', 'retryable' => false],
            'PriceAboveMaxRate' => ['category' => 'conflict', 'code' => 'conflict.resource', 'detail' => 'The lowest available rate exceeds maxRatePer1k.', 'retryable' => false, 'bestAvailableRatePer1k' => 8.6, 'route' => 'instant'],
            'NoEligibleRoute' => ['category' => 'conflict', 'code' => 'conflict.resource', 'detail' => 'No allowed route can deliver this amount now. Check the recipient\'s eligibility or change the amount.', 'retryable' => false, 'minimumRobux' => 10, 'maxRobux' => 0],
            'OrderInProgress' => ['category' => 'conflict', 'code' => 'conflict.resource', 'detail' => 'This action conflicts with the current resource state.', 'retryable' => true, 'retryAfterMs' => 10000],
            'ResourceConflict' => ['category' => 'conflict', 'code' => 'conflict.resource', 'detail' => 'This action conflicts with the current resource state.', 'retryable' => false],
            'OrderRefused' => ['category' => 'validation', 'code' => 'validation.invalid_input', 'detail' => 'The request input is invalid.', 'retryable' => false, 'reason' => 'receive_limit_exceeded', 'message' => 'Roblox will not let this account receive more Robux now.'],
            'RateLimited' => ['category' => 'rate_limit', 'code' => 'rate_limit.too_many_requests', 'detail' => 'Too many requests. Please try again shortly.', 'retryable' => true, 'retryAfterMs' => 1000],
            'DatabaseTransactionFailure' => ['category' => 'dependency', 'code' => 'dependency.db_transaction_failure', 'detail' => 'The database transaction did not complete normally. Check the current state before taking further action.', 'retryable' => false],
            'UnexpectedFailure' => ['category' => 'internal', 'code' => 'internal.unexpected', 'detail' => 'The request could not be completed. Please try again.', 'retryable' => true],
            'DatabaseUnavailable' => ['category' => 'dependency', 'code' => 'dependency.db_failure', 'detail' => 'A core dependency failed. Please retry.', 'retryable' => true],
            'ExternalDependencyUnavailable' => ['category' => 'dependency', 'code' => 'dependency.external_failure', 'detail' => 'An external dependency failed. Please retry.', 'retryable' => true],
        ];

        return Http::response(['_tag' => $tag, ...($errors[$tag] ?? []), ...$extra], $status);
    }
}
