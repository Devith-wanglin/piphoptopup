<?php

declare(strict_types=1);

namespace App\Services\Roblox;

use App\Enums\PinCodeStatus;
use App\Exceptions\PermanentSupplierException;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Models\PinCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use SensitiveParameter;

/**
 * The stock of gift card codes. A code belongs to one order at most: every change runs under a row lock.
 */
class PinStockService
{
    public const int LOW_STOCK_THRESHOLD = 5;

    /**
     * The value of the gift card that a package sells. It is part of the SKU: RBX-PIN-10 is a $10 card.
     */
    public function valueOf(Package $package): ?int
    {
        return preg_match('/^RBX-PIN-([1-9]\d{0,3})$/', $package->primary_sku, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * Take the oldest available PIN out of the stock, or return null when there is none.
     *
     * With an order, the PIN belongs to that order from the start. A second call for the same order returns the same
     * PIN, so a delivery that is tried again never takes two.
     *
     * @param  int|null  $valueUsd  null for a card in Robux. The stock has none, so only the PIN of the order can be found
     */
    public function reserve(?int $valueUsd, ?Order $order = null): ?PinCode
    {
        return DB::transaction(function () use ($valueUsd, $order): ?PinCode {
            if ($order !== null) {
                Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $existing = $order->pinCode()->first();

                if ($existing !== null) {
                    return $existing;
                }
            }
            if ($valueUsd === null) {
                return null;
            }

            $pin = PinCode::where('status', PinCodeStatus::Available)
                ->where('value_usd', $valueUsd)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();
            $pin?->update(['status' => PinCodeStatus::Reserved, 'order_id' => $order?->id]);

            return $pin;
        }, attempts: 3);
    }

    /**
     * Save a code that was bought for one order. It never enters the stock, so nobody else can get it.
     *
     * A webhook and the polling can bring the same code at the same time. The second one gets the PIN of the first.
     *
     * @param  int|null  $valueUsd  null for a card in Robux
     *
     * @throws PermanentSupplierException when we already have this code, because then another customer may have it too
     */
    public function addBought(?int $valueUsd, #[SensitiveParameter] string $code, Order $order): PinCode
    {
        $hash = PinCode::hashOf($code);

        return DB::transaction(function () use ($valueUsd, $code, $hash, $order): PinCode {
            Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $existing = $order->pinCode()->first();

            if ($existing !== null) {
                return $existing;
            }
            if (PinCode::where('code_hash', $hash)->exists()) {
                throw new PermanentSupplierException('UNKNOWN: the supplier has sold us a code that we already had.');
            }

            return PinCode::create([
                'code' => $code,
                'code_hash' => $hash,
                'value_usd' => $valueUsd,
                'status' => PinCodeStatus::Reserved,
                'order_id' => $order->id,
            ]);
        });
    }

    /**
     * The customer gets this PIN. Doing it twice for the same order changes nothing.
     */
    public function markUsed(PinCode $pin, Order $order): void
    {
        DB::transaction(function () use ($pin, $order): void {
            $fresh = $this->lock($pin);
            $isOfOrder = $fresh->order_id === $order->id;

            if ($fresh->status === PinCodeStatus::Used && $isOfOrder) {
                return;
            }
            if ($fresh->status !== PinCodeStatus::Reserved || ($fresh->order_id !== null && ! $isOfOrder)) {
                throw new LogicException("PIN {$fresh->id} is not reserved for order {$order->order_number}.");
            }

            $fresh->update(['status' => PinCodeStatus::Used, 'order_id' => $order->id, 'used_at' => now()]);
        });
        $pin->refresh();
    }

    /**
     * Never sell this PIN again, for example because Roblox rejects it. The reason is only in the log.
     */
    public function markVoid(PinCode $pin, string $reason): void
    {
        DB::transaction(fn (): bool => $this->lock($pin)->update(['status' => PinCodeStatus::Void]));
        $pin->refresh();

        Log::warning('pin.void', ['pin_id' => $pin->id, 'order_id' => $pin->order_id, 'reason' => $reason]);
    }

    /**
     * Give the PIN of an order back to the stock. Only a reserved one, because the customer has never seen it. A card in
     * Robux stays with its order, because the stock does not sell such cards.
     */
    public function release(Order $order): void
    {
        $order->pinCode()
            ->where('status', PinCodeStatus::Reserved)
            ->whereNotNull('value_usd')
            ->update(['status' => PinCodeStatus::Available, 'order_id' => null]);
    }

    public function countAvailable(int $valueUsd): int
    {
        return PinCode::where('status', PinCodeStatus::Available)->where('value_usd', $valueUsd)->count();
    }

    /**
     * How many PINs can be sold, for every value that the shop has a package for. A value without PINs counts as 0.
     *
     * @return list<array{value_usd: int, available: int}>
     */
    public function counts(): array
    {
        $available = PinCode::where('status', PinCodeStatus::Available)
            ->groupBy('value_usd')
            ->selectRaw('value_usd, COUNT(*) AS available')
            ->get()
            ->mapWithKeys(fn (PinCode $row): array => [(int) $row->value_usd => (int) $row->getAttribute('available')]);

        return array_map(
            fn (int $value): array => ['value_usd' => $value, 'available' => $available[$value] ?? 0],
            $this->values(),
        );
    }

    /**
     * The values with fewer available PINs than the threshold.
     *
     * @return list<array{value_usd: int, available: int}>
     */
    public function lowStockAlert(int $threshold = self::LOW_STOCK_THRESHOLD): array
    {
        return array_values(array_filter(
            $this->counts(),
            fn (array $count): bool => $count['available'] < $threshold,
        ));
    }

    /**
     * The values of all active Roblox packages, smallest first.
     *
     * @return list<int>
     */
    public function values(): array
    {
        return Package::where('is_active', true)
            ->whereHas('game', fn (Builder $game): Builder => $game->where('slug', Game::ROBLOX))
            ->get()
            ->map($this->valueOf(...))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function lock(PinCode $pin): PinCode
    {
        return PinCode::whereKey($pin->id)->lockForUpdate()->firstOrFail();
    }
}
