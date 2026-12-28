<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LoginRequest;
use App\Services\Admin\AdminAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function login(LoginRequest $request, AdminAuthService $service): JsonResponse
    {
        $login = $service->login(
            $request->validated('email'),
            $request->validated('password'),
            $request->validated('two_factor_code'),
        );

        return response()->json(['data' => $login], 200);
    }

    public function logout(Request $request, AdminAuthService $service): JsonResponse
    {
        $service->logout($request->user());

        return response()->json(['ok' => true], 200);
    }
}
