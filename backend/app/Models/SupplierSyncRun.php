<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SyncRunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierSyncRun extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'supplier_id',
        'scope',
        'active_key',
        'requested_by',
        'status',
        'error_category',
        'error_message',
        'products_seen',
        'products_changed',
        'latency_ms',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SyncRunStatus::class,
            'products_seen' => 'integer',
            'products_changed' => 'integer',
            'latency_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
