<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FulfillmentAttemptStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FulfillmentAttempt extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'method',
        'status',
        'error_message',
        'cost_usd',
        'supplier_ref',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => FulfillmentAttemptStatus::class,
            'cost_usd' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
