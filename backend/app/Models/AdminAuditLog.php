<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Who changed what in the admin panel. Rows are only added, never changed.
 */
class AdminAuditLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['admin_id', 'action', 'subject_type', 'subject_id', 'changes'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['changes' => 'array'];
    }

    /**
     * Call it in the transaction of the change, so that there is never one without the other.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function record(string $action, Model $subject, array $before, array $after, ?int $adminId = null): void
    {
        self::create([
            'admin_id' => $adminId ?? Auth::id(),
            'action' => $action,
            'subject_type' => $subject->getTable(),
            'subject_id' => $subject->getKey(),
            'changes' => ['before' => $before, 'after' => $after],
        ]);
    }
}
