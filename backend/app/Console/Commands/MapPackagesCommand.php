<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Inventory\SupplierMappingService;
use Illuminate\Console\Command;

/**
 * For the packages from before the mappings existed, and after a change of a SKU in the database. It asks no supplier.
 */
class MapPackagesCommand extends Command
{
    protected $signature = 'inventory:map-packages';

    protected $description = 'Link every package to the products of the suppliers by its SKU. New links are unverified';

    public function handle(SupplierMappingService $mappings): int
    {
        foreach ($mappings->syncAll() as $supplier => $total) {
            $this->info("{$supplier}: {$total} packages");
        }

        return self::SUCCESS;
    }
}
