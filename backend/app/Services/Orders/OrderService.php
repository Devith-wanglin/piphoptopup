<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\AccountNotEligibleException;
use App\Exceptions\DeliveryUnavailableException;
use App\Exceptions\IdempotencyKeyReusedException;
use App\Exceptions\InvalidPlayerException;
use App\Exceptions\LookupUnavailableException;
use App\Exceptions\OrderNotFoundException;
use App\Exceptions\OutOfStockException;
use App\Exceptions\PackageNotFoundException;
use App\Exceptions\PaymentUnavailableException;
use App\Exceptions\PinOutOfStockException;
use App\Exceptions\SupplierCheckUnavailableException;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Services\Games\FreeFireService;
use App\Services\Games\MlbbService;
use App\Services\Games\RobloxService;
use App\Services\Inventory\SellabilityGuard;
use App\Services\Payment\BakongService;
use App\Services\Payment\ExchangeRateService;
use App\Services\Supplier\RobloxPinDriver;
use App\Services\Supplier\SmileOneService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public const string REASON_PAYMENT_EXPIRED = 'payment_expired';

    private const int EXPIRY_MINUTES = 30;

    public function __construct(
        private readonly MlbbService $mlbb,
        private readonly FreeFireService $freeFire,
        private readonly RobloxService $roblox,
        private readonly BakongService $bakong,
        private readonly ExchangeRateService $exchangeRate,
        private readonly OrderNumberService $orderNumbers,
        private readonly RobloxPinDriver $robloxPins,
        private readonly SmileOneService $supplier,
        private readonly OrderPinService $orderPins,
        private readonly SellabilityGuard $sellability,
    ) {}

    /**
     * Create an order with a payment QR. Nothing is saved unless the player and the QR are both valid.
     *
     * @param  int|null  $userId  the logged-in customer, or null for a guest
     * @return array{created: bool, order: array<string, mixed>} `created` is false for the order of an earlier request
     *
     * @throws IdempotencyKeyReusedException
     * @throws PackageNotFoundException
     * @throws InvalidPlayerException
     * @throws AccountNotEligibleException
     * @throws LookupUnavailableException
     * @throws PaymentUnavailableException
     * @throws DeliveryUnavailableException
     * @throws PinOutOfStockException
     * @throws OutOfStockException
     * @throws SupplierCheckUnavailableException
     */
    public function createOrder(
        string $gameSlug,
        int $packageId,
        string $playerId,
        ?string $zoneId,
        bool $ageVerified = false,
        ?int $userId = null,
        ?string $idempotencyKey = null,
        PaymentMethod $paymentMethod = PaymentMethod::BakongKhqr,
    ): array {
        // First, so a repeated request asks no lookup, no gateway and no supplier again.
        $repeated = $this->findRepeated($idempotencyKey, $userId, $packageId, $playerId, $zoneId, $paymentMethod);

        if ($repeated !== null) {
            return ['created' => false, 'order' => $this->creationAnswer($repeated)];
        }

        if (! $this->bakong->isAvailable($paymentMethod)) {
            throw new PaymentUnavailableException;
        }

        $package = $this->findActivePackage($gameSlug, $packageId);

        if (! $package->isGiftCard() && $package->game->robux_paused) {
            throw new DeliveryUnavailableException;
        }

        // The sellability guard runs before the QR is created. It reads only our own tables.
        $this->sellability->assertCanSellAtCheckout($package);

        if ($package->isGiftCard()) {
            $this->robloxPins->assertCanDeliver($package);
        }

        $player = $this->verifyPlayer($package, $playerId, $zoneId);

        $order = new Order([
            'order_number' => $this->orderNumbers->nextFor(now()),
            'idempotency_key' => $idempotencyKey,
            'user_id' => $userId,
            ...$player,
            'amount_usd' => $package->sell_price,
            'amount_khr' => $this->exchangeRate->usdToKhr($package->sell_price),
            'cost_price_snapshot' => $package->cost_price,
            'payment_method' => $this->bakong->paymentMethod($paymentMethod),
            'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
            'status' => OrderStatus::PendingPayment,
            'age_verified' => $gameSlug === Game::ROBLOX && $ageVerified,
        ]);
        $order->game()->associate($package->game);
        $order->package()->associate($package);

        // The gateway call stays outside the transaction so that no database lock waits on the network.
        $payment = $this->bakong->generateQr($order);
        $order->fill([
            'qr_string' => $payment['qr_string'],
            'qr_image_url' => $payment['qr_image_url'],
            'payment_deeplink' => $payment['deeplink_url'] ?? null,
            'payment_ref' => $payment['reference'],
            'expires_at' => $payment['expires_at'],
        ]);

        // Last, because it may ask the supplier over the network. The customer has not seen the QR yet.
        if (! $package->isGiftCard()) {
            $this->supplier->assertCanDeliver($package, isset($player['roblox_user_id']) ? (string) $player['roblox_user_id'] : null);
        }

        try {
            DB::transaction(fn (): bool => $order->save());
        } catch (UniqueConstraintViolationException $e) {
            // A parallel request with the same key was faster. Nobody has seen the QR of this one.
            $repeated = $this->findRepeated($idempotencyKey, $userId, $packageId, $playerId, $zoneId, $paymentMethod) ?? throw $e;

            return ['created' => false, 'order' => $this->creationAnswer($repeated)];
        }

        return ['created' => true, 'order' => $this->creationAnswer($order)];
    }

    /**
     * Return what a guest may see of an order. Order numbers can be guessed, but nobody can guess the token, so this
     * answer has the code of a gift card. A pending order past its expiry is marked as failed first.
     *
     * @return array<string, mixed>
     *
     * @throws OrderNotFoundException
     */
    public function getOrderByToken(string $publicToken): array
    {
        $order = Order::with(['game', 'package'])->where('public_token', $publicToken)->first()
            ?? throw new OrderNotFoundException;

        if ($this->isExpired($order)) {
            $order = $this->expire($order);
        }

        return match ($order->status) {
            OrderStatus::PendingPayment => $this->openOrder($order, ['payment' => $this->paymentBlock($order)]),
            OrderStatus::Paid, OrderStatus::Processing => $this->openOrder($order),
            OrderStatus::Completed => [
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'supplier_ref' => $order->supplier_ref,
                ...($order->package->isGiftCard()
                    ? ['delivered_pin' => $this->orderPins->codeOf($order)]
                    : []),
                'paid_at' => $order->paid_at?->toIso8601ZuluString(),
                'completed_at' => $order->completed_at?->toIso8601ZuluString(),
            ],
            OrderStatus::ManualReview => [
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'paid_at' => $order->paid_at?->toIso8601ZuluString(),
                'note' => 'We are processing your order manually. Please wait.',
            ],
            OrderStatus::Failed => [
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'failure_reason' => $order->failure_reason,
                'note' => $order->failure_reason === self::REASON_PAYMENT_EXPIRED
                    ? 'Payment was not received in time. Please create a new order.'
                    : 'This order could not be completed. Please contact support.',
            ],
        };
    }

    /**
     * Mark every pending order past its expiry as failed. Reading an order does this too, but nobody reads an order
     * after the customer has closed the page.
     *
     * A single UPDATE is safe next to a payment confirmation: it waits for the row lock and checks the status again.
     */
    public function expireOverdue(): int
    {
        return Order::where('status', OrderStatus::PendingPayment)
            ->where('expires_at', '<', now())
            ->update(['status' => OrderStatus::Failed, 'failure_reason' => self::REASON_PAYMENT_EXPIRED]);
    }

    /**
     * The order that an earlier request with this key has made.
     *
     * @throws IdempotencyKeyReusedException when the key belongs to another customer or another purchase
     */
    private function findRepeated(
        ?string $key,
        ?int $userId,
        int $packageId,
        string $playerId,
        ?string $zoneId,
        PaymentMethod $paymentMethod,
    ): ?Order {
        $order = $key === null ? null : Order::with(['game', 'package'])->where('idempotency_key', $key)->first();

        if ($order === null) {
            return null;
        }

        // The answer has the public_token, so everything must match. Roblox usernames ignore upper and lower case.
        $isSame = $order->user_id === $userId
            && $order->package_id === $packageId
            && strcasecmp($order->player_id, $playerId) === 0
            && $order->zone_id === $zoneId
            // The gateway of a Bakong KHQR can have changed since then.
            && ($order->payment_method === PaymentMethod::AbaKhqr->value) === ($paymentMethod === PaymentMethod::AbaKhqr);

        return $isSame ? $order : throw new IdempotencyKeyReusedException;
    }

    private function findActivePackage(string $gameSlug, int $packageId): Package
    {
        return Package::with('game')
            ->whereKey($packageId)
            ->where('is_active', true)
            ->whereHas('game', fn (Builder $game): Builder => $game->where('slug', $gameSlug)->where('is_active', true))
            ->first() ?? throw new PackageNotFoundException;
    }

    /**
     * The player is looked up again here, because a client could send any ID and any name.
     *
     * @return array{player_id: string, zone_id: string|null, player_name: string}
     *
     * @throws InvalidPlayerException
     * @throws AccountNotEligibleException
     * @throws LookupUnavailableException
     */
    private function verifyPlayer(Package $package, string $playerId, ?string $zoneId): array
    {
        // A gift card works for every account, so the username is only a help for support and is not looked up.
        if ($package->isGiftCard()) {
            return ['player_id' => $playerId, 'zone_id' => null, 'player_name' => $playerId];
        }

        if ($package->game->slug === Game::ROBLOX) {
            $player = $this->roblox->lookupPlayer($playerId);

            // Limblox delivers by the numeric Roblox user ID, and a username can change. It comes from our own lookup,
            // never from the browser.
            return [
                'player_id' => $player['username'],
                'zone_id' => null,
                'player_name' => $player['display_name'],
                'roblox_user_id' => is_numeric($player['user_id'] ?? null) ? (int) $player['user_id'] : null,
            ];
        }

        if ($package->game->slug === 'freefire') {
            $player = $this->freeFire->lookupPlayer($playerId);

            return ['player_id' => $player['uid'], 'zone_id' => null, 'player_name' => $player['nickname']];
        }

        $player = $this->mlbb->lookupPlayer($playerId, $zoneId);

        return ['player_id' => $player['user_id'], 'zone_id' => $player['zone_id'], 'player_name' => $player['ign']];
    }

    private function isExpired(Order $order): bool
    {
        return $order->status === OrderStatus::PendingPayment && $order->expires_at?->isPast() === true;
    }

    /**
     * Checks again under a lock, because a payment may have been confirmed since the order was read.
     */
    private function expire(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $fresh = Order::with(['game', 'package'])->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($this->isExpired($fresh)) {
                $fresh->update([
                    'status' => OrderStatus::Failed,
                    'failure_reason' => self::REASON_PAYMENT_EXPIRED,
                ]);
            }

            return $fresh;
        });
    }

    /**
     * The only answer with the token, which also opens the PIN of a gift card.
     * Whoever reads an order by its guessable number must not get it.
     *
     * @return array<string, mixed>
     */
    private function creationAnswer(Order $order): array
    {
        return [
            'public_token' => $order->public_token,
            ...$this->summary($order),
            'payment' => [...$this->paymentBlock($order), 'reference' => $order->payment_ref],
            'created_at' => $order->created_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function openOrder(Order $order, array $extra = []): array
    {
        return [
            ...$this->summary($order),
            ...$extra,
            'supplier_ref' => $order->supplier_ref,
            'delivered_pin' => $order->delivered_pin,
            'created_at' => $order->created_at->toIso8601ZuluString(),
            'paid_at' => $order->paid_at?->toIso8601ZuluString(),
            'completed_at' => $order->completed_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Order $order): array
    {
        return [
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'game' => $order->game->slug,
            'package_name' => $order->package->name,
            'delivery_type' => $order->package->delivery_type,
            'player_id' => $order->player_id,
            'zone_id' => $order->zone_id,
            'player_name' => $order->player_name,
            'amount_usd' => $order->amount_usd,
            'amount_khr' => $order->amount_khr,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentBlock(Order $order): array
    {
        return [
            'method' => $order->payment_method,
            'qr_string' => $order->qr_string,
            'qr_image_url' => $order->qr_image_url,
            'deeplink_url' => $order->payment_deeplink,
            'expires_at' => $order->expires_at?->toIso8601ZuluString(),
        ];
    }
}
