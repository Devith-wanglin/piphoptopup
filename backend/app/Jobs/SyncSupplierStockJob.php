<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Inventory\StockSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One question to one supplier. On `low`, so that the only worker takes paid orders and alerts first.
 */
class SyncSupplierStockJob implements ShouldQueue
{
    use Queueable;

    /**
     * The scheduler asks again, see StockSyncService::dispatchDue().
     */
    public int $tries = 1;

    /**
     * The request itself ends after 10 seconds. A paid order must not wait longer than this.
     */
    public int $timeout = 15;

    public function __construct(public int $runId)
    {
        $this->onQueue('low');
    }

    public function handle(StockSyncService $sync): void
    {
        $sync->run($this->runId);
    }

    public function failed(): void
    {
        app(StockSyncService::class)->abandon($this->runId);
    }
}
