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
    public const int MIN_PASSWORD_LENGTH = 12;

    // bcrypt ignores everything after this many bytes. A Khmer character has 3 bytes.
    public const int MAX_PASSWORD_BYTES = 72;

    // The browser keeps the token in localStorage, so a stolen token must stop working by itself.
    private const int TOKEN_LIFETIME_HOURS = 12;

    /**
     * @return array{user: array<string, mixed>, token: string}
     *
     * @throws InvalidCredentialsException
     */
    public function login(string $email, #[SensitiveParameter] string $password): array
    {
        $guard = Auth::guard('web');

        // The role is part of the credentials, so a customer gets the same answer as a wrong password.
        if (! $guard->validate(['email' => $email, 'password' => $password, 'role' => 'admin'])) {
            throw new InvalidCredentialsException;
        }

        /** @var User $admin */
        $admin = $guard->getLastAttempted();
        $token = $admin->createToken('admin-panel', ['*'], now()->addHours(self::TOKEN_LIFETIME_HOURS));

        return [
            'user' => $admin->only(['id', 'name', 'email', 'role']),
            'token' => $token->plainTextToken,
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
            $admin->tokens()->delete();
        });

        Log::info('admin.password.changed', ['admin_id' => $admin->id]);
    }
}
