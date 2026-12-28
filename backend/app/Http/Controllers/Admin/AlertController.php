<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListAlertsRequest;
use App\Http\Requests\Admin\ResolveAlertRequest;
use App\Services\Admin\AdminAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlertController extends Controller
{
    public function index(ListAlertsRequest $request, AdminAlertService $service): JsonResponse
    {
        return response()->json($service->list($request->validated()), 200);
    }

    public function summary(AdminAlertService $service): JsonResponse
    {
        return response()->json(['data' => $service->summary()], 200);
    }

    public function show(string $id, AdminAlertService $service): JsonResponse
    {
        return response()->json(['data' => $service->show((int) $id)], 200);
    }

    public function acknowledge(Request $request, string $id, AdminAlertService $service): JsonResponse
    {
        return response()->json(['data' => $service->acknowledge((int) $id, $request->user()->id)], 200);
    }

    public function resolve(ResolveAlertRequest $request, string $id, AdminAlertService $service): JsonResponse
    {
        return response()->json([
            'data' => $service->resolve((int) $id, $request->user()->id, $request->validated('note')),
        ], 200);
    }
}
