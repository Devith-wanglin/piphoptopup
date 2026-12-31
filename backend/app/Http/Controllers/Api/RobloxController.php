<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LookupRobloxRequest;
use App\Services\Games\RobloxService;
use App\Services\Roblox\GroupMembershipService;
use Illuminate\Http\JsonResponse;

class RobloxController extends Controller
{
    public function lookup(LookupRobloxRequest $request, RobloxService $service): JsonResponse
    {
        return response()->json($service->lookupPlayer($request->validated('username')), 200);
    }

    /**
     * Whether a group can send Robux to this account now, or how long it has to wait.
     */
    public function groups(LookupRobloxRequest $request, GroupMembershipService $service): JsonResponse
    {
        return response()->json($service->check($request->validated('username')), 200);
    }
}
