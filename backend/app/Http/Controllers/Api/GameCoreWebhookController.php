<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\GameCoreWebhookRequest;
use App\Services\Suppliers\GameCoreOrderService;
use Illuminate\Http\JsonResponse;

class GameCoreWebhookController extends Controller
{
    public function __invoke(GameCoreWebhookRequest $request, GameCoreOrderService $orders): JsonResponse
    {
        $orders->handleEvent($request->validated('data.orderCode'));

        return response()->json(['ok' => true], 200);
    }
}
