<?php

declare(strict_types=1);

namespace App\Services\Roblox;

use App\Exceptions\GamepassNotUsableException;
use App\Exceptions\LookupUnavailableException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Checks the gamepass of a customer with the public API of Roblox, which needs no key.
 */
class GamepassService
{
    private const string URL = 'https://apis.roblox.com/game-passes/v1/game-passes';

    private const int TIMEOUT_SECONDS = 5;

    private const int NOT_FOUND = 404;

    /**
     * Before the payment. A seller buys only a gamepass that is for sale at exactly this price, and Roblox pays its owner.
     *
     * @throws GamepassNotUsableException
     * @throws LookupUnavailableException when Roblox does not answer
     */
    public function assertUsable(string $gamepassId, int $ownerId, int $priceRobux): void
    {
        $gamepass = config('services.roblox.lookup_driver') === 'mock'
            ? $this->invent($gamepassId, $ownerId, $priceRobux)
            : $this->find($gamepassId);
        $owner = $gamepass['Creator'] ?? [];

        if ($gamepass === null) {
            throw GamepassNotUsableException::notFound();
        }
        // The gamepass of a group would pay the group.
        if (($owner['CreatorType'] ?? null) !== 'User' || ($owner['CreatorTargetId'] ?? null) !== $ownerId) {
            throw GamepassNotUsableException::notOwned();
        }
        if (($gamepass['IsForSale'] ?? null) !== true) {
            throw GamepassNotUsableException::notForSale();
        }
        if (($gamepass['PriceInRobux'] ?? null) !== $priceRobux) {
            throw GamepassNotUsableException::wrongPrice($priceRobux);
        }
    }

    /**
     * Not from a cache, because the customer repairs the gamepass and tries again at once.
     *
     * @return array<string, mixed>|null null when there is no such gamepass
     *
     * @throws LookupUnavailableException
     */
    private function find(string $id): ?array
    {
        try {
            $answer = Http::acceptJson()->timeout(self::TIMEOUT_SECONDS)->get(self::URL.'/'.rawurlencode($id).'/product-info');

            if ($answer->status() === self::NOT_FOUND) {
                return null;
            }

            $gamepass = $answer->throw()->json();

            return is_array($gamepass) ? $gamepass : throw new RuntimeException('Roblox answered without a gamepass.');
        } catch (Throwable $e) {
            report($e);

            throw new LookupUnavailableException($e);
        }
    }

    /**
     * Mock mode has no way to the internet. Every gamepass is right, except the IDs 1 to 4 for the four problems.
     *
     * @return array<string, mixed>|null
     */
    private function invent(string $id, int $ownerId, int $priceRobux): ?array
    {
        return $id === '1' ? null : [
            'Creator' => ['CreatorType' => 'User', 'CreatorTargetId' => $id === '2' ? 0 : $ownerId],
            'IsForSale' => $id !== '3',
            'PriceInRobux' => $id === '4' ? $priceRobux + 1 : $priceRobux,
        ];
    }
}
