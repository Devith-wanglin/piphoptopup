<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateOrderRequest;
use App\Http\Requests\ShowOrderPinRequest;
use App\Services\Orders\OrderPinService;
use App\Services\Orders\OrderService;
use App\Services\Payment\PaymentPollingService;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function store(CreateOrderRequest $request, OrderService $service): JsonResponse
    {
        $result = $service->createOrder(
            $request->validated('game'),
            (int) $request->validated('package_id'),
            $request->validated('player_id'),
            $request->validated('zone_id'),
            $request->boolean('age_verified'),
            $request->user()?->id,
            $request->validated('idempotency_key'),
            PaymentMethod::from($request->validated('payment_method', PaymentMethod::BakongKhqr->value)),
            $request->validated('gamepass_id'),
        );

        return response()->json($result['order'], $result['created'] ? 201 : 200);
    }

    public function showByToken(string $publicToken, PaymentPollingService $payments, OrderService $service): JsonResponse
    {
        $payments->checkNow($publicToken);

        // The answer can have a gift card code, so no browser may keep a copy.
        return response()->json(['data' => $service->getOrderByToken($publicToken)], 200)->header('Cache-Control', 'no-store');
    }

    public function showPin(ShowOrderPinRequest $request, string $orderNumber, OrderPinService $service): JsonResponse
    {
        return response()->json(['data' => $service->reveal($orderNumber, $request->validated('public_token'))], 200);
    }
}
