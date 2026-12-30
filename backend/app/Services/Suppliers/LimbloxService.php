<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\RobuxRoute;
use App\Exceptions\SupplierException;
use App\Services\Supplier\SupplierClient;
use Illuminate\Support\Facades\Cache;

/**
 * The Limblox Developer API, one method per endpoint that Roblox Robux needs. Written after https://limblox.com/api and
 * its OpenAPI document (read 27 December 2026), and not tried with a real account yet. SupplierClient adds the
 * `Authorization: Bearer` header to every request, and never an `Origin` header: Limblox refuses that with 403.
 *
 * Limblox takes only the numeric Roblox user ID, and prices are live quotes in USD.
 */
class LimbloxService
{
    public const string SUPPLIER = 'limblox';

    private const int BALANCE_CACHE_SECONDS = 60;

    /**
     * The stock of gamepasses needs two questions, and the only queue worker waits for both.
     */
    private const int GAMEPASS_STOCK_TIMEOUT_SECONDS = 5;

    /**
     * The largest amount that the API allows in a question. Nobody can sell it, so the answer names what can be sold.
     */
    private const int TOO_MANY_ROBUX = 10_000_000;

    /**
     * Answers that carry an error body the driver reads itself: it branches on `_tag` and `reason`.
     */
    private const array ORDER_ERROR_STATUSES = [400, 402, 404, 409, 422, 429];

    public function __construct(private readonly SupplierClient $client) {}

    /**
     * @param  bool  $isFresh  asks Limblox also when the last answer is only seconds old
     * @return array{balanceUsd: string, dailyRemainingUsd: string}
     *
     * @throws SupplierException
     */
    public function balance(bool $isFresh = false): array
    {
        if ($isFresh) {
            Cache::forget('limblox.balance');
        }

        $answer = Cache::remember(
            'limblox.balance',
            self::BALANCE_CACHE_SECONDS,
            fn (): array => $this->client->get(self::SUPPLIER, '/balance'),
        );

        $balance = $answer['balanceUsd'] ?? null;
        $remaining = $answer['dailyRemainingUsd'] ?? null;

        if (! is_numeric($balance) || ! is_numeric($remaining)) {
            throw new SupplierException("UNKNOWN: limblox did not return a balance ({$this->client->errorText(self::SUPPLIER, $answer)}).");
        }

        return ['balanceUsd' => (string) $balance, 'dailyRemainingUsd' => (string) $remaining];
    }

    /**
     * What Limblox can send by this route now. Everybody who buys at Limblox shares this stock and nothing of it is
     * reserved for us, so it is never the number of packages that we can sell.
     *
     * @return array{total_robux: int|null, max_order_robux: int, rate_usd_per_1k: string|null, as_of: string} `total_robux`
     *                                                                                                         is null when Limblox does not say it
     *
     * @throws SupplierException
     */
    public function stock(RobuxRoute $route): array
    {
        if ($route === RobuxRoute::Gamepass) {
            return $this->gamepassStock();
        }

        $answer = $this->client->get(self::SUPPLIER, $this->stockPath($route));
        $total = $answer['totalAvailableRobux'] ?? null;
        $max = $answer['maxSingleOrderRobux'] ?? null;
        $time = $answer['asOf'] ?? null;
        $rate = $route === RobuxRoute::Instant ? $answer['lowestRateUsdPer1k'] ?? null : $this->rateFor($route, $answer, $route->minRobux());
        $isUsable = ($answer['route'] ?? null) === $route->value
            && is_int($total) && $total >= 0
            && is_int($max) && $max >= 0
            && ($rate === null || is_numeric($rate))
            && is_string($time) && strtotime($time) !== false;

        if (! $isUsable) {
            // An answer that we cannot read must never look like an empty stock.
            throw new SupplierException("UNKNOWN: limblox did not return a stock ({$this->client->errorText(self::SUPPLIER, $answer)}).");
        }

        return ['total_robux' => $total, 'max_order_robux' => $max, 'rate_usd_per_1k' => $rate === null ? null : (string) $rate, 'as_of' => $time];
    }

