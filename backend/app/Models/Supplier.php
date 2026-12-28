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
    protected $fillable = ['code', 'name', 'health'];

    /**
     * @return HasMany<PackageSupplierMapping, $this>
     */
    public function mappings(): HasMany
    {
        return $this->hasMany(PackageSupplierMapping::class);
    }
}
