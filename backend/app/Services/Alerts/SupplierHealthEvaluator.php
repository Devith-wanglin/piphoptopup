<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Enums\SupplierHealth;
use App\Enums\SyncRunStatus;
use App\Models\SupplierSyncRun;
use App\Services\Suppliers\TopixService;
use Illuminate\Support\Collection;

/**
 * The health of a supplier API from its latest checks.
 */
class SupplierHealthEvaluator
{
    /**
     * So many failed checks in a row mean that the API is down, and not only slow for a moment.
     */
    public const int FAILURES_UNTIL_UNAVAILABLE = 3;

    /**
     * @param  Collection<int, SupplierSyncRun>|null  $checks  newest first
     */
    public function evaluate(string $code, ?Collection $checks = null): SupplierHealth
    {
        $checks ??= SupplierSyncRun::whereRelation('supplier', 'code', $code)
            ->whereIn('status', [SyncRunStatus::Succeeded, SyncRunStatus::Failed])
            ->latest('id')
            ->limit(20)
            ->get();
        $last = $checks->first();

        // Nobody has asked for a long time, so an old answer proves nothing. After a failure, up to an hour can pass until
        // the next question, and the supplier must not look better in the meantime.
        $minutes = (int) config("inventory.suppliers.{$code}.fresh", 5) + ($last?->status === SyncRunStatus::Failed ? 60 : 0);

        if ($last === null || $last->finished_at === null || $last->finished_at < now()->subMinutes($minutes)) {
            return SupplierHealth::Unknown;
        }

        $inARow = fn (Collection $runs): int => $runs->takeUntil(fn (SupplierSyncRun $run): bool => $run->status === SyncRunStatus::Succeeded)->count();
        // Topix gets one question at a time. The others are asked about everything at once: one bad moment must not count as three, so
        // every route of LimbLox and every category of Nexus has to fail so often.
        $failures = $code === TopixService::SUPPLIER ? $inARow($checks) : $checks->groupBy('scope')->min($inARow);

        if ($failures >= self::FAILURES_UNTIL_UNAVAILABLE || $last->error_category === 'rejected_key') {
            return SupplierHealth::Unavailable;
        }

        // One of the price lists or routes can fail while the others work.
        return $checks->unique('scope')->contains('status', SyncRunStatus::Failed) ? SupplierHealth::Degraded : SupplierHealth::Healthy;
    }
}
