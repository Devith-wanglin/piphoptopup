<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PauseGameCoreProductRequest;
use App\Http\Requests\Admin\SetGameCorePricesRequest;
use App\Services\Admin\AdminGameCoreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Every action answers with the new list.
 */
class GameCoreController extends Controller
{
    public function __construct(private readonly AdminGameCoreService $service) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->service->list()], 200);
    }

    public function sync(): JsonResponse
    {
        return response()->json(['data' => $this->service->sync()], 200);
    }

    public function link(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->link((int) $id, $request->user()->id)], 200);
    }

    public function update(PauseGameCoreProductRequest $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->pause((int) $id, $request->boolean('is_paused'), $request->user()->id)], 200);
    }

    public function setPrices(SetGameCorePricesRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->setPrices(
            $request->validated('kind'),
            (string) $request->validated('markup_percent'),
            $request->user()->id,
        )], 200);
    }
}
