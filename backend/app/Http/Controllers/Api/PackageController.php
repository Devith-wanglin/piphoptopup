<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListPackagesRequest;
use App\Services\Games\PackageService;
use Illuminate\Http\JsonResponse;

class PackageController extends Controller
{
    public function index(ListPackagesRequest $request, PackageService $service): JsonResponse
    {
        return response()->json($service->listForGame($request->validated('game')), 200);
    }
}
