<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreatePackageRequest;
use App\Http\Requests\Admin\PauseRobuxRequest;
use App\Http\Requests\Admin\UpdatePackageRequest;
use App\Http\Requests\ListPackagesRequest;
use App\Services\Admin\AdminPackageService;
use Illuminate\Http\JsonResponse;

class PackageController extends Controller
{
    public function index(ListPackagesRequest $request, AdminPackageService $service): JsonResponse
    {
        return response()->json($service->listForGame($request->validated('game')), 200);
    }

    public function store(CreatePackageRequest $request, AdminPackageService $service): JsonResponse
    {
        return response()->json(['data' => $service->create($request->validated())], 201);
    }

    public function update(UpdatePackageRequest $request, string $id, AdminPackageService $service): JsonResponse
    {
        return response()->json(['data' => $service->update($id, $request->validated())], 200);
    }

    public function pauseRobux(PauseRobuxRequest $request, AdminPackageService $service): JsonResponse
    {
        return response()->json(['data' => $service->pauseRobux($request->boolean('robux_paused'), $request->user()->id)], 200);
    }
}
