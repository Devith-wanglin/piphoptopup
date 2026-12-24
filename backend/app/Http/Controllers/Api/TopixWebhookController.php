<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\TopixWebhookRequest;
use App\Services\Suppliers\TopixOrderService;
use Illuminate\Http\JsonResponse;

class TopixWebhookController extends Controller
{
    public function __invoke(TopixWebhookRequest $request, TopixOrderService $orders): JsonResponse
    {
        $data = $request->validated();
        $orders->handleWebhook($data['order_reference'] ?? $data['reference'], $data['order_status'], $data['message'] ?? null);

        return response()->json(['ok' => true], 200);
    }
}
