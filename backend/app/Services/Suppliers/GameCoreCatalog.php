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
use App\Support\ServiceMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which products of GameCore we sell. An admin links a package to one of them: `backup_sku` of the package is then
 * `gamecore:<product id>`. The product must have the same amount as the package, such as "400 ROBUX" or "10 USD", or the link does
 * not count. So a wrong link can never deliver another amount.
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

    private const string LINK_PREFIX = 'gamecore:';

    /**
     * The only number in the name, and its unit: "1.700 Robux", "30 AUD", "$10".
     */
    private const string AMOUNT = '/^\D*?(\$)?(\d[\d., ]*?)\s*(robux|[a-z]{3}\b)?(?!.*\d)/i';

    /**
     * The only field that we can fill in. The documentation does not name it for Roblox, and it can differ for every product.
     */
    private const string USERNAME_FIELD = '/^(?=[\w-]{1,30}$).*(user_?name|nick(name)?|login)$/i';

    public function __construct(
        private readonly GameCoreService $gamecore,
        private readonly PinStockService $pins,
    ) {}

    public static function linkTo(int $productId): string
    {
        return self::LINK_PREFIX.$productId;
    }

    /**
     * @return int|null the product ID at GameCore, or null when the package has no link
     */
    public static function linkOf(Package $package): ?int
    {
        return preg_match('/^'.self::LINK_PREFIX.'([1-9]\d{0,17})$/D', (string) $package->backup_sku, $match) === 1 ? (int) $match[1] : null;
    }

    public static function codeOf(int $productId): string
    {
        return GameCoreService::GAME.':'.$productId;
    }

    public static function idOf(SupplierProduct $product): int
    {
        return (int) substr($product->product_code, strlen(GameCoreService::GAME.':'));
    }

    /**
     * What a customer gets for this package, written like describe() writes it for a product. Null when GameCore cannot have it.
     */
    public static function amountOf(Package $package): ?string
    {
        if (! $package->isGiftCard()) {
            $robux = RobuxRoute::ofSku($package->primary_sku) === RobuxRoute::Instant ? RobuxRoute::robuxIn($package->primary_sku) : null;

            return $robux === null ? null : "{$robux} ROBUX";
        }

        // RBX-PIN-10 is a card of 10 USD. Every other card names its unit.
        return preg_match('/^RBX-PIN-([1-9]\d*)(?: (Robux|[A-Z]{3}))?$/D', $package->primary_sku, $match) === 1
            ? $match[1].' '.strtoupper($match[2] ?? 'USD')
            : null;
    }

    /**
     * What we have to know about a product before we can sell it.
     *
     * @param  array<string, mixed>  $product  as in the answer of GameCore
     * @return array{kind: string|null, amount: string|null, username_field: string|null, regions: list<string>, problem: string|null} without
     *                                                                                                                                 a kind, we cannot order it, and `problem` says why
     */
    public static function describe(array $product): array
    {
        $fields = is_array($product['deliveryDataSchema'] ?? null) ? $product['deliveryDataSchema'] : [];
        $required = array_values(array_filter($fields, fn (mixed $field): bool => is_array($field) && ($field['required'] ?? false) === true));
        $field = count($required) === 1 && ($required[0]['type'] ?? null) === 'text' && is_string($required[0]['id'] ?? null)
            && preg_match(self::USERNAME_FIELD, $required[0]['id']) === 1 ? $required[0]['id'] : null;
        $type = $product['deliveryType'] ?? null;
        $amount = self::amountIn(is_string($product['name'] ?? null) ? trim($product['name']) : '');
        $kind = match (true) {
            $type === 'gift_card' && $required === [] => self::CARD,
            $type === 'id_only' && $field !== null && str_ends_with((string) $amount, ' ROBUX') => self::TOP_UP,
            default => null,
        };
        $regions = array_map(
            fn (mixed $region): string => is_array($region) ? (string) ($region['country'] ?? $region['key'] ?? '') : '',
            is_array($product['regions'] ?? null) ? $product['regions'] : [],
        );

        return [
            'kind' => $amount === null ? null : $kind,
            'amount' => $amount,
            'username_field' => $kind === self::TOP_UP ? $field : null,
            'regions' => array_values(array_filter($regions)),
            'problem' => match (true) {
                $kind !== null && $amount !== null => null,
                ! in_array($type, ['gift_card', 'id_only'], true) => 'delivery_type',
                $amount === null => 'amount',
                default => 'fields',
            },
        ];
    }

    /**
     * The product that a package is linked to, when it is of the same kind and amount.
     */
    public static function linkedProduct(Package $package): ?SupplierProduct
    {
        $id = self::linkOf($package);
        $product = $id === null ? null : SupplierProduct::where('product_code', self::codeOf($id))
            ->whereRelation('supplier', 'code', GameCoreService::SUPPLIER)
            ->first();

        return $product !== null && self::fits($product, $package) ? $product : null;
    }

    /**
     * The products that GameCore delivers for these packages, sold out or not. An admin has started them.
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
     * from Topix, and a card in USD from our own stock.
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

        return $cards->reject(fn (Package $card): bool => isset($offers[$card->id])
            || (! isset($started[$card->id]) && TopixCatalog::isGiftCard($card->primary_sku))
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
     * Read the whole list, so that an admin can link its products. New products are paused. The stock and the price of a linked
     * product stay as they are, because StockSyncService checks them and sends the alerts.
     *
     * @return int how many products GameCore has listed
     *
     * @throws SupplierException
     */
    public function sync(): int
    {
        // Before the transaction, so that no lock waits for the network.
        $products = collect($this->gamecore->products())
            ->filter(fn (array $product): bool => is_int($product['id'] ?? null) && is_string($product['name'] ?? null))
            ->keyBy(fn (array $product): string => self::codeOf($product['id']));

        if ($products->isEmpty()) {
            throw new SupplierException('UNKNOWN: gamecore lists nothing for Roblox. Enable Roblox on the Catalog page of the partner cabinet.');
        }

        // Not in a migration: until GameCore is used, an older version of this app must not find a supplier that it does not know.
        $supplier = Supplier::firstOrCreate(
            ['code' => GameCoreService::SUPPLIER],
            ['name' => 'GameCore', ...(ServiceMode::isMock() ? ['balance_usd' => 50, 'balance_checked_at' => now()] : [])],
        );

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
     * Our price in USD, with the 5 % of GameCore already in it. 0 means that the product cannot be ordered now.
     *
     * @param  array<string, mixed>  $product
     */
    public static function priceOf(array $product): ?float
    {
        $price = $product['wholesalePrice'] ?? null;

        return is_numeric($price) && $price > 0 && ($product['inStock'] ?? true) !== false ? (float) $price : null;
    }

    private static function fits(SupplierProduct $product, Package $package): bool
    {
        $amount = self::amountOf($package);

        return $amount !== null
            && ($product->details['amount'] ?? null) === $amount
            && ($product->details['kind'] ?? null) === ($package->isGiftCard() ? self::CARD : self::TOP_UP);
    }

    private static function amountIn(string $name): ?string
    {
        if (preg_match(self::AMOUNT, $name, $match) !== 1) {
            return null;
        }

        $number = trim($match[2], ' .,');
        $unit = strtoupper($match[3] ?? '');
        $unit = $unit === '' && $match[1] === '$' ? 'USD' : $unit;

        // "10.50" is no whole amount, and "1.700" is a thousand.
        return $unit === '' || preg_match('/^\d{1,3}([., ]\d{3})+$|^\d+$/D', $number) !== 1
            ? null
            : (int) preg_replace('/\D/', '', $number).' '.$unit;
    }
}