    /**
     * What we would pay for each of these amounts now, rounded up to cents. An amount that nobody can send is missing.
     *
     * @param  list<int>  $amounts
     * @return array<int, int> US cents by amount
     *
     * @throws SupplierException
     */
    public function costs(RobuxRoute $route, array $amounts): array
    {
        $stock = $route === RobuxRoute::Gamepass ? [] : $this->client->get(self::SUPPLIER, $this->stockPath($route));
        $costs = [];

        foreach ($amounts as $robux) {
            // Every amount of a gamepass has a price of its own, because one seller has to buy it with one account.
            $price = $route === RobuxRoute::Gamepass
                ? $this->quote($route, $robux)['priceUsd'] ?? null
                : $this->rateFor($route, $stock, $robux);

            if (is_numeric($price)) {
                $costs[$robux] = (int) ceil(round($route === RobuxRoute::Gamepass ? $price * 100 : $price * $robux / 10, 4));
            }
        }

        return $costs;
    }

    /**
     * @param  string|null  $robloxUserId  a gamepass has the same price for everybody, so it needs none
     * @return array<string, mixed> `kind` is `buyable`, `not_eligible` or `unavailable`
     *
     * @throws SupplierException
     */
    public function quote(RobuxRoute $route, int $robux, ?string $robloxUserId = null): array
    {
        $path = match ($route) {
            RobuxRoute::Instant => '/instant/quote',
            RobuxRoute::Group => '/quote',
            RobuxRoute::Gamepass => '/gamepass/quote',
        };
        $answer = $this->client->get(self::SUPPLIER, $path, [
            'robux' => $robux,
            ...($route === RobuxRoute::Gamepass ? [] : ['robloxUserId' => (string) $robloxUserId]),
        ]);

        return is_string($answer['kind'] ?? null)
            ? $answer
            : throw new SupplierException("UNKNOWN: limblox did not return a quote ({$this->client->errorText(self::SUPPLIER, $answer)}).");
    }

    /**
     * Which groups can pay this account now, where it still has to wait, and which groups it could join.
     *
     * @return array{eligibleGroups: list<array<string, mixed>>, pendingGroups: list<array<string, mixed>>, recommendedGroupsToJoin: list<array<string, mixed>>}
     *
     * @throws SupplierException
     */
    public function groupsOf(string $robloxUserId): array
    {
        $answer = $this->client->get(
            self::SUPPLIER,
            '/recipients/'.rawurlencode($robloxUserId).'/eligibility',
            ['robux' => RobuxRoute::Group->minRobux()],
        );
        $groups = array_intersect_key($answer, array_flip(['eligibleGroups', 'pendingGroups', 'recommendedGroupsToJoin']));

        return count(array_filter($groups, is_array(...))) === 3
            ? $groups
            : throw new SupplierException("UNKNOWN: limblox did not return the groups ({$this->client->errorText(self::SUPPLIER, $answer)}).");
    }

    /**
     * Why Limblox could not deliver an order. When our money is not back, somebody has to claim it there.
     *
     * @param  array<string, mixed>  $order  the answer of order()
     */
    public static function failureText(string $id, array $order): string
    {
        $failure = is_string($order['failureReason'] ?? null) ? $order['failureReason'] : 'no reason given';
        $refund = is_string($order['refundState'] ?? null) ? $order['refundState'] : 'none';
        $page = match (RobuxRoute::tryFrom((string) ($order['route'] ?? ''))) {
            RobuxRoute::Group => 'group-payout',
            RobuxRoute::Gamepass => 'gamepass',
            default => 'instant',
        };
        $claim = $refund === 'completed' ? '' : " Claim our money within 30 days: https://limblox.com/order/{$page}/{$id}";

        return "UNKNOWN: Limblox could not deliver {$id} ({$failure}, refund {$refund}).{$claim}";
    }

