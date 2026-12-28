<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RoutingDecisionRequest;
use App\Services\Inventory\SupplierRoutingService;
use Illuminate\Http\JsonResponse;

/**
 * Owner-only manual supplier routing (D3, D4, D5). The middleware owner.routing checks 2FA and the feature flag.
 */
class OrderRoutingController extends Controller
{
    public function candidates(string $id, SupplierRoutingService $service): JsonResponse
    {
        return response()->json(['data' => $service->candidates($id)], 200);
    }

    public function store(RoutingDecisionRequest $request, string $id, SupplierRoutingService $service): JsonResponse
    {
        return response()->json([
            'data' => $service->decide($id, $request->validated(), $request->user()),
        ], 201);
    }
}
