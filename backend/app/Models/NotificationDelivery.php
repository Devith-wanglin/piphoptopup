<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DeliveryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One try to tell the admin about an alert on a channel. The database row is written together with the alert, so a
 * worker that dies before Telegram has the message leaves the row behind for the sweep.
 */
class NotificationDelivery extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'inventory_alert_id',
        'channel',
        'status',
        'attempts',
        'next_attempt_at',
        'last_attempt_at',
        'delivered_at',
        'last_error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DeliveryStatus::class,
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<InventoryAlert, $this>
     */
    public function alert(): BelongsTo
    {
        return $this->belongsTo(InventoryAlert::class, 'inventory_alert_id');
    }
}
