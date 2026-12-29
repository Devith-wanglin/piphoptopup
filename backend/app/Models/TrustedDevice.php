<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A browser where an admin has entered a 2FA code and wants to be remembered. See TrustedDeviceService.
 */
class TrustedDevice extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['user_id', 'token_hash', 'user_agent_hash', 'expires_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}
