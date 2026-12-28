<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\TopixOrderStatus;
use App\Exceptions\SupplierException;
use App\Services\Supplier\SupplierClient;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The Topix Reseller API, one method per endpoint. Written after https://topix.one/topix-api-docs.pdf (29 October 2026)
 * and not tried with a real account yet. SupplierClient adds the key and the `Origin` header to every request.
 *
 * Topix has no test environment. submitTopup() spends real money, everything else is free.
 */
class TopixService
{
    public const string SUPPLIER = 'topix';

    /**
     * Topix counts all endpoints together, except the player check and new orders.
     */
    private const int REQUESTS_PER_MINUTE = 20;

    private const int NOT_FOUND = 404;

    private const int DUPLICATE_REFERENCE = 409;

    public function __construct(private readonly SupplierClient $client) {}

    /**
     * @return array<string, mixed> with `balance` and `currency` (always USD)
     *
     * @throws SupplierException
     */
    public function getBalance(): array
    {
        $answer = $this->ask('/topix_api_balance');

        return is_numeric($answer['balance'] ?? null) ? $answer : throw $this->notUsable('balance', $answer);
    }

    /**
     * @return array<string, mixed> `info` has the code of every game that our account can sell, with "name|picture"
     *
     * @throws SupplierException
     */
    public function getGames(): array
    {
        return $this->ask('/topix_games_data');
    }

    /**
     * @return array<string, mixed> `info.fields` has what Topix must know about a player: userid, serverid or charname.
     *                              `info.notes` explains it
     *
     * @throws SupplierException
     */
    public function getGameFields(string $game): array
    {
        $answer = $this->ask('/topix_game_fields', ['game' => $game]);

        return is_array($answer['info']['fields'] ?? null) ? $answer : throw $this->notUsable('info.fields', $answer);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SupplierException
     */
    public function getServersList(string $game): array
    {
        return $this->ask('/topix_servers_list', ['game' => $game]);
    }

    /**
     * @return array<int|string, mixed> the denominations with our prices in USD. PHP turns the key "86" into the number 86
     *
     * @throws SupplierException
     */
    public function getDenominations(string $game): array
    {
        return $this->ask('/topix_api_denominations', ['game' => $game]);
    }

    /**
     * @return array{valid: bool, username: string|null, message: string|null}
     *
     * @throws SupplierException when Topix could not check the player
     */
    public function validatePlayer(string $game, string $userId, ?string $serverId = null): array
    {
        $answer = $this->client->post(self::SUPPLIER, '/checkid', $this->withoutNull([
            'game' => $game,
            'userid' => $userId,
            'serverid' => $serverId,
        ]), accept: [self::NOT_FOUND]);
        $message = $this->text($answer['message'] ?? null);

        if ((int) ($answer['code'] ?? 0) === self::NOT_FOUND) {
            return ['valid' => false, 'username' => null, 'message' => $message];
        }

        // Never accept an account without its name, because the name is how a customer notices a wrong ID.
        $name = $this->text($answer['username'] ?? null) ?? throw $this->notUsable('username', $answer);

        return ['valid' => true, 'username' => $name, 'message' => $message];
    }

    /**
     * Order a top-up. The price is taken from our balance at once.
     *
     * The documentation says that Topix accepts a reference only once, and answers a repeat with 409 and the order that it
     * already has. That order counts only when Topix confirms that it has our reference. Do not rely on it to try again:
     * nobody has verified it with the real API.
     *
     * @param  string  $denom  a key of getDenominations(), exactly as it is there
     * @param  string  $reference  up to 100 characters, and never the one of another order
     * @return array{order_id: string, reference: string, order_status: string, is_duplicate: bool}
     *
     * @throws SupplierException when it is not clear whether Topix has the order. A PermanentSupplierException says that
     *                           Topix has refused it
     */
    public function submitTopup(string $game, string $userId, ?string $serverId, string $denom, string $reference): array
    {
        $answer = $this->client->post(self::SUPPLIER, '/topix_reseller_topup_api', $this->withoutNull([
            'game' => $game,
            'userid' => $userId,
            'serverid' => $serverId,
            'denom' => $denom,
            'reference' => $reference,
        ]), accept: [self::DUPLICATE_REFERENCE], timeout: SupplierClient::ORDER_TIMEOUT_SECONDS);

        $orderId = $this->text($answer['order_id'] ?? null) ?? throw new SupplierException(
            "UNKNOWN: topix did not confirm the order ({$this->client->errorText(self::SUPPLIER, $answer)}).",
        );
        $isDuplicate = ($answer['status'] ?? null) !== 'success';

        return [
            'order_id' => $orderId,
            'reference' => $reference,
            'order_status' => $isDuplicate ? $this->statusOfOurOrder($orderId, $reference) : TopixOrderStatus::Pending->value,
            'is_duplicate' => $isDuplicate,
        ];
    }

    /**
     * @param  string  $orderId  the `order_id` of Topix. It cannot find an order by our reference
     * @return array<string, mixed> with `order_status`, see TopixOrderStatus
     *
     * @throws SupplierException
     */
    public function trackOrder(string $orderId): array
    {
        $answer = $this->ask('/track_order', ['order_id' => $orderId]);

        return is_string($answer['order_status'] ?? null) ? $answer : throw $this->notUsable('order_status', $answer);
    }

    /**
     * The order of another customer must never complete ours. Every problem here means that nobody knows whether Topix has
     * our order, and never that it was refused.
     *
     * @throws SupplierException
     */
    private function statusOfOurOrder(string $orderId, string $reference): string
    {
        try {
            $answer = $this->trackOrder($orderId);
        } catch (SupplierException $e) {
            throw new SupplierException("UNKNOWN: topix names {$orderId} for {$reference}, but we could not check it ({$e->getMessage()})", previous: $e);
        }

        return $this->text($answer['reference'] ?? null) === $reference
            ? $answer['order_status']
            : throw new SupplierException("UNKNOWN: topix names {$orderId} for {$reference}, but that order does not have this reference.");
    }

    /**
     * How many questions Topix still allows in this minute.
     */
    public function remainingQuestions(): int
    {
        return RateLimiter::remaining('topix-api', self::REQUESTS_PER_MINUTE);
    }

    /**
     * @param  array<string, string>  $data
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    private function ask(string $path, array $data = []): array
    {
        return $this->client->paced(self::SUPPLIER, function () use ($path, $data): array {
            if (! RateLimiter::attempt('topix-api', self::REQUESTS_PER_MINUTE, fn (): bool => true)) {
                throw new SupplierException('UNKNOWN: topix allows only '.self::REQUESTS_PER_MINUTE.' requests per minute.');
            }

            return $this->client->post(self::SUPPLIER, $path, $data);
        });
    }

    /**
     * Names only the fields, because an answer can contain a voucher code.
     *
     * @param  array<mixed>  $answer
     */
    private function notUsable(string $field, array $answer): SupplierException
    {
        return new SupplierException("UNKNOWN: topix answered without \"{$field}\". Fields: ".implode(', ', array_keys($answer)));
    }

    private function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    /**
     * @param  array<string, string|null>  $data
     * @return array<string, string>
     */
    private function withoutNull(array $data): array
    {
        return array_filter($data, fn (?string $value): bool => $value !== null);
    }
}
