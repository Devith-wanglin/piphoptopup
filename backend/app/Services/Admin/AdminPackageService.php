<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\RobuxRoute;
use App\Exceptions\GameNotFoundException;
use App\Exceptions\PackageNotFoundException;
use App\Models\Game;
use App\Models\Package;
use App\Services\Inventory\SupplierMappingService;
use App\Services\Payment\ExchangeRateService;
use App\Services\Roblox\RobuxRouteService;
use App\Services\Suppliers\TopixCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdminPackageService
{
    public function __construct(
        private readonly ExchangeRateService $exchangeRate,
        private readonly SupplierMappingService $mappings,
        private readonly RobuxRouteService $routes,
    ) {}

    /**
     * List all packages of a game, inactive ones included. Only Roblox has `robux_paused`, and `paused_routes` for all routes.
     *
     * @return array{data: list<array<string, mixed>>, game: array<string, mixed>}
     *
     * @throws GameNotFoundException
     */
    public function listForGame(string $slug): array
    {
        $game = Game::where('slug', $slug)->first() ?? throw new GameNotFoundException;

        return [
            'data' => $game->packages()->orderBy('id')->get()->map($this->present(...))->all(),
            'game' => [
                ...$game->only(['id', 'slug', 'name']),
                ...($slug === Game::ROBLOX ? ['robux_paused' => $game->robux_paused, 'paused_routes' => $this->routes->paused($game)] : []),
            ],
        ];
    }

    /**
     * Stop the sale of Robux by Instant Transfer for a while, or start it again. Gift cards stay on sale, and the other routes
     * have a switch of their own, see AdminRobuxRouteService.
     *
     * The packages stay as they are, so a package that an admin has switched off is still off after the start. But when
     * all of them are off, there would be nothing to sell. So the start then switches all of them on.
     *
     * @return array{robux_paused: bool}
     *
     * @throws GameNotFoundException
     */
    public function pauseRobux(bool $isPaused, int $adminId): array
    {
        $roblox = Game::where('slug', Game::ROBLOX)->first() ?? throw new GameNotFoundException;

        $activated = DB::transaction(function () use ($roblox, $isPaused): int {
            $roblox->update(['robux_paused' => $isPaused]);

            return $isPaused ? 0 : $this->activateRobuxIfNoneIs($roblox);
        });
        Log::info('admin.robux.paused', [
            'robux_paused' => $isPaused,
            'activated_packages' => $activated,
            'admin_id' => $adminId,
        ]);

        return $roblox->only(['robux_paused']);
    }

    /**
     * @return int how many packages were switched on
     */
    private function activateRobuxIfNoneIs(Game $roblox): int
    {
        $robux = $roblox->packages->filter(fn (Package $package): bool => TopixCatalog::isRobux($package->primary_sku));

        return $robux->contains('is_active', true)
            ? 0
            : $roblox->packages()->whereKey($robux->modelKeys())->update(['is_active' => true]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws GameNotFoundException
     */
    public function create(array $data): array
    {
        $game = Game::find($data['game_id']) ?? throw new GameNotFoundException;

        return DB::transaction(function () use ($game, $data): array {
            $package = $game->packages()->create([
                'is_active' => true,
                ...$this->toColumns($data),
                'delivery_type' => $this->deliveryType($game, $data['primary_sku']),
            ]);
            $this->mappings->syncPackage($package);

            return $this->present($package);
        }, SupplierMappingService::ATTEMPTS);
    }

    /**
     * Orders keep the price and the cost they were created with, so a new price only affects new orders.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws PackageNotFoundException
     */
    public function update(string $id, array $data): array
    {
        return DB::transaction(function () use ($id, $data): array {
            $package = Package::with('game')->lockForUpdate()->find($id) ?? throw new PackageNotFoundException;
            $package->fill($this->toColumns($data));
            $package->delivery_type = $this->deliveryType($package->game, $package->primary_sku);
            $package->save();
            $this->mappings->syncPackage($package);

            return $this->present($package);
        }, SupplierMappingService::ATTEMPTS);
    }

    /**
     * For Roblox, the SKU decides: Robux go to the account of the player, and everything else is a gift card.
     */
    private function deliveryType(Game $game, string $sku): string
    {
        return $game->slug === Game::ROBLOX && RobuxRoute::ofSku($sku) === null ? Package::GIFT_CARD : Package::TOP_UP;
    }

    /**
     * The API says sell_price_usd where the table says sell_price.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function toColumns(array $data): array
    {
        if (isset($data['sell_price_usd'])) {
            $data['sell_price'] = $data['sell_price_usd'];
            unset($data['sell_price_usd']);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Package $package): array
    {
        return [
            'id' => $package->id,
            'game_id' => $package->game_id,
            'name' => $package->name,
            'primary_sku' => $package->primary_sku,
            'backup_sku' => $package->backup_sku,
            'delivery_type' => $package->delivery_type,
            'cost_price' => $package->cost_price,
            'sell_price_usd' => $package->sell_price,
            'sell_price_khr' => $this->exchangeRate->usdToKhr($package->sell_price),
            'badge_note' => $package->badge_note,
            'is_active' => $package->is_active,
        ];
    }
}
