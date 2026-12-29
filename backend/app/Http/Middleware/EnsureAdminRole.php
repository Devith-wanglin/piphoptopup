<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ForbiddenException;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Used as `role:admin`, after `auth:sanctum`.
 */
class EnsureAdminRole
{
    public function handle(Request $request, Closure $next, string $role): Response
    {
        $user = $request->user();

        // A TransientToken means a session cookie. Only the admin login checks the 2FA code, and it gives a Bearer token.
        if ($user?->role !== $role || $user->currentAccessToken() instanceof TransientToken) {
            throw new ForbiddenException;
        }

        return $next($request);
    }
}
