<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\AdminAlert;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Exceptions\SupplierNotFoundException;
use App\Jobs\CheckSupplierBalanceJob;
use App\Jobs\NotifyAdminJob;
use App\Models\AdminAuditLog;
use App\Models\Supplier;
use App\Services\Alerts\InventoryAlertService;
use App\Services\Suppliers\GameCoreService;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Our money at the suppliers. Without it, customers cannot buy, so the admin hears early that a wallet runs empty.
 *
 * GameCore documents no way to ask for the balance. So the admin enters it after every top-up, and we subtract what each order costs.
 * When GameCore refuses an order because the money is not enough, it names the balance, and that number replaces ours.
 */
class SupplierBalanceService
{
    public function __construct(
        private readonly SupplierStockReader $reader,
        private readonly InventoryAlertService $alerts,
    ) {}

    /**
     * For the scheduler. It only queues, because a request in there would make the payment checks wait.
     */
    public function dispatchChecks(): void
    {
        Supplier::orderBy('id')->pluck('code')
            ->filter($this->reader->isConfigured(...))
            ->each(fn (string $code) => CheckSupplierBalanceJob::dispatch($code));
    }

    /**
     * Ask the supplier, save the balance and tell the admin when it is low or back again. When the supplier does not answer,
     * the old balance stays, and the stock check already tells the admin that the API does not work.
     */
    public function check(string $code): void
    {
        $supplier = Supplier::where('code', $code)->first();

        if ($supplier === null || $this->reader->obstacle($code) !== null) {
            return;
        }
        if ($this->isCounted($code)) {
            if ($supplier->balance_usd !== null) {
                $this->alerts->recordBalance($supplier, $this->limitOf($supplier));
            }

            return;
        }

        try {
            $balance = $this->reader->balance($code);
        } catch (SupplierException $e) {
            Log::warning('supplier.balance_unknown', ['supplier' => $code, 'error' => SecretRedactor::redact($e->getMessage())]);

            return;
        }

        $supplier->update(['balance_usd' => $balance, 'balance_checked_at' => now()]);
        $this->alerts->recordBalance($supplier, $this->limitOf($supplier));
    }

    /**
     * A customer wants a package that costs more than we have at the supplier. At most one message per hour, because every
     * customer runs into the same problem.
     */
    public function reportTooLow(string $code, string $balance, float $needed): void
    {
        if (! Cache::add("{$code}.low_balance", true, now()->addHour())) {
            return;
        }

        NotifyAdminJob::dispatch(AdminAlert::LowSupplierBalance, [
            'supplier' => $code,
            'balance' => "{$balance} USD",
            'needed' => "{$needed} USD",
        ]);
        CheckSupplierBalanceJob::dispatch($code);
    }

    /**
     * For a balance that we count ourselves. Before the customer pays, and without a request.
     *
     * @throws PermanentSupplierException
     */
    public function assertEnough(string $code, float $needed): void
    {
        $balance = Supplier::where('code', $code)->value('balance_usd');

        if ($balance !== null && (float) $balance >= $needed) {
            return;
        }

        $this->reportTooLow($code, $balance ?? '?', $needed);

        throw new PermanentSupplierException(
            'UNKNOWN: our balance at '.$code.' is '.($balance === null ? 'not entered in the admin panel' : "{$balance} USD").", but {$needed} USD are needed.",
        );
    }

    /**
     * An order was accepted. Two workers can hear that about the same order, and it only counts once.
     *
     * shortcut: the money of a failed order comes back at GameCore, but not here, so our number can be too low. Add it when failed
     * orders are more than a rare case.
     */
    public function spend(string $code, string $supplierRef, float $amount): void
    {
        // The order is already placed, so a problem here must not stop or repeat it.
        rescue(function () use ($code, $supplierRef, $amount): void {
            if (Cache::add("{$code}.spent.{$supplierRef}", true, now()->addDay())) {
                Supplier::where('code', $code)->whereNotNull('balance_usd')->decrement('balance_usd', $amount);
            }
        });
    }

