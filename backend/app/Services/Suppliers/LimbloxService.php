<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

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

    /**
     * The only product here: one stock of Robux for all customers of Limblox, from which every amount is taken.
     */
    public const string INSTANT_POOL = 'instant_transfer';

    private const int BALANCE_CACHE_SECONDS = 60;

    /**
     * Nobody waits for this number, but the only queue worker does.
     */
    private const int GROUP_STOCK_TIMEOUT_SECONDS = 3;

    /**
     * Answers that carry an error body the driver reads itself: it branches on `_tag` and `reason`.
     */
    private const array ORDER_ERROR_STATUSES = [400, 402, 404, 409, 422, 429];

    public function __construct(private readonly SupplierClient $client) {}

    /**
     * @return array{balanceUsd: string, dailyRemainingUsd: string}
     *
     * @throws SupplierException
     */
    public function balance(): array
    {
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
     * What Limblox can send by Instant Transfer now. Everybody who buys at Limblox shares this stock and nothing of it is
     * reserved for us, so it is never the number of packages that we can sell.
     *
     * @return array{total_robux: int, min_order_robux: int, max_order_robux: int, lowest_rate_usd_per_1k: string|null, as_of: string}
     *
     * @throws SupplierException
     */
    public function instantStock(): array
    {
        $answer = $this->client->get(self::SUPPLIER, '/instant/stock');
        $amounts = array_map(
            fn (string $field): mixed => $answer[$field] ?? null,
            ['totalAvailableRobux', 'minOrderRobux', 'maxSingleOrderRobux'],
        );
        $rate = $answer['lowestRateUsdPer1k'] ?? null;
        $time = $answer['asOf'] ?? null;
        $isUsable = ($answer['route'] ?? null) === self::INSTANT_POOL
            && array_filter($amounts, fn (mixed $amount): bool => ! is_int($amount) || $amount < 0) === []
            && ($rate === null || is_numeric($rate))
            && is_string($time) && strtotime($time) !== false;

        if (! $isUsable) {
            // An answer that we cannot read must never look like an empty stock.
            throw new SupplierException("UNKNOWN: limblox did not return a stock ({$this->client->errorText(self::SUPPLIER, $answer)}).");
        }

        return [
            'total_robux' => $amounts[0],
            'min_order_robux' => $amounts[1],
            'max_order_robux' => $amounts[2],
            'lowest_rate_usd_per_1k' => $rate === null ? null : (string) $rate,
            'as_of' => $time,
        ];
    }

    /**
     * The Robux for Group payout. We cannot sell them: Roblox pays only a recipient who has been in the group of the seller for
     * 3 to 14 days. https://limblox.com/live adds them to its total, so an admin needs them to understand our own number.
     *
     * @throws SupplierException
     */
    public function groupStock(): int
    {
        $answer = $this->client->get(self::SUPPLIER, '/stock', timeout: self::GROUP_STOCK_TIMEOUT_SECONDS);
        $total = $answer['totalAvailableRobux'] ?? null;

        return ($answer['route'] ?? null) === 'group_payout' && is_int($total) && $total >= 0
            ? $total
            : throw new SupplierException("UNKNOWN: limblox did not return a group stock ({$this->client->errorText(self::SUPPLIER, $answer)}).");
    }

    /**
     * @return array<string, mixed> `kind` is `buyable`, `not_eligible` or `unavailable`
     *
     * @throws SupplierException
     */
    public function instantQuote(int $robux, string $robloxUserId): array
    {
        $answer = $this->client->get(self::SUPPLIER, '/instant/quote', [
            'robux' => $robux,
            'robloxUserId' => $robloxUserId,
        ]);

        return is_string($answer['kind'] ?? null)
            ? $answer
            : throw new SupplierException("UNKNOWN: limblox did not return a quote ({$this->client->errorText(self::SUPPLIER, $answer)}).");
    }

    /**
     * Buy with Instant Transfer only, at most at our price ceiling. After a timeout or a 5xx, the same body must be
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
}
