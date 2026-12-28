<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\MappingState;
use App\Enums\StockStatus;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Inventory\SupplierMappingService;

/**
 * Makes mappings ready for the sellability guard and sets the stock that the guard reads.
 */
trait GuardsStock
{
    private function verifyMapping(Package $package, string $supplier): PackageSupplierMapping
    {
        $this->app->make(SupplierMappingService::class)->syncPackage($package);
        $mapping = $package->supplierMappings()->whereRelation('supplier', 'code', $supplier)->sole();
        $mapping->update([
            'state' => MappingState::Verified,
            'verified_at' => now(),
            'verified_by' => User::where('role', 'admin')->value('id'),
        ]);

        return $mapping->fresh();
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function setStock(string $productCode, StockStatus $status, ?string $reason = null, array $changes = []): SupplierProduct
    {
        $product = SupplierProduct::where('product_code', $productCode)->firstOrFail();
        $product->fill(['stock_status' => $status, 'stock_reason' => $reason, ...$changes]);
        $product->observed_at = array_key_exists('observed_at', $changes) ? $changes['observed_at'] : now();
        $product->attempted_at = array_key_exists('attempted_at', $changes) ? $changes['attempted_at'] : now();
        $product->save();

        return $product;
    }
}
