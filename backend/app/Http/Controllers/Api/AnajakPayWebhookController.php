<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AnajakPayWebhookRequest;
use App\Services\Payment\BakongService;
use App\Services\Payment\PaymentPollingService;
use Illuminate\Http\JsonResponse;

class AnajakPayWebhookController extends Controller
{
    public function __invoke(AnajakPayWebhookRequest $request, PaymentPollingService $payments): JsonResponse
    {
        $payments->checkReported($request->validated('transaction_id'), BakongService::ANAJAKPAY);

        return response()->json(['received' => true], 200);
    }
}
