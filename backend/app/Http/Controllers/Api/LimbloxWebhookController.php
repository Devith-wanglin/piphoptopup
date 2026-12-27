<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LimbloxWebhookRequest;
use App\Services\Suppliers\LimbloxOrderService;
use Illuminate\Http\JsonResponse;

class LimbloxWebhookController extends Controller
{
    public function __invoke(LimbloxWebhookRequest $request, LimbloxOrderService $orders): JsonResponse
    {
        $orders->handleEvent($request->validated());

        return response()->json(['ok' => true], 200);
    }
}
