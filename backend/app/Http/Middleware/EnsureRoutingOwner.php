<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\RoutingDisabledException;
use App\Exceptions\RoutingOwnerOnlyException;
use App\Exceptions\RoutingTwoFactorRequiredException;
use App\Services\Admin\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decision D5: only the owner, signed in with a verified 2FA code, may see candidates or approve routing. Mock mode does
 * not ask for the code.
 * Used after `auth:sanctum`, `role:admin`.
 */
class EnsureRoutingOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('inventory.routing.enabled')) {
            throw new RoutingDisabledException;
        }

        $user = $request->user();

        if ($user === null || ! $user->is_owner) {
            throw new RoutingOwnerOnlyException;
        }

        $token = $user->currentAccessToken();

        if (TwoFactorService::isEnforced()
            && ($user->two_factor_confirmed_at === null
                || ! $token instanceof PersonalAccessToken
                || ! $token->can('owner:2fa'))) {
            throw new RoutingTwoFactorRequiredException;
        }

        return $next($request);
    }
}
