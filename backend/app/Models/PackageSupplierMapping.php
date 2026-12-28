<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MappingState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Says which product of a supplier a package is. SupplierMappingService is the only one that writes it.
 */
class PackageSupplierMapping extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'package_id',
        'supplier_id',
        'supplier_product_id',
        'pool_units',
        'state',
        'region',
        'note',
        'verified_by',
        'verified_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pool_units' => 'integer',
            'state' => MappingState::class,
            'verified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<SupplierProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(SupplierProduct::class, 'supplier_product_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
