<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateOrderRequest;
use App\Services\Orders\OrderService;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function store(CreateOrderRequest $request, OrderService $service): JsonResponse
    {
        $order = $service->createOrder(
            $request->validated('game'),
            (int) $request->validated('package_id'),
            $request->validated('player_id'),
            $request->validated('zone_id'),
        );

        return response()->json($order, 201);
    }

    public function show(string $orderNumber, OrderService $service): JsonResponse
    {
        return response()->json(['data' => $service->getOrder($orderNumber)], 200);
    }

    public function showByToken(string $publicToken, OrderService $service): JsonResponse
    {
        return response()->json(['data' => $service->getOrderByToken($publicToken)], 200);
    }
}
