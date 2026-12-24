<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Finds a Mobile Legends top-up of The Nexus. Their API has no request for a single product, only lists.
 */
class TheNexusCatalog
{
    /**
     * The three parts of their store with Mobile Legends products.
     */
    private const array GAME_SLUGS = ['mobile-legends', 'mobile-legends-exclusive', 'mobile-legends-special'];

    private const string TOP_UP = 'id';

    private const int PER_PAGE = 100;

    private const int MAX_PAGES = 10;

    /**
     * A key allows 120 requests per hour, and one list needs several of them.
     */
    private const int CACHE_SECONDS = 600;

    private const array USED_KEYS = [
        'id', 'server', 'delivery_kind', 'fields', 'player_field', 'min_qty', 'servers', 'reseller_price_usd', 'stock',
    ];

    public function __construct(private readonly SupplierClient $client) {}

    /**
     * @param  string  $sku  the id of a product, or `id:name` for one server of a product with several servers
     * @return array{id: string, server: string, fields: list<array<string, mixed>>, player_field: string, price_usd: float, is_available: bool, min_quantity: int}
     *
     * @throws SupplierException
     */
    public function product(string $sku): array
    {
        [$id, $serverName] = [...explode(':', $sku, 2), null];

        if (! Str::isUuid($id)) {
            throw new PermanentSupplierException("UNKNOWN: the SKU {$sku} is not a product id of The Nexus.");
        }

        $product = $this->find($id);
        $servers = $product['servers'] ?? [];
        $server = collect($servers)->firstWhere('name', '===', $serverName);

        if ($server === null && ($servers !== [] || $serverName !== null)) {
            $names = implode(', ', array_column($servers, 'name'));

            throw new PermanentSupplierException("UNKNOWN: the SKU {$sku} must name one of the servers of this product ({$names}).");
        }

        $offer = $server ?? $product;

        if ($offer['delivery_kind'] !== self::TOP_UP || ! is_numeric($offer['reseller_price_usd'])) {
            throw new PermanentSupplierException("UNKNOWN: The Nexus product {$sku} is not a top-up with a price in USD.");
        }

        return [
            'id' => $id,
            'server' => $serverName ?? $product['server'] ?? '',
            'fields' => $offer['fields'],
            'player_field' => $offer['player_field'],
            'price_usd' => (float) $offer['reseller_price_usd'],
            // A stock of null means that it is not counted.
            'is_available' => $server === null ? ($product['stock'] ?? null) !== 0 : ($server['available'] ?? false),
            'min_quantity' => $product['min_qty'] ?? 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function find(string $id): array
    {
        foreach (self::GAME_SLUGS as $slug) {
            $products = Cache::remember("nexus.products.{$slug}", self::CACHE_SECONDS, fn (): array => $this->load($slug));

            if (isset($products[$id])) {
                return $products[$id];
            }
        }

        throw new PermanentSupplierException("UNKNOWN: The Nexus does not offer the product {$id} for Mobile Legends.");
    }

    /**
     * @return array<string, array<string, mixed>> the products by their id
     */
    private function load(string $slug): array
    {
        $products = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $answer = $this->client->get('nexus', '/products', ['game' => $slug, 'page' => $page, 'per_page' => self::PER_PAGE]);

            foreach ($answer['products'] ?? throw new SupplierException('UNKNOWN: The Nexus sent a list without products.') as $product) {
                $products[$product['id']] = Arr::only($product, self::USED_KEYS);
            }
            if (($answer['has_more'] ?? false) !== true) {
                break;
            }
        }

        return $products;
    }
}
