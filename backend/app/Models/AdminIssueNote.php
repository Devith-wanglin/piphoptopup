<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An internal note of an issue in the Action Center, or an acknowledgement/resolution of an order issue. Rows are only
 * added. Notes of an alert are linked by inventory_alert_id, notes of an order issue by order_id.
 */
class AdminIssueNote extends Model
{
    public const string NOTE = 'note';

    public const string ACKNOWLEDGED = 'acknowledged';

    public const string RESOLVED = 'resolved';

    /**
     * @var list<string>
     */
    protected $fillable = ['inventory_alert_id', 'order_id', 'admin_id', 'action', 'body', 'metadata'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /**
     * @return BelongsTo<InventoryAlert, $this>
     */
    public function alert(): BelongsTo
    {
        return $this->belongsTo(InventoryAlert::class, 'inventory_alert_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
