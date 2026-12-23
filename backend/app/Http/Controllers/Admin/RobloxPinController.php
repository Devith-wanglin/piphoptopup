<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddPinsRequest;
use App\Http\Requests\Admin\ListPinsRequest;
use App\Services\Admin\AdminPinService;
use Illuminate\Http\JsonResponse;

class RobloxPinController extends Controller
{
    public function index(ListPinsRequest $request, AdminPinService $service): JsonResponse
    {
        return response()->json($service->list($request->validated()), 200);
    }

    public function store(AddPinsRequest $request, AdminPinService $service): JsonResponse
    {
        $result = $service->add(
            (int) $request->validated('value_usd'),
            $request->validated('codes'),
            $request->user()->id,
        );

        return response()->json(['data' => $result], 201);
    }
}
