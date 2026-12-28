<?php

declare(strict_types=1);

namespace App\Models;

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
        'is_shared_pool',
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
            'is_shared_pool' => 'boolean',
            'stock_status' => StockStatus::class,
            'quantity' => 'integer',
            'max_per_order' => 'integer',
            'cost_usd' => 'decimal:4',
            'observed_at' => 'datetime',
            'attempted_at' => 'datetime',
        ];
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
