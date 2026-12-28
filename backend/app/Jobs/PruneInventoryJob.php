<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Inventory\StockSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PruneInventoryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 15;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(StockSyncService $sync): void
    {
        $sync->prune();
    }
}
