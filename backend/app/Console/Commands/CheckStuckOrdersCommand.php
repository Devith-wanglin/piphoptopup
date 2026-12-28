<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Alerts\InventoryAlertService;
use Illuminate\Console\Command;

class CheckStuckOrdersCommand extends Command
{
    protected $signature = 'alerts:check-stuck-orders';

    protected $description = 'Open an alert for every paid order that has waited too long for its supplier';

    public function handle(InventoryAlertService $alerts): int
    {
        $this->info('Waiting orders: '.$alerts->checkStuckOrders());

        return self::SUCCESS;
    }
}
