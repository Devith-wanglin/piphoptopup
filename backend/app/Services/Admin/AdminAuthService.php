<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Exceptions\InvalidCredentialsException;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use SensitiveParameter;

class AdminAuthService
{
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
}
