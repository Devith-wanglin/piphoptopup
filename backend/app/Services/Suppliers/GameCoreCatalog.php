<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\MappingState;
use App\Enums\RobuxRoute;
use App\Enums\StockStatus;
use App\Exceptions\SupplierException;
use App\Models\Package;
use App\Models\PackageSupplierMapping;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Roblox\PinStockService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which products of Nexus we sell. An admin links a package to one of them: `backup_sku` of the package is then
 * `gamecore:<product id>`, such as `gamecore:roblox:robux-username:400`. The ID names the kind and the amount, and both must be those of
 * the package, or the link does not count. So a wrong link can never deliver another amount.
 *
 * A new product is paused. It is only sold after an admin has started it, which also verifies its mapping.
 */
class GameCoreCatalog
{
    /**
     * Robux that go to an account by its username.
     */
    public const string TOP_UP = 'top_up';

    /**
     * A gift card with a code.
     */
    public const string CARD = 'card';

    /**
     * The categories at Nexus. The ID of a product is its category, a colon and the amount of Robux: `roblox:robux-code:800`. We save it
     * as the `product_code`.
     */
    public const array CATEGORIES = [self::TOP_UP => 'roblox:robux-username', self::CARD => 'roblox:robux-code'];

    /**
     * Nexus sells Robux by username only through its old API: version 3 answers 404 for them (a real answer of 3 January 2027). A product
     * must be read and ordered through the same version. Orders, the balance and webhooks are the same in both.
     */
    private const string OLD_API = '/api/v1';

    private const string API = '/api/v3';

    private const string LINK_PREFIX = 'gamecore:';

    /**
     * What the ID or the label of the only field says that we can fill in. On 3 January 2027 it was `playerId` with the label "Roblox
     * username", but the old API can change the ID at any time.
     */
    private const string USERNAME = '/user[ _-]?name|nick/i';

    public function __construct(
        private readonly GameCoreService $gamecore,
        private readonly PinStockService $pins,
    ) {}

    /**
     * @param  string  $id  of a product or of a category
     */
    public static function apiOf(string $id): string
    {
        return str_starts_with($id, self::CATEGORIES[self::TOP_UP]) ? self::OLD_API : self::API;
    }

    public static function linkTo(string $productId): string
    {
        return self::LINK_PREFIX.$productId;
    }

    /**
     * @return string|null the product ID at Nexus, or null when the package has no link
     */
    public static function linkOf(Package $package): ?string
    {
        $link = (string) $package->backup_sku;
        $id = str_starts_with($link, self::LINK_PREFIX) ? substr($link, strlen(self::LINK_PREFIX)) : '';

        return self::read($id) === null ? null : $id;
    }

    /**
     * What a customer gets for this package, written like describe() writes it for a product. Null when Nexus cannot have it.
     */
    public static function amountOf(Package $package): ?string
    {
        if (! $package->isGiftCard()) {
            $robux = RobuxRoute::ofSku($package->primary_sku) === RobuxRoute::Instant ? RobuxRoute::robuxIn($package->primary_sku) : null;

            return $robux === null ? null : "{$robux} ROBUX";
        }

        // We do not sell the cards in USD that Nexus has in other categories. RBX-PIN-10 comes from our own stock.
        return preg_match('/^RBX-PIN-([1-9]\d*) Robux$/D', $package->primary_sku, $match) === 1 ? "{$match[1]} ROBUX" : null;
    }

    /**
     * What we have to know about a product before we can sell it.
     *
     * @param  array<string, mixed>  $product  as in the answer of Nexus
     * @return array{kind: string|null, amount: string|null, username_field: string|null, regions: list<string>, problem: string|null} without
     *                                                                                                                                 a kind, we cannot order it, and `problem` says why
     */
    public static function describe(array $product): array
    {
        [$kind, $amount] = self::read((string) ($product['id'] ?? '')) ?? [null, null];
        $fields = is_array($product['deliveryData'] ?? null) ? $product['deliveryData'] : [];
        $required = array_values(array_filter($fields, fn (mixed $field): bool => is_array($field) && ($field['required'] ?? false) === true));
        $field = $kind === self::TOP_UP && count($required) === 1 ? self::usernameField($required[0]) : null;
        $problem = match (true) {
            $kind === null, ! self::sellsOne($product['amountType'] ?? null) => 'amount',
            ! in_array($product['type'] ?? null, $kind === self::CARD ? ['gift_card', 'cdkey'] : ['topup'], true) => 'delivery_type',
            $kind === self::CARD ? $required !== [] : $field === null => 'fields',
            default => null,
        };

        return [
            'kind' => $problem === null ? $kind : null,
            'amount' => $amount,
            'username_field' => $problem === null ? $field : null,
            'regions' => self::regionsOf($product['metadata']['region'] ?? null),
            'problem' => $problem,
        ];
    }

