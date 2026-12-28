<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListStockHistoryRequest;
use App\Http\Requests\Admin\ListStockRequest;
use App\Services\Inventory\StockMonitorService;
use App\Services\Inventory\StockSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    public function summary(StockMonitorService $monitor): JsonResponse
    {
        return response()->json(['data' => $monitor->summary()], 200);
    }

    public function items(ListStockRequest $request, StockMonitorService $monitor): JsonResponse
    {
        return response()->json($monitor->items($request->validated()), 200);
    }

    public function history(ListStockHistoryRequest $request, StockMonitorService $monitor): JsonResponse
    {
        return response()->json($monitor->history($request->validated()), 200);
    }

    public function trends(Request $request, StockMonitorService $monitor): JsonResponse
    {
        $range = $request->validate(['range' => ['nullable', 'in:24h,7d']])['range'] ?? '24h';

        return response()->json(['data' => $monitor->trends($range)], 200);
    }

    public function refresh(Request $request, string $code, StockSyncService $sync): JsonResponse
    {
        return response()->json(['data' => $sync->refresh($code, $request->user()->id)], 202);
    }

    public function runs(Request $request, string $code, StockSyncService $sync): JsonResponse
    {
        $ids = $request->validate(['ids' => ['nullable', 'array', 'max:10'], 'ids.*' => ['integer']])['ids'] ?? [];

        return response()->json(['data' => $sync->runs($code, array_map(intval(...), $ids))], 200);
    }
}
