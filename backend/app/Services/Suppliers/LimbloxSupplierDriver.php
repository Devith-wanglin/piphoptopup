<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\RobuxRoute;
use App\Exceptions\AccountNotEligibleException;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\RouteUnavailableException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Exceptions\SupplierException;
use App\Interfaces\RecipientCheckInterface;
use App\Interfaces\SupplierInterface;
use App\Models\Order;
use App\Models\Package;
use App\Services\Inventory\SupplierBalanceService;
use App\Services\Payment\BakongService;
use App\Services\Supplier\SupplierClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Robux through Limblox. The SKU of the package names one of its three routes, see RobuxRoute, and an order never changes to
 * another route. Mobile Legends, Free Fire and Roblox gift cards never come here.
 *
 * The order is claimed and its own idempotency key (a UUID v4) is saved before the request. Every further try sends
 * the same key and the same body: no lock of ours can tell whether a request without an answer has arrived, so it is
 * Limblox that recognizes the repeat. Limblox accepts the order at first, and the status always comes from
 * `GET /orders/{id}`. See Docs/integrations/limblox/04-roblox-fulfillment-architecture.md.
 */
class LimbloxSupplierDriver implements RecipientCheckInterface, SupplierInterface
{
    private const string SANDBOX_KEY_PREFIX = 'lmbx_test_';

    /**
     * Limblox has not decided yet, or we sent too many requests. The same request is sent again with the same key.
     */
    private const array PENDING_TAGS = ['OrderInProgress', 'RateLimited'];

    /**
     * Limblox has clearly placed nothing. After any other error, it may have the order.
     */
    private const array REFUSAL_TAGS = [
        'InvalidInput', 'InsufficientBalance', 'RecipientNotFound', 'OrderNotFound', 'ResourceNotFound', 'PriceAboveMaxRate',
        'NoEligibleRoute', 'OrderRefused',
    ];

    /**
     * Those of the refusals that are not about the order or its recipient. Another supplier can deliver it.
     */
    private const array ROUTE_TAGS = ['NoEligibleRoute', 'InsufficientBalance', 'PriceAboveMaxRate'];

    public function __construct(
        private readonly SupplierClient $client,
        private readonly LimbloxService $limblox,
        private readonly SupplierBalanceService $balances,
    ) {}

    public function assertCanDeliver(Package $package): void
    {
        $this->assertReady();
        $this->productOf($package->primary_sku);
        $this->assertBalance((float) $package->sell_price);
    }

    public function assertRecipientEligible(Package $package, string $robloxUserId): void
    {
        $this->assertReady();
        [$route, $robux] = $this->productOf($package->primary_sku);

        try {
            $quote = $this->limblox->quote($route, $robux, $robloxUserId);
        } catch (SupplierException $e) {
            // Timeout, 5xx, 429, a rejected key or an answer that is not a quote: nobody knows whether it can sell now.
            report($e);

            throw new SupplierCheckUnavailableException($e);
        }
        $kind = $quote['kind'];

        if ($kind === 'buyable') {
            $price = $quote['priceUsd'] ?? null;

            if (! is_numeric($price)) {
                $problem = new PermanentSupplierException("UNKNOWN: limblox did not give a price for {$package->primary_sku}.");
                report($problem);

                throw new SupplierCheckUnavailableException($problem);
            }
            if ((float) $price > (float) $package->sell_price) {
                throw new PermanentSupplierException(
                    "UNKNOWN: Limblox asks {$price} USD for {$package->primary_sku}, and we sell it for {$package->sell_price} USD.",
                );
            }
            if ($route === RobuxRoute::Gamepass && ($quote['gamepassPriceRobux'] ?? null) !== RobuxRoute::gamepassPrice($robux)) {
                // We told the customer another price for the gamepass, so nobody would buy it.
                $problem = new PermanentSupplierException("UNKNOWN: limblox wants another gamepass price for {$package->primary_sku} than we do.");
                report($problem);

                throw new SupplierCheckUnavailableException($problem);
            }

            return;
        }

        if ($kind === 'not_eligible') {
            // The customer cannot buy now, and nothing was charged.
            throw match (true) {
                $route === RobuxRoute::Group => AccountNotEligibleException::notInGroup(),
                ($quote['reason'] ?? null) === 'receive_limit_exceeded' => AccountNotEligibleException::receiveLimitReached(),
                default => AccountNotEligibleException::refusedBySupplier(),
            };
        }

        if ($kind === 'unavailable') {
            // The answer for a group has no reason: no group has so many Robux.
            $reason = is_string($quote['reason'] ?? null) ? $quote['reason'] : ($route === RobuxRoute::Group ? 'no_stock' : 'unavailable');
            $message = "UNKNOWN: Limblox cannot sell {$package->primary_sku} by {$route->label()} now ({$reason}).";

            if ($reason === 'no_stock') {
                throw new PermanentSupplierException($message, PermanentSupplierException::OUT_OF_STOCK);
            }
            $problem = new PermanentSupplierException($message);
            report($problem);

            throw new SupplierCheckUnavailableException($problem);
        }
        $problem = new PermanentSupplierException("UNKNOWN: limblox answered the quote with kind [{$kind}].");
        report($problem);

        throw new SupplierCheckUnavailableException($problem);
    }

