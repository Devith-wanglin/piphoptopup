<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RobuxRoute;
use App\Enums\StockStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierProduct extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'supplier_id',
        'product_code',
        'name',
        'details',
        'is_shared_pool',
        'is_paused',
        'stock_status',
        'stock_reason',
        'quantity',
        'max_per_order',
        'cost_usd',
        'observed_at',
        'attempted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'details' => 'array',
            'is_shared_pool' => 'boolean',
            'is_paused' => 'boolean',
            'stock_status' => StockStatus::class,
            'quantity' => 'integer',
            'max_per_order' => 'integer',
            'cost_usd' => 'decimal:4',
            'observed_at' => 'datetime',
            'attempted_at' => 'datetime',
        ];
    }

    /**
     * How much of a shared pool is there for sure. Limblox does not say how many Robux it has for gamepasses, only the largest
     * order.
     */
    public function knownQuantity(): ?int
    {
        return $this->quantity ?? ($this->product_code === RobuxRoute::Gamepass->value ? $this->max_per_order : null);
    }

    /**
     * Whether the last good check of a shared pool has found enough for one order of this size.
     */
    public function canFill(int $units): bool
    {
        return in_array($this->stock_status, [StockStatus::InStock, StockStatus::LowStock], true)
            && (int) $this->knownQuantity() >= $units
            && ($this->max_per_order === null || $this->max_per_order >= $units);
    }

    /**
     * Whether the supplier has answered in the last minutes, and the last question did not fail.
     */
    public function isFresh(int $minutes): bool
    {
        return $this->stock_status !== StockStatus::ApiError && $this->observed_at?->gte(now()->subMinutes($minutes)) === true;
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return HasMany<PackageSupplierMapping, $this>
     */
    public function mappings(): HasMany
    {
        return $this->hasMany(PackageSupplierMapping::class);
    }
}
