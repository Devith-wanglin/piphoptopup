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

    private const int BALANCE_CACHE_SECONDS = 60;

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