    public function fulfill(Order $order): array
    {
        $this->assertReady($order);

        if ($order->fulfillment_ref === null) {
            $this->submit($order);
        }

        return $this->readStatus($order);
    }

    /**
     * Send the order for the first time, or again with the same key after a try without any clear answer. Returns only
     * when another worker has got the order accepted in the meantime.
     *
     * @throws SupplierException
     */
    private function submit(Order $order): void
    {
        $userId = $order->roblox_user_id;

        if ($userId === null || $userId <= 0) {
            throw new PermanentSupplierException(
                "UNKNOWN: order {$order->order_number} has no Roblox user ID, so it is not sent to Limblox.",
            );
        }

        [$route, $robux] = $this->productOf($order->package->primary_sku);

        if ($route === RobuxRoute::Gamepass && $order->gamepass_id === null) {
            throw new PermanentSupplierException(
                "UNKNOWN: order {$order->order_number} has no gamepass, so it is not sent to Limblox.",
            );
        }

        $isFirstTry = $this->reserve($order);

        if ($order->fulfillment_ref !== null) {
            return;
        }

        $key = $order->fulfillment_request_ref
            ?? throw new PermanentSupplierException(
                "UNKNOWN: order {$order->order_number} was sent to Limblox, but its key is not saved. Look for the order at Limblox before anything else.",
            );

        // Every value comes from the order, so a repeat with the same key sends exactly the same body.
        $body = [
            'robloxUserId' => (string) $userId,
            'robux' => $robux,
            'maxRatePer1k' => round((float) $order->amount_usd / $robux * 1000, 6),
            'allowedRoutes' => [$route->orderName()],
            // Limblox refuses this field for the other routes.
            ...($route === RobuxRoute::Gamepass ? ['gamepassId' => (string) $order->gamepass_id] : []),
            'externalId' => $order->order_number,
        ];

        try {
            $answer = $this->limblox->placeSmartOrder($body, $key);
        } catch (PermanentSupplierException $e) {
            // Limblox has refused the order, or the key is wrong. After an earlier try without an answer, nobody knows
            // whether that request has arrived, so the claim stays and the order goes to an admin as unclear.
            if ($isFirstTry) {
                $this->client->releaseClaim(LimbloxService::SUPPLIER, $order);
            }

            // A rejected key says nothing about the order.
            throw str_starts_with($e->getMessage(), 'INVALID_KEY') ? new RouteUnavailableException($e->getMessage(), $e->reason, $e) : $e;
        } catch (SupplierException $e) {
            $this->client->keepClaim(LimbloxService::SUPPLIER, $order);

            throw $e;
        }

        $id = $answer['order']['id'] ?? null;

        if (is_string($id) && $id !== '') {
            $reference = is_string($answer['order']['reference'] ?? null) ? $answer['order']['reference'] : null;
            $this->client->saveAccepted(LimbloxService::SUPPLIER, $order, $id);
            Log::info('limblox.order.accepted', [
                'order_number' => $order->order_number,
                'limblox_order' => $id,
                'reference' => $reference,
            ]);

            // The status in this answer is not used. The next try reads GET /orders/{id}.
            throw new DeliveryPendingException("Limblox has the order as {$id}.");
        }

        $tag = is_string($answer['_tag'] ?? null) ? $answer['_tag'] : null;

        if (! in_array($tag, self::REFUSAL_TAGS, true)) {
            $this->client->keepClaim(LimbloxService::SUPPLIER, $order);
        }

        if (in_array($tag, self::PENDING_TAGS, true)) {
            throw new DeliveryPendingException(
                "Limblox answered {$tag}; the same request is sent again with the same key.",
                retryAfterSeconds: SupplierClient::retryAfter($answer),
            );
        }

        if ($tag === 'IdempotencyConflict') {
            throw new PermanentSupplierException(
                "UNKNOWN: limblox answered IdempotencyConflict for key {$key}: an order may exist with another body. Check the order at Limblox before anything else.",
            );
        }

        if ($tag === null) {
            // A success status without an order ID. Limblox may have accepted the order, so the claim stays.
            throw new SupplierException('UNKNOWN: limblox answered without an order or an error tag.');
        }

        if (! in_array($tag, self::REFUSAL_TAGS, true)) {
            throw new PermanentSupplierException(
                "UNKNOWN: limblox did not clearly refuse the order ({$this->describe($answer)}). Check the order at Limblox before anything else.",
            );
        }

        if ($isFirstTry) {
            $this->client->releaseClaim(LimbloxService::SUPPLIER, $order);
        }

        $message = 'UNKNOWN: Limblox refused the order ('.$this->describe($answer).').';

        throw in_array($tag, self::ROUTE_TAGS, true) ? new RouteUnavailableException($message) : new PermanentSupplierException($message);
    }

