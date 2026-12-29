<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Inventory\LiveStockService;
use Illuminate\Http\JsonResponse;

class LiveStockController extends Controller
{
    public function __invoke(LiveStockService $service): JsonResponse
    {
        return response()->json($service->robux(), 200);
    }
}
