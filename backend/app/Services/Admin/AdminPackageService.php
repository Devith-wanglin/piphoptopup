<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Exceptions\GameNotFoundException;
use App\Exceptions\PackageNotFoundException;
use App\Models\Game;
use App\Models\Package;
use App\Services\Payment\ExchangeRateService;
use App\Services\Suppliers\TopixCatalog;
use Illuminate\Support\Facades\Log;

class AdminPackageService
{
    public function __construct(private readonly ExchangeRateService $exchangeRate) {}

    /**
     * List all packages of a game, inactive ones included. Only Roblox has `robux_paused`.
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
            'game' => $game->only(['id', 'slug', 'name', ...($slug === Game::ROBLOX ? ['robux_paused'] : [])]),
        ];
    }

    /**
     * Stop the sale of Robux for a while, or start it again. The packages stay as they are, and gift cards stay on sale.
     *
     * @return array{robux_paused: bool}
     *
     * @throws GameNotFoundException
     */
    public function pauseRobux(bool $isPaused, int $adminId): array
    {
        $roblox = Game::where('slug', Game::ROBLOX)->first() ?? throw new GameNotFoundException;
        $roblox->update(['robux_paused' => $isPaused]);
        Log::info('admin.robux.paused', ['robux_paused' => $isPaused, 'admin_id' => $adminId]);

        return $roblox->only(['robux_paused']);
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
        $package = $game->packages()->create([
            'is_active' => true,
            ...$this->toColumns($data),
            'delivery_type' => $this->deliveryType($game, $data['primary_sku']),
        ]);

        return $this->present($package);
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
        $package = Package::with('game')->find($id) ?? throw new PackageNotFoundException;
        $package->fill($this->toColumns($data));
        $package->delivery_type = $this->deliveryType($package->game, $package->primary_sku);
        $package->save();

        return $this->present($package);
    }

    /**
     * For Roblox, the SKU decides: Robux go to the account of the player, and everything else is a gift card.
     */
    private function deliveryType(Game $game, string $sku): string
    {
        return $game->slug === Game::ROBLOX && ! TopixCatalog::isRobux($sku) ? Package::GIFT_CARD : Package::TOP_UP;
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
