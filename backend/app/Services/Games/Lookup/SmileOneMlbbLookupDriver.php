<?php

declare(strict_types=1);

namespace App\Services\Games\Lookup;

use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Interfaces\GameLookupInterface;
use App\Models\Package;
use App\Services\Supplier\SmileOneProtocol;
use App\Services\Supplier\SupplierClient;
use Illuminate\Support\Facades\Log;

/**
 * Finds the name of a Mobile Legends player at Smile.one. UNVERIFIED, see SmileOneProtocol.
 *
 * Only one of the known clients reads the name, from the field `username`. No client explains the status of a player
 * that does not exist, so every status except 200 counts as "not found" and is logged.
 */
class SmileOneMlbbLookupDriver implements GameLookupInterface
{
    private const string SUPPLIER = 'smileone';

    public function __construct(
        private readonly SupplierClient $client,
        private readonly SmileOneProtocol $protocol,
    ) {}

    public function lookup(string $gameSlug, array $input): array
    {
        $answer = $this->client->post(self::SUPPLIER, '/smilecoin/api/getrole', $this->protocol->sign([
            'productid' => $this->anyProductId($gameSlug),
            'userid' => $input['user_id'],
            'zoneid' => $input['zone_id'],
        ]));

        if (! isset($answer['status'])) {
            throw new SupplierException('UNKNOWN: Smile.one answered without a status.');
        }
        if (! $this->protocol->isSuccess($answer)) {
            Log::warning('smileone.lookup.refused', ['answer' => $this->client->errorText(self::SUPPLIER, $answer)]);

            return ['valid' => false];
        }

        $name = $answer['username'] ?? null;

        // Never show a customer an account without its name, because the name is how they notice a wrong ID.
        if (! is_string($name) || trim($name) === '') {
            throw new SupplierException('UNKNOWN: Smile.one found the player, but sent no "username". Fields: '.implode(', ', array_keys($answer)));
        }

        return [
            'valid' => true,
            'ign' => trim($name),
            'user_id' => $input['user_id'],
            'zone_id' => $input['zone_id'],
            'region' => null,
        ];
    }

    /**
     * Smile.one asks for a product together with the player. Which one does not matter, so take the first package with a
     * product id of Smile.one. When another supplier delivers, put one into `backup_sku` of a package.
     */
    private function anyProductId(string $gameSlug): string
    {
        return Package::where('is_active', true)
            ->whereRelation('game', 'slug', $gameSlug)
            ->orderBy('id')
            ->get()
            ->flatMap(fn (Package $package): array => [$package->primary_sku, (string) $package->backup_sku])
            ->first(fn (string $sku): bool => ctype_digit($sku))
            ?? throw new PermanentSupplierException('UNKNOWN: no active package has a product id of Smile.one, which a player lookup needs.');
    }
}
