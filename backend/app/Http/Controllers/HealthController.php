<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Health\HealthCheckService;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    public function __invoke(HealthCheckService $service): JsonResponse
    {
        $health = $service->check();

        return response()->json($health, $health['status'] === 'ok' ? 200 : 503);
    }
}
