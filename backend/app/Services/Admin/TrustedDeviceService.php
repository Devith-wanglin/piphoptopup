<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Remembers the browser of an admin who has entered a 2FA code, so the next logins there need only the password. The
 * browser has a random token in an encrypted cookie, and the database has its hash.
 */
class TrustedDeviceService
{
    public const string COOKIE = 'topupkh_trusted_device';

    public const int LIFETIME_DAYS = 30;

    /**
     * @return string the token for the cookie
     */
    public function trust(User $admin, string $userAgent): string
    {
        $token = Str::random(64);

        $admin->trustedDevices()->where('expires_at', '<=', now())->delete();
        $admin->trustedDevices()->create([
            'token_hash' => hash('sha256', $token),
            'user_agent_hash' => $this->hashOf($userAgent),
            'expires_at' => now()->addDays(self::LIFETIME_DAYS),
        ]);

        Log::info('admin.device.trusted', ['admin_id' => $admin->id]);

        return $token;
    }

    /**
     * @param  User|null  $admin  null before the login, when nobody has said yet who they are
     */
    public function isTrusted(#[SensitiveParameter] ?string $token, string $userAgent, ?User $admin = null): bool
    {
        return $token !== null && TrustedDevice::where('token_hash', hash('sha256', $token))
            ->where('user_agent_hash', $this->hashOf($userAgent))
            ->where('expires_at', '>', now())
            ->when($admin, fn (Builder $devices, User $admin): Builder => $devices->where('user_id', $admin->id))
            ->exists();
    }

    /**
     * Without the numbers, because a browser changes its version every few weeks.
     */
    private function hashOf(string $userAgent): string
    {
        return hash('sha256', preg_replace('/\d+/', '', $userAgent));
    }
}
