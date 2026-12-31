<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Inventory\SupplierBalanceService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Many orders at once need only one check after them.
 */
class CheckSupplierBalanceJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * The scheduler checks again after five minutes.
     */
    public int $tries = 1;

    public int $timeout = 15;

    /**
     * When the queue has lost the job, the next check is not stopped for long.
     */
    public int $uniqueFor = 240;

    public function __construct(public string $supplier)
    {
        // Paid orders come first.
        $this->onQueue('low');
    }

    public function uniqueId(): string
    {
        return $this->supplier;
    }

    public function handle(SupplierBalanceService $balances): void
    {
        $balances->check($this->supplier);
    }
}
