<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LookupFreeFireRequest;
use App\Services\Games\FreeFireService;
use Illuminate\Http\JsonResponse;

class FreeFireController extends Controller
{
    public function lookup(LookupFreeFireRequest $request, FreeFireService $service): JsonResponse
    {
        return response()->json($service->lookupPlayer($request->validated('uid')), 200);
    }
}
