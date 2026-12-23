<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Order extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_number',
        'user_id',
        'game_id',
        'package_id',
        'player_id',
        'zone_id',
        'player_name',
        'amount_usd',
        'amount_khr',
        'cost_price_snapshot',
        'payment_method',
        'qr_string',
        'qr_image_url',
        'expires_at',
        'status',
        'failure_reason',
        'supplier_ref',
        'delivered_pin',
        'paid_at',
        'payment_mismatch_flag',
        'payment_mismatch_notes',
        'completed_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'cost_price_snapshot',
        'public_token',
    ];

    protected static function booted(): void
    {
        // Version 4 is random. Other versions contain the time, which makes a token easier to guess.
        static::creating(function (Order $order): void {
            $order->public_token ??= (string) Str::uuid();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_usd' => 'decimal:2',
            'amount_khr' => 'integer',
            'cost_price_snapshot' => 'decimal:2',
            'expires_at' => 'datetime',
            'status' => OrderStatus::class,
            'paid_at' => 'datetime',
            'payment_mismatch_flag' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Game, $this>
     */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
