<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Package extends Model
{
    public const string TOP_UP = 'api_direct';

    public const string GIFT_CARD = 'pin_stock';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'game_id',
        'name',
        'primary_sku',
        'backup_sku',
        'delivery_type',
        'cost_price',
        'sell_price',
        'badge_note',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'sell_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * A gift card is a code for the customer. Everything else goes directly into the account of the player.
     */
    public function isGiftCard(): bool
    {
        return $this->delivery_type === self::GIFT_CARD;
    }

    /**
     * @return BelongsTo<Game, $this>
     */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * @return HasMany<PackageSupplierMapping, $this>
     */
    public function supplierMappings(): HasMany
    {
        return $this->hasMany(PackageSupplierMapping::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
