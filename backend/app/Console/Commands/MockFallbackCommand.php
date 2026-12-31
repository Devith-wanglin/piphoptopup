<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Inventory\StockSyncService;
use App\Services\Inventory\SupplierStockReader;
use App\Services\Suppliers\GameCoreCatalog;
use App\Support\ServiceMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Shows in mock mode how GameCore steps in for LimbLox. The queue worker checks the stock some seconds later, and the result counts for
 * 5 minutes. Run it again to see it longer.
 */
class MockFallbackCommand extends Command
{
    protected $signature = 'gamecore:mock-fallback {state=on : on lets the mock of LimbLox run out of Robux, off ends that}';

    protected $description = 'Mock mode only: try out the fallback from LimbLox to GameCore';

    public function handle(GameCoreCatalog $catalog, StockSyncService $sync): int
    {
        if (! ServiceMode::isMock()) {
            $this->error('This only works with SERVICE_MODE=mock.');

            return self::FAILURE;
        }

        $isOn = $this->argument('state') !== 'off';
        $isOn ? Cache::forever(SupplierStockReader::MOCK_SOLD_OUT, true) : Cache::forget(SupplierStockReader::MOCK_SOLD_OUT);
        $catalog->sync();
        $sync->dispatchDue();
        $this->info($isOn ? 'LimbLox has 0 Robux now.' : 'LimbLox has Robux again.');
        $this->line('Link and start the products of GameCore on /admin/packages?game=roblox first.');

        return self::SUCCESS;
    }
}
