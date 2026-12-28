<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RoutingDecisionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One manual routing approval. Rows are written by SupplierRoutingService and never deleted.
 */
class SupplierRoutingDecision extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'package_supplier_mapping_id',
        'supplier_id',
        'approved_by',
        'supplier_sku',
        'cost_usd',
        'currency',
        'expected_margin_usd',
        'evidence',
        'customer_consent_note',
        'status',
        'outcome_code',
        'active_order_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RoutingDecisionStatus::class,
            'cost_usd' => 'decimal:4',
            'expected_margin_usd' => 'decimal:2',
            'evidence' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<PackageSupplierMapping, $this>
     */
    public function mapping(): BelongsTo
    {
        return $this->belongsTo(PackageSupplierMapping::class, 'package_supplier_mapping_id');
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
