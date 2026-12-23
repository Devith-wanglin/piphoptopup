<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListOrdersRequest;
use App\Http\Requests\Admin\ResolvePaymentMismatchRequest;
use App\Http\Requests\Admin\UpdateOrderStatusRequest;
use App\Services\Admin\AdminOrderService;
use App\Services\Payment\PaymentMismatchService;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function index(ListOrdersRequest $request, AdminOrderService $service): JsonResponse
    {
        return response()->json($service->list($request->validated()), 200);
    }

    public function show(string $id, AdminOrderService $service): JsonResponse
    {
        return response()->json(['data' => $service->get($id)], 200);
    }

    public function updateStatus(UpdateOrderStatusRequest $request, string $id, AdminOrderService $service): JsonResponse
    {
        $order = $service->updateStatus(
            $id,
            OrderStatus::from($request->validated('status')),
            $request->validated('note'),
            $request->user()->id,
        );

        return response()->json(['data' => $order], 200);
    }

    public function resolvePaymentMismatch(
        ResolvePaymentMismatchRequest $request,
        string $id,
        PaymentMismatchService $service,
    ): JsonResponse {
        return response()->json([
            'data' => $service->resolve($id, $request->validated('note'), $request->user()->id),
        ], 200);
    }
}
