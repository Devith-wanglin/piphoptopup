<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PinCodeStatus;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\GameCoreSupplierDriver;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Order extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_number',
        'idempotency_key',
        'user_id',
        'game_id',
        'package_id',
        'player_id',
        'zone_id',
        'roblox_user_id',
        'gamepass_id',
        'player_name',
        'amount_usd',
        'amount_khr',
        'cost_price_snapshot',
        'payment_method',
        'payment_ref',
        'qr_string',
        'qr_image_url',
        'payment_deeplink',
        'expires_at',
        'unpaid_confirmed_at',
        'status',
        'failure_reason',
        'supplier_ref',
        'delivered_pin',
        'fulfillment_method',
        'fulfillment_supplier',
        'fulfillment_ref',
        'fulfillment_request_ref',
        'age_verified',
        'paid_at',
        'payment_mismatch_flag',
        'payment_mismatch_notes',
        'completed_at',
        'telegram_notified_at',
        'telegram_fulfillment_notified_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'cost_price_snapshot',
        // Whoever repeats a request with this key gets the public_token.
        'idempotency_key',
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
     * What a supplier uses to recognize this order when it is sent again, so it must never change.
     *
     * Order numbers start again in another database, for example on a test server with the same supplier account. The end
     * of the key keeps such orders apart. It is a hash, because the token itself is a secret.
     */
    public function idempotencyKey(): string
    {
        return $this->order_number.'-'.substr(hash('sha256', (string) $this->public_token), 0, 12);
    }

    /**
     * The only supplier that may get this order. After a refusal `fulfillment_supplier` is empty, but the reference that was
     * sent stays: Limblox gets a UUID, GameCore a text that starts with its name, and Topix the only other kind.
     *
     * @return string|null null when no supplier with a reference of ours has got the order
     */
    public function boundSupplier(): ?string
    {
        return $this->fulfillment_supplier ?: match (true) {
            $this->fulfillment_request_ref === null => null,
            Str::isUuid($this->fulfillment_request_ref) => LimbloxService::SUPPLIER,
            GameCoreSupplierDriver::isReference($this->fulfillment_request_ref) => GameCoreService::SUPPLIER,
            default => TopixService::SUPPLIER,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_usd' => 'decimal:2',
            'amount_khr' => 'integer',
            'roblox_user_id' => 'integer',
            'gamepass_id' => 'integer',
            'cost_price_snapshot' => 'decimal:2',
            'expires_at' => 'datetime',
            'unpaid_confirmed_at' => 'datetime',
            'status' => OrderStatus::class,
            'paid_at' => 'datetime',
            'payment_mismatch_flag' => 'boolean',
            'completed_at' => 'datetime',
            'telegram_notified_at' => 'datetime',
            'telegram_fulfillment_notified_at' => 'datetime',
            'age_verified' => 'boolean',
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

    /**
     * The gift card of a Roblox order. A void PIN does not count, so the order can get another one.
     *
     * @return HasOne<PinCode, $this>
     */
    public function pinCode(): HasOne
    {
        return $this->hasOne(PinCode::class)->whereIn('status', [PinCodeStatus::Reserved, PinCodeStatus::Used]);
    }

    /**
     * @return HasMany<FulfillmentAttempt, $this>
     */
    public function fulfillmentAttempts(): HasMany
    {
        return $this->hasMany(FulfillmentAttempt::class);
    }
}
