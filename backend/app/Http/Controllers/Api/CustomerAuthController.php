<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ForbiddenException;
use App\Exceptions\InvalidCredentialsException;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginCustomerRequest;
use App\Http\Requests\RegisterCustomerRequest;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Accounts of customers, with a session cookie. Admins have their own login with a 2FA code and a Bearer token.
 */
class CustomerAuthController extends Controller
{
    private const int LOGIN_ATTEMPTS_PER_MINUTE = 5;

    public function register(RegisterCustomerRequest $request): JsonResponse
    {
        $session = $this->sessionOf($request);

        $user = User::create([
            ...$request->safe(['name', 'email', 'password']),
            'role' => 'customer',
        ]);

        Auth::login($user, true);
        $session->regenerate();

        return $this->answer($user, 201);
    }

    public function login(LoginCustomerRequest $request): JsonResponse
    {
        $session = $this->sessionOf($request);
        $email = Str::lower($request->validated('email'));
        $limitKey = "customer-login:{$email}|{$request->ip()}";

        // Counted before the password is checked, so parallel requests cannot get more attempts.
        if (RateLimiter::hit($limitKey) > self::LOGIN_ATTEMPTS_PER_MINUTE) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => RateLimiter::availableIn($limitKey)]);
        }

        // With the role, an admin cannot get a session here without the 2FA code. The answer does not tell why.
        $credentials = ['email' => $email, 'password' => $request->validated('password'), 'role' => 'customer'];

        if (! Auth::attempt($credentials, true)) {
            throw new InvalidCredentialsException;
        }

        RateLimiter::clear($limitKey);
        $session->regenerate();

        return $this->answer($request->user());
    }

    public function me(Request $request): JsonResponse
    {
        return $this->answer($request->user());
    }

    public function logout(Request $request): JsonResponse
    {
        $session = $this->sessionOf($request);

        Auth::guard('web')->logout();
        $session->invalidate();
        $session->regenerateToken();

        return response()->json(['ok' => true], 200);
    }

    /**
     * Sanctum starts a session only for pages of the shop (SANCTUM_STATEFUL_DOMAINS).
     *
     * @throws ForbiddenException
     */
    private function sessionOf(Request $request): Session
    {
        return $request->hasSession() ? $request->session() : throw new ForbiddenException;
    }

    private function answer(User $user, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $user->only(['id', 'name', 'email'])], $status);
    }
}