    /**
     * Claim the order together with its key. The row is locked first, because two workers may have read the order before
     * either of them had saved a key, and only the saved key may be sent.
     *
     * @return bool whether this is the first try
     *
     * @throws PermanentSupplierException
     */
    private function reserve(Order $order): bool
    {
        return DB::transaction(function () use ($order): bool {
            $key = Order::whereKey($order->id)->lockForUpdate()->value('fulfillment_request_ref');

            return $this->client->claim(LimbloxService::SUPPLIER, $order, [
                'fulfillment_request_ref' => $key ?? (string) Str::uuid(),
            ]);
        });
    }

    /**
     * @return array{success: true, supplier_ref: string, cost_usd: string|null}
     *
     * @throws DeliveryPendingException while Limblox is still sending the Robux
     * @throws PermanentSupplierException when Limblox reports that it could not deliver
     */
    private function readStatus(Order $order): array
    {
        $id = (string) $order->fulfillment_ref;
        // A problem with a question about an accepted order only means that we have to wait longer.
        $answer = $this->client->poll(fn (): array => $this->limblox->order($id));
        $status = is_string($answer['status'] ?? null) ? $answer['status'] : 'unknown';

        if ($status === 'completed') {
            $reference = is_string($answer['reference'] ?? null) && $answer['reference'] !== '' ? $answer['reference'] : $id;
            $cost = is_numeric($answer['priceUsd'] ?? null) ? (string) $answer['priceUsd'] : null;

            return ['success' => true, 'supplier_ref' => $reference, 'cost_usd' => $cost];
        }

        if ($status === 'failed') {
            // The Robux were not sent. Without the supplier name the order goes to manual review as `supplier_failed`,
            // and the Limblox order ID stays in `fulfillment_ref` so that an admin can still find it.
            $order->update(['fulfillment_supplier' => null]);

            throw new PermanentSupplierException(LimbloxService::failureText($id, $answer));
        }

        // awaiting_payment means the payout is being sent. payout_uncertain means staff is checking: never order again.
        throw new DeliveryPendingException("TIMEOUT: Limblox has not delivered {$id} yet (status {$status}).");
    }

    /**
     * What stops this driver from ordering with real money. Called before the payment and again before every order.
     *
     * @throws PermanentSupplierException
     */
    private function assertReady(?Order $order = null): void
    {
        $this->client->assertConfigured(LimbloxService::SUPPLIER);

        $key = (string) config('services.limblox.api_key');

        if (str_starts_with($key, self::SANDBOX_KEY_PREFIX)) {
            // A sandbox key answers with invented successful orders, and saves nothing.
            if (app()->environment('production') || config('services.bakong.driver') !== 'mock') {
                throw new PermanentSupplierException(
                    'The Limblox sandbox key gives invented orders, but customers pay with real money. Use a live key.',
                );
            }

            return;
        }

        // A live key would spend real money for an order that nobody has really paid.
        $testMoney = BakongService::testMoneyReason($order);

        if ($testMoney !== null) {
            throw new PermanentSupplierException(
                "Limblox takes real money, but {$testMoney}. Use a live key only with real payments.",
            );
        }

        // The mock lookup invents a user ID, and the Robux would go to a stranger.
        if (config('services.roblox.lookup_driver') === 'mock') {
            throw new PermanentSupplierException(
                'ROBLOX_LOOKUP_DRIVER is mock, which invents user IDs. Use the roblox lookup with Limblox.',
            );
        }
    }

    /**
     * @throws SupplierException
     */
    private function assertBalance(float $price): void
    {
        $balance = $this->limblox->balance();

        if ((float) $balance['balanceUsd'] >= $price && (float) $balance['dailyRemainingUsd'] >= $price) {
            return;
        }

        $this->balances->reportTooLow(LimbloxService::SUPPLIER, $balance['balanceUsd'], $price);

        throw new PermanentSupplierException(
            "UNKNOWN: our balance at Limblox is {$balance['balanceUsd']} USD, with {$balance['dailyRemainingUsd']} USD left for today, but {$price} USD are needed.",
        );
    }

    /**
     * @return array{RobuxRoute, int} the route and the amount
     *
     * @throws PermanentSupplierException
     */
    private function productOf(string $sku): array
    {
        $route = RobuxRoute::ofSku($sku);
        $robux = RobuxRoute::robuxIn($sku);

        return $route !== null && $robux !== null
            ? [$route, $robux]
            : throw new PermanentSupplierException("UNKNOWN: the SKU {$sku} is not a Robux product of Limblox, such as robux_viaid:100.");
    }

    /**
     * Only known fields of an error answer, never the whole answer: the key must never reach a log or a message.
     *
     * @param  array<string, mixed>  $answer
     */
    private function describe(array $answer): string
    {
        $key = (string) config('services.limblox.api_key');
        $parts = [];

        foreach (['_tag', 'reason', 'message', 'detail', 'bestAvailableRatePer1k', 'route', 'retryAfterMs', 'minimumRobux', 'maxRobux'] as $field) {
            $value = $answer[$field] ?? null;

            if (! is_scalar($value) || $value === '') {
                continue;
            }

            $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $parts[] = "{$field} ".($key === '' ? $text : str_replace($key, '***', $text));
        }

        return Str::limit($parts === [] ? 'no known error field' : implode(', ', $parts), 250);
    }
}
