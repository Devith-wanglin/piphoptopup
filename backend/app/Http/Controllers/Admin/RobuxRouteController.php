<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\RobuxRoute;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PauseRobuxRouteRequest;
use App\Http\Requests\Admin\SetRoutePricesRequest;
use App\Services\Admin\AdminRobuxRouteService;
use Illuminate\Http\JsonResponse;

class RobuxRouteController extends Controller
{
    public function index(AdminRobuxRouteService $service): JsonResponse
    {
        return response()->json(['data' => $service->list()], 200);
    }

    public function update(PauseRobuxRouteRequest $request, RobuxRoute $route, AdminRobuxRouteService $service): JsonResponse
    {
        return response()->json(['data' => $service->pause($route, $request->boolean('is_paused'), $request->user()->id)], 200);
    }

    public function setPrices(SetRoutePricesRequest $request, RobuxRoute $route, AdminRobuxRouteService $service): JsonResponse
    {
        return response()->json(['data' => $service->setPrices($route, (string) $request->validated('markup_percent'), $request->user()->id)], 200);
    }
}
