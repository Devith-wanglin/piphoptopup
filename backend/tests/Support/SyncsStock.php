<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\StockStatus;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Services\Inventory\StockSyncService;
use App\Services\Inventory\SupplierMappingService;

/**
 * Needs FakesTopix and FakesLimblox. The jobs run at once, because the queue of the tests is `sync`.
 */
trait SyncsStock
{
    /**
     * @param  list<string>  $skus
     * @return list<Package>
     */
    private function mapped(array $skus): array
    {
        return array_map(function (string $sku): Package {
            $package = $this->topixPackage($sku);
            $this->app->make(SupplierMappingService::class)->syncPackage($package);

            return $package;
        }, $skus);
    }

    private function sync(): StockSyncService
    {
        return $this->app->make(StockSyncService::class);
    }

    private function dispatchDue(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->sync()->dispatchDue();
        }
    }

    private function product(string $code): SupplierProduct
    {
        return SupplierProduct::where('product_code', $code)->sole();
    }

    /**
     * @return array{StockStatus, string|null}
     */
    private function stockOf(string $code): array
    {
        $product = $this->product($code);

        return [$product->stock_status, $product->stock_reason];
    }

    private function lastRun(string $scope): SupplierSyncRun
    {
        return SupplierSyncRun::where('scope', $scope)->latest('id')->firstOrFail();
    }
}