    /**
     * Buy by the one route in the body, at most at our price ceiling. After a timeout or a 5xx, the same body must be
     * sent with the same key: Limblox then answers with the order that this key has created, and charges nothing again.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> the `order` of a 200 or 201 answer, or an error with `_tag`
     *
     * @throws SupplierException when nobody knows whether the order exists, or Limblox refuses the key
     */
    public function placeSmartOrder(array $body, string $idempotencyKey): array
    {
        return $this->client->post(
            self::SUPPLIER,
            '/orders/smart',
            $body,
            accept: self::ORDER_ERROR_STATUSES,
            timeout: SupplierClient::ORDER_TIMEOUT_SECONDS,
            headers: ['Idempotency-Key' => $idempotencyKey],
        );
    }

    /**
     * @return array<string, mixed> the Order object, with `status`
     *
     * @throws SupplierException
     */
    public function order(string $id): array
    {
        $answer = $this->client->get(self::SUPPLIER, '/orders/'.rawurlencode($id));

        return is_string($answer['status'] ?? null)
            ? $answer
            : throw new SupplierException("UNKNOWN: limblox did not return the order {$id} ({$this->client->errorText(self::SUPPLIER, $answer)}).");
    }

    /**
     * Limblox does not say how many Robux it has for this route, only the largest order that one seller can fill.
     *
     * @return array{total_robux: null, max_order_robux: int, rate_usd_per_1k: string|null, as_of: string}
     *
     * @throws SupplierException
     */
    private function gamepassStock(): array
    {
        $ask = fn (int $robux): array => $this->client->get(
            self::SUPPLIER,
            '/gamepass/quote',
            ['robux' => $robux],
            self::GAMEPASS_STOCK_TIMEOUT_SECONDS,
        );
        $answer = $ask(self::TOO_MANY_ROBUX);
        $max = match ($answer['kind'] ?? null) {
            'buyable' => self::TOO_MANY_ROBUX,
            // Without a number, nobody can sell anything, or this route is closed for our account.
            'unavailable' => $answer['maxRobux'] ?? 0,
            default => null,
        };

        if (! is_int($max) || $max < 0) {
            throw new SupplierException("UNKNOWN: limblox did not return a stock ({$this->client->errorText(self::SUPPLIER, $answer)}).");
        }

        // Limblox names prices for 1,000 Robux, so the price of a usual order is asked for that amount.
        $sample = min($max, 1000);
        $price = $sample < RobuxRoute::Gamepass->minRobux() ? null : $ask($sample)['priceUsd'] ?? null;

        return [
            'total_robux' => null,
            'max_order_robux' => $sample < RobuxRoute::Gamepass->minRobux() ? 0 : $max,
            'rate_usd_per_1k' => is_numeric($price) ? number_format($price / $sample * 1000, 4, '.', '') : null,
            'as_of' => now()->toIso8601ZuluString(),
        ];
    }

    private function stockPath(RobuxRoute $route): string
    {
        return $route === RobuxRoute::Instant ? '/instant/stock' : '/stock';
    }

    /**
     * The price of 1,000 Robux in an order of this size.
     *
     * An Instant order gets the cheapest seller. A group only pays its members, so a customer cannot choose the cheapest one.
     * Most customers will be in the groups that have most of the stock.
     *
     * @param  array<string, mixed>  $stock  the answer with `levels`, one for each price
     */
    private function rateFor(RobuxRoute $route, array $stock, int $robux): ?string
    {
        $levels = collect(is_array($stock['levels'] ?? null) ? $stock['levels'] : [])->filter(fn (array $level): bool => is_numeric($level['rate'] ?? null)
            && ($level['maxSingleOrderRobux'] ?? 0) >= $robux
            && ($level['smallestMinimumRobux'] ?? 0) <= $robux);
        $level = $route === RobuxRoute::Instant
            ? $levels->sortBy(fn (array $level): float => (float) $level['rate'])->first()
            : $levels->sortByDesc('availableRobux')->first();

        return $level === null ? null : (string) $level['rate'];
    }
}
