<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LoginRequest;
use App\Services\Admin\AdminAuthService;
use App\Services\Admin\TrustedDeviceService;
use App\Services\Admin\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class AuthController extends Controller
{
    /**
     * Tells the login page whether this browser needs a 2FA code. The page cannot read the cookie itself.
     */
    public function loginOptions(Request $request, TrustedDeviceService $devices): JsonResponse
    {
        $twoFactor = match (true) {
            ! TwoFactorService::isEnforced() => 'off',
            $devices->isTrusted($request->cookie(TrustedDeviceService::COOKIE), (string) $request->userAgent()) => 'trusted_device',
            default => 'code',
        };

        return response()->json(['data' => ['two_factor' => $twoFactor]], 200);
    }

    public function login(LoginRequest $request, AdminAuthService $service): JsonResponse
    {
        $login = $service->login(
            $request->validated('email'),
            $request->validated('password'),
            $request->validated('two_factor_code'),
            $request->boolean('remember_device'),
            $request->cookie(TrustedDeviceService::COOKIE),
            (string) $request->userAgent(),
        );
        $response = response()->json(['data' => Arr::only($login, ['user', 'token'])], 200);

        // Only the login needs the cookie, so the browser sends it nowhere else.
        return $login['device_token'] === null ? $response : $response->withCookie(cookie(
            TrustedDeviceService::COOKIE,
            $login['device_token'],
            TrustedDeviceService::LIFETIME_DAYS * 24 * 60,
            '/api/admin/login',
            httpOnly: true,
            sameSite: 'lax',
        ));
    }

    public function logout(Request $request, AdminAuthService $service): JsonResponse
    {
        $service->logout($request->user());

        return response()->json(['ok' => true], 200);
    }
}
