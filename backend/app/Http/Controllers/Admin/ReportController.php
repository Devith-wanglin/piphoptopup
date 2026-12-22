<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DailyReportRequest;
use App\Services\Admin\DailyReportService;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    public function daily(DailyReportRequest $request, DailyReportService $service): JsonResponse
    {
        return response()->json(['data' => $service->forDate($request->validated('date'))], 200);
    }
}