    /**
     * The supplier has refused an order, because our money there is not enough.
     *
     * @param  string  $balance  what the supplier says that we have
     */
    public function correct(string $code, string $balance, float $needed): void
    {
        Supplier::where('code', $code)->update(['balance_usd' => $balance, 'balance_checked_at' => now()]);
        $this->reportTooLow($code, $balance, $needed);
    }

    /**
     * The admin has added money, or has read the balance in the account at the supplier.
     *
     * @return array<string, mixed>
     *
     * @throws SupplierNotFoundException
     * @throws ValidationException for a supplier that tells us its balance
     */
    public function setBalance(string $code, string $balanceUsd, int $adminId): array
    {
        if (! $this->isCounted($code)) {
            throw ValidationException::withMessages(['balance_usd' => 'This supplier tells us the balance itself.']);
        }

        return DB::transaction(function () use ($code, $balanceUsd, $adminId): array {
            $supplier = Supplier::where('code', $code)->lockForUpdate()->first() ?? throw new SupplierNotFoundException;
            $before = ['balance_usd' => $supplier->balance_usd];
            $supplier->update(['balance_usd' => $balanceUsd, 'balance_checked_at' => now()]);
            AdminAuditLog::record('supplier.balance_entered', $supplier, $before, ['balance_usd' => $supplier->balance_usd], $adminId);
            $this->alerts->recordBalance($supplier, $this->limitOf($supplier));

            return $this->present($supplier);
        });
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SupplierNotFoundException
     */
    public function setLimit(string $code, string $limitUsd, int $adminId): array
    {
        return DB::transaction(function () use ($code, $limitUsd, $adminId): array {
            $supplier = Supplier::where('code', $code)->lockForUpdate()->first() ?? throw new SupplierNotFoundException;
            $before = ['low_balance_usd' => $supplier->low_balance_usd];
            $supplier->update(['low_balance_usd' => $limitUsd]);
            AdminAuditLog::record('supplier.balance_limit', $supplier, $before, ['low_balance_usd' => $supplier->low_balance_usd], $adminId);

            if ($supplier->balance_usd !== null) {
                $this->alerts->recordBalance($supplier, $this->limitOf($supplier), hasNewLimit: true);
            }

            return $this->present($supplier);
        });
    }

    /**
     * @return array{balance_usd: string|null, checked_at: string|null, low_balance_usd: string, is_low: bool, is_counted: bool} the admin
     *                                                                                                                           enters a balance that is counted
     */
    public function present(Supplier $supplier): array
    {
        $limit = $this->limitOf($supplier);

        return [
            'balance_usd' => $supplier->balance_usd === null ? null : number_format((float) $supplier->balance_usd, 2, '.', ''),
            'checked_at' => $supplier->balance_checked_at?->toIso8601ZuluString(),
            'low_balance_usd' => number_format($limit, 2, '.', ''),
            'is_low' => $supplier->balance_usd !== null && (float) $supplier->balance_usd < $limit,
            'is_counted' => $this->isCounted($supplier->code),
        ];
    }

    /**
     * For the warning on every page of the admin panel.
     *
     * @return list<array{code: string, name: string, balance_usd: string, low_balance_usd: string}>
     */
    public function low(): array
    {
        return Supplier::whereNotNull('balance_usd')->orderBy('id')->get()
            ->map(fn (Supplier $supplier): array => [...$supplier->only(['code', 'name']), ...$this->present($supplier)])
            ->where('is_low', true)
            ->map(fn (array $supplier): array => array_diff_key($supplier, array_flip(['checked_at', 'is_low', 'is_counted'])))
            ->values()
            ->all();
    }

    private function isCounted(string $code): bool
    {
        return $code === GameCoreService::SUPPLIER;
    }

    private function limitOf(Supplier $supplier): float
    {
        return (float) ($supplier->low_balance_usd ?? config("inventory.low_balance_usd.{$supplier->code}"));
    }
}
