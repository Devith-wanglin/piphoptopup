<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Games\GameService;
use Illuminate\Http\JsonResponse;

class GameController extends Controller
{
    public function index(GameService $service): JsonResponse
    {
        return response()->json(['games' => $service->listActive()], 200);
    }
}
