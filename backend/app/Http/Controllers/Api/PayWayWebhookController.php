<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\PayWayWebhookRequest;
use App\Services\Payment\PaymentPollingService;
use Illuminate\Http\JsonResponse;

class PayWayWebhookController extends Controller
{
    public function __invoke(PayWayWebhookRequest $request, PaymentPollingService $payments): JsonResponse
    {
        $payments->checkReported($request->validated('tran_id'), PaymentMethod::AbaKhqr->value);

        return response()->json(['received' => true], 200);
    }
}
