<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StockStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of the stock of a product. Rows are only added, and deleted when they are old.
 */
class StockObservation extends Model
{
    public const string STATUS = 'status';

    public const string COST = 'cost';

    public const string QUANTITY = 'quantity';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'previous_status' => StockStatus::class,
            'stock_status' => StockStatus::class,
            'quantity' => 'integer',
            'cost_usd' => 'decimal:4',
            'observed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SupplierProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(SupplierProduct::class, 'supplier_product_id');
    }
}
