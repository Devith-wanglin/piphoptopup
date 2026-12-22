<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BakongWebhookRequest;
use App\Services\Payment\BakongWebhookService;
use Illuminate\Http\JsonResponse;

class BakongWebhookController extends Controller
{
    public function __invoke(BakongWebhookRequest $request, BakongWebhookService $service): JsonResponse
    {
        $service->handle($request->validated(), $request->all());

        return response()->json(['ok' => true], 200);
    }
}