    /**
     * The product that a package is linked to, when it is of the same kind and amount.
     */
    public static function linkedProduct(Package $package): ?SupplierProduct
    {
        $id = self::linkOf($package);
        $product = $id === null ? null : SupplierProduct::where('product_code', $id)
            ->whereRelation('supplier', 'code', GameCoreService::SUPPLIER)
            ->first();

        return $product !== null && self::fits($product, $package) ? $product : null;
    }

    /**
     * The products that Nexus delivers for these packages, sold out or not. An admin has started them.
     *
     * @param  iterable<Package>  $packages
     * @return array<int, SupplierProduct> by the ID of the package
     */
    public function started(iterable $packages): array
    {
        $linked = GameCoreService::isEnabled()
            ? collect($packages)->filter(fn (Package $package): bool => self::linkOf($package) !== null)->keyBy('id')
            : new Collection;

        return $linked->isEmpty() ? [] : PackageSupplierMapping::with('product')
            ->whereIn('package_id', $linked->keys())
            ->where('state', MappingState::Verified)
            ->whereRelation('supplier', 'code', GameCoreService::SUPPLIER)
            ->whereRelation('product', 'is_paused', false)
            ->get()
            ->filter(fn (PackageSupplierMapping $mapping): bool => self::fits($mapping->product, $linked[$mapping->package_id]))
            ->mapWithKeys(fn (PackageSupplierMapping $mapping): array => [$mapping->package_id => $mapping->product])
            ->all();
    }

