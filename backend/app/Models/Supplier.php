<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supplier that the inventory watches. Its key stays in .env, see config/services.php.
 */
class Supplier extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['code', 'name', 'health', 'balance_usd', 'balance_checked_at', 'low_balance_usd'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['balance_usd' => 'decimal:4', 'balance_checked_at' => 'datetime', 'low_balance_usd' => 'decimal:2'];
    }

    /**
     * @return HasMany<PackageSupplierMapping, $this>
     */
    public function mappings(): HasMany
    {
        return $this->hasMany(PackageSupplierMapping::class);
    }
}
