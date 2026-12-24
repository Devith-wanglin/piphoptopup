<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PinCodeStatus;
use Database\Factories\PinCodeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use SensitiveParameter;

/**
 * A gift card code from our own stock. Whoever knows the code can use it, so never log or show it in full.
 */
class PinCode extends Model
{
    /** @use HasFactory<PinCodeFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'code_hash',
        'value_usd',
        'status',
        'order_id',
        'used_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'code',
        'code_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'code' => 'encrypted',
            'value_usd' => 'decimal:2',
            'status' => PinCodeStatus::class,
            'used_at' => 'datetime',
        ];
    }

    /**
     * Value of code_hash. The same code with other dashes or letter case has the same hash. The key keeps anyone with a copy of the
     * database from finding short codes by trying all of them.
     */
    public static function hashOf(#[SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', strtoupper(str_replace('-', '', $code)), (string) config('app.key'));
    }

    public function maskedCode(): string
    {
        return '****'.substr($this->code, -4);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
