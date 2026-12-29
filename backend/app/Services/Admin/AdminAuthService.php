<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Exceptions\InvalidCredentialsException;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

class AdminAuthService
{
    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly TrustedDeviceService $trustedDevices,
    ) {}

    public const int MIN_PASSWORD_LENGTH = 12;

    // bcrypt ignores everything after this many bytes. A Khmer character has 3 bytes.
    public const int MAX_PASSWORD_BYTES = 72;

    // The browser keeps the token in localStorage, so a stolen token must stop working by itself.
    private const int TOKEN_LIFETIME_HOURS = 12;

    /**
     * @param  string|null  $deviceToken  from the cookie of a trusted device
     * @return array{user: array<string, mixed>, token: string, device_token: string|null} `device_token` is for the cookie
     *                                                                                     of a device to remember
     *
     * @throws InvalidCredentialsException
     */
    public function login(
        string $email,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] ?string $twoFactorCode = null,
        bool $rememberDevice = false,
        #[SensitiveParameter] ?string $deviceToken = null,
        string $userAgent = '',
    ): array {
        $guard = Auth::guard('web');

        // The role is part of the credentials, so a customer gets the same answer as a wrong password.
        if (! $guard->validate(['email' => $email, 'password' => $password, 'role' => 'admin'])) {
            throw new InvalidCredentialsException;
        }

        /** @var User $admin */
        $admin = $guard->getLastAttempted();

        $isCodeVerified = $twoFactorCode !== null && $this->twoFactor->verifyForUser($admin, $twoFactorCode);

        // Once 2FA is active, a token needs a current code or a trusted device. A wrong code fails on a trusted device too.
        if ($admin->two_factor_confirmed_at !== null
            && TwoFactorService::isEnforced()
            && ! $isCodeVerified
            && ($twoFactorCode !== null || ! $this->trustedDevices->isTrusted($deviceToken, $userAgent, $admin))) {
            throw new InvalidCredentialsException;
        }

        // The routing gate looks for `owner:2fa`. Routing spends money, so a trusted device is not enough for it.
        $abilities = ['admin'];
        if ($admin->is_owner && $isCodeVerified) {
            $abilities[] = 'owner:2fa';
        }
        $token = $admin->createToken('admin-panel', $abilities, now()->addHours(self::TOKEN_LIFETIME_HOURS));

        return [
            'user' => $admin->only(['id', 'name', 'email', 'role']),
            'token' => $token->plainTextToken,
            'device_token' => $isCodeVerified && $rememberDevice ? $this->trustedDevices->trust($admin, $userAgent) : null,
        ];
    }

    /**
     * Revokes the token of this request. Other devices stay logged in.
     */
    public function logout(User $admin): void
    {
        $admin->currentAccessToken()->delete();
    }

    /**
     * @return string|null what is wrong with a new password, as the end of a sentence, or null when it can be used
     */
    public static function passwordProblem(#[SensitiveParameter] string $password): ?string
    {
        return match (true) {
            mb_strlen($password) < self::MIN_PASSWORD_LENGTH => sprintf('needs at least %d characters', self::MIN_PASSWORD_LENGTH),
            strlen($password) > self::MAX_PASSWORD_BYTES => sprintf('must not be longer than %d bytes', self::MAX_PASSWORD_BYTES),
            default => null,
        };
    }

    /**
     * Ends every open login of this admin, because somebody else may know the old password.
     */
    public function changePassword(User $admin, #[SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($admin, $password): void {
            $admin->update(['password' => $password]);
            $this->endAllAccess($admin);
        });

        Log::info('admin.password.changed', ['admin_id' => $admin->id]);
    }

    /**
     * Ends every open login of this admin and forgets the trusted devices, so the next login needs a 2FA code again.
     */
    public function endAllAccess(User $admin): void
    {
        DB::transaction(function () use ($admin): void {
            $admin->trustedDevices()->delete();
            $admin->tokens()->delete();
        });

        Log::info('admin.access.ended', ['admin_id' => $admin->id]);
    }
}
