<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LookupMlbbRequest;
use App\Services\Games\MlbbService;
use Illuminate\Http\JsonResponse;

class MlbbController extends Controller
{
    public function lookup(LookupMlbbRequest $request, MlbbService $service): JsonResponse
    {
        $result = $service->lookupPlayer(
            $request->validated('user_id'),
            $request->validated('zone_id'),
        );

        return response()->json($result, 200);
    }
}
