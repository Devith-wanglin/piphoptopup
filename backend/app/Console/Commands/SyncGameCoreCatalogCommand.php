<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\SupplierException;
use App\Models\SupplierProduct;
use App\Services\Suppliers\GameCoreCatalog;
use App\Services\Suppliers\GameCoreService;
use App\Support\SecretRedactor;
use Illuminate\Console\Command;

/**
 * The same as the button on /admin/packages?game=roblox. It orders nothing.
 */
class SyncGameCoreCatalogCommand extends Command
{
    protected $signature = 'gamecore:sync-catalog';

    protected $description = 'Read the Roblox products of GameCore, so that an admin can link and start them. New products are paused';

    public function handle(GameCoreCatalog $catalog): int
    {
        if (! GameCoreService::isEnabled()) {
            $this->error('Set GAMECORE_ENABLED=true and GAMECORE_API_KEY first.');

            return self::FAILURE;
        }

        try {
            $total = $catalog->sync();
        } catch (SupplierException $e) {
            $this->error(SecretRedactor::redact($e->getMessage()));

            return self::FAILURE;
        }

        $this->table(
            ['Product ID', 'Name', 'Kind', 'Price (USD)', 'Regions', 'Sale', 'Problem'],
            SupplierProduct::whereRelation('supplier', 'code', GameCoreService::SUPPLIER)->orderBy('id')->get()->map(fn (SupplierProduct $product): array => [
                GameCoreCatalog::idOf($product),
                $product->name,
                $product->details['kind'] ?? '-',
                $product->cost_usd ?? '-',
                implode(', ', $product->details['regions'] ?? []),
                $product->is_paused ? 'paused' : 'started',
                $product->details['problem'] ?? '',
            ])->all(),
        );
        $this->info("GameCore lists {$total} products. Link and start them on /admin/packages?game=roblox.");

        return self::SUCCESS;
    }
}