    /**
     * Those of started() that can be bought now and without a loss, after our last check. It asks nobody.
     *
     * @param  iterable<Package>  $packages
     * @return array<int, SupplierProduct> by the ID of the package
     */
    public function offers(iterable $packages): array
    {
        $prices = collect($packages)->pluck('sell_price', 'id');

        return array_filter(
            $this->started($packages),
            fn (SupplierProduct $product, int $packageId): bool => $product->stock_status === StockStatus::InStock
                && $product->isFresh((int) config('inventory.suppliers.gamecore.fresh'))
                && $product->cost_usd !== null
                && (float) $product->cost_usd <= (float) $prices[$packageId],
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The linked gift cards that nobody can deliver now, so customers must not see them. Before the start, a card in Robux still comes
     * from Topix, unless Topix does not list it, and a card in USD comes from our own stock.
     *
     * @param  iterable<Package>  $packages
     * @return list<int> the IDs of the packages
     */
    public function undeliverableCards(iterable $packages): array
    {
        $cards = collect($packages)->filter(fn (Package $package): bool => $package->isGiftCard() && self::linkOf($package) !== null);

        if ($cards->isEmpty()) {
            return [];
        }

        $started = $this->started($cards);
        $offers = $this->offers($cards);
        $notAtTopix = PackageSupplierMapping::whereIn('package_id', $cards->pluck('id'))
            ->whereRelation('supplier', 'code', TopixService::SUPPLIER)
            ->whereRelation('product', 'stock_status', StockStatus::OutOfStock)
            ->pluck('package_id');

        return $cards->reject(fn (Package $card): bool => isset($offers[$card->id])
            || (! isset($started[$card->id]) && TopixCatalog::isGiftCard($card->primary_sku) && ! $notAtTopix->contains($card->id))
            || $this->pins->countAvailable($this->pins->valueOf($card) ?? 0) > 0)->pluck('id')->values()->all();
    }

    public function isStarted(Package $package): bool
    {
        return $this->started([$package]) !== [];
    }

    public function offerOf(Package $package): ?SupplierProduct
    {
        return $this->offers([$package])[$package->id] ?? null;
    }

    /**
     * Read both categories, so that an admin can link their products. New products are paused. The stock and the price of a linked
     * product stay as they are, because StockSyncService checks them and sends the alerts.
     *
     * @return int how many products Nexus has listed
     *
     * @throws SupplierException
     */
    public function sync(): int
    {
        // Before the transaction, so that no lock waits for the network.
        $products = collect(self::CATEGORIES)
            ->flatMap(fn (string $category): array => $this->gamecore->products($category))
            ->filter(fn (array $product): bool => is_string($product['id'] ?? null) && is_string($product['name'] ?? null))
            ->keyBy('id');

        if ($products->isEmpty()) {
            throw new SupplierException('UNKNOWN: Nexus lists no Robux by username and no gift cards for our shop. Look at the filter rules of the shop in its Control Panel.');
        }

        // Not in a migration: until Nexus is used, an older version of this app must not find a supplier that it does not know.
        $supplier = Supplier::updateOrCreate(['code' => GameCoreService::SUPPLIER], ['name' => GameCoreService::NAME]);

        DB::transaction(function () use ($supplier, $products): void {
            SupplierProduct::insertOrIgnore($products->keys()->map(fn (string $code): array => [
                'supplier_id' => $supplier->id, 'product_code' => $code, 'is_paused' => true, 'created_at' => now(), 'updated_at' => now(),
            ])->all());

            foreach (SupplierProduct::whereBelongsTo($supplier)->withExists('mappings')->orderBy('id')->get() as $row) {
                $product = $products->get($row->product_code);

                if ($product !== null) {
                    $row->fill(['name' => mb_substr($product['name'], 0, 255), 'details' => self::describe($product)]);
                }
                if (! $row->getAttribute('mappings_exists')) {
                    $price = self::priceOf($product ?? []);
                    $row->fill([
                        'stock_status' => $price === null ? StockStatus::OutOfStock : StockStatus::InStock,
                        'stock_reason' => $price === null ? 'not_listed' : 'listed',
                        'cost_usd' => $price,
                        'observed_at' => now(),
                        'attempted_at' => now(),
                    ]);
                }
                $row->save();
            }
        }, 3);

        return $products->count();
    }

    /**
     * Our price in USD, with every fee already in it.
     *
     * @param  array<string, mixed>  $product
     */
    public static function priceOf(array $product): ?float
    {
        $price = $product['price'] ?? null;

        return is_numeric($price) && $price > 0 ? (float) $price : null;
    }

    private static function fits(SupplierProduct $product, Package $package): bool
    {
        $amount = self::amountOf($package);

        return $amount !== null
            && ($product->details['amount'] ?? null) === $amount
            && ($product->details['kind'] ?? null) === ($package->isGiftCard() ? self::CARD : self::TOP_UP);
    }

    /**
     * @return array{string, string}|null the kind and the amount that the ID of a product names
     */
    private static function read(string $productId): ?array
    {
        $kind = preg_match('/^(.+):([1-9]\d{0,8})$/D', $productId, $match) === 1 ? array_search($match[1], self::CATEGORIES, true) : false;

        return $kind === false ? null : [$kind, "{$match[2]} ROBUX"];
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function usernameField(array $field): ?string
    {
        $id = is_string($field['id'] ?? null) ? $field['id'] : '';
        $label = is_string($field['label'] ?? null) ? $field['label'] : '';

        return ($field['type'] ?? null) === 'text' && preg_match('/^[\w-]{1,30}$/D', $id) === 1 && preg_match(self::USERNAME, "{$id} {$label}") === 1
            ? $id
            : null;
    }

    /**
     * Each of our orders buys the amount 1.
     */
    private static function sellsOne(mixed $rule): bool
    {
        return match (is_array($rule) ? $rule['type'] ?? null : null) {
            'one' => true,
            'multiple' => ($rule['min'] ?? 1) <= 1 && ($rule['max'] ?? 1) >= 1,
            default => false,
        };
    }

    /**
     * @return list<string>
     */
    private static function regionsOf(mixed $region): array
    {
        if (! is_array($region)) {
            return [];
        }
        if (($region['global'] ?? false) === true) {
            return ['global'];
        }

        return array_values(array_filter((array) (($region['countries'] ?? []) ?: ($region['regions'] ?? [])), is_string(...)));
    }
}
