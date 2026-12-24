<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LookupRobloxRequest;
use App\Services\Games\RobloxService;
use Illuminate\Http\JsonResponse;

class RobloxController extends Controller
{
    public function lookup(LookupRobloxRequest $request, RobloxService $service): JsonResponse
    {
        return response()->json($service->lookupPlayer($request->validated('username')), 200);
    }
}
