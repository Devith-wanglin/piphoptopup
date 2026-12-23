<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Exceptions\GameNotFoundException;
use App\Exceptions\PackageNotFoundException;
use App\Models\Game;
use App\Models\Package;
use App\Services\Payment\ExchangeRateService;

class AdminPackageService
{
    public function __construct(private readonly ExchangeRateService $exchangeRate) {}

    /**
     * List all packages of a game, inactive ones included.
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
            'game' => $game->only(['id', 'slug', 'name']),
        ];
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
            'delivery_type' => $game->slug === Game::ROBLOX ? 'pin_stock' : 'api_direct',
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
        $package = Package::find($id) ?? throw new PackageNotFoundException;
        $package->update($this->toColumns($data));

        return $this->present($package);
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
