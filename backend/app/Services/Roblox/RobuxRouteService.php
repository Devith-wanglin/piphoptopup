<?php

declare(strict_types=1);

namespace App\Services\Roblox;

use App\Enums\RobuxRoute;
use App\Models\Game;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Suppliers\TopixService;

/**
 * Which routes of Robux customers can buy. The owner starts and stops every route in the admin panel.
 */
class RobuxRouteService
{
    /**
     * @param  iterable<Package>  $activePackages
     * @return list<RobuxRoute> the routes that nobody has stopped and that have a package
     */
    public function onSale(Game $roblox, iterable $activePackages): array
    {
        $offered = collect($activePackages)->map(fn (Package $package): ?RobuxRoute => RobuxRoute::ofSku($package->primary_sku));
        $paused = $this->paused($roblox);

        return array_values(array_filter(
            RobuxRoute::cases(),
            fn (RobuxRoute $route): bool => ! in_array($route, $paused, true) && $offered->containsStrict($route),
        ));
    }

    /**
     * Whether Topix delivers Robux instead of Limblox. It only has the packages of Instant Transfer.
     */
    public static function isWithTopix(): bool
    {
        // An empty ROBLOX_SUPPLIER_DRIVER means the same as SUPPLIER_DRIVER, see SmileOneService::supplierNameFor().
        return (config('services.roblox.supplier_driver') ?: config('services.supplier.driver')) === TopixService::SUPPLIER;
    }

    /**
     * @return list<RobuxRoute> the routes that an admin has stopped, or that nobody can deliver
     */
    public function paused(Game $roblox): array
    {
        $running = self::isWithTopix() ? collect() : SupplierProduct::where('is_shared_pool', true)->where('is_paused', false)->pluck('product_code');

        return array_values(array_filter(RobuxRoute::cases(), fn (RobuxRoute $route): bool => $route === RobuxRoute::Instant
            ? $roblox->robux_paused
            : ! $running->contains($route->value)));
    }
}
