<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListMyOrdersRequest;
use App\Models\Order;
use Illuminate\Http\JsonResponse;

class CustomerOrderController extends Controller
{
    private const int PER_PAGE = 20;

    /**
     * No public_token and no PIN: whoever finds an open session must not get the codes of old gift cards.
     */
    public function index(ListMyOrdersRequest $request): JsonResponse
    {
        $page = Order::where('user_id', $request->user()->id)
            ->with(['package', 'game'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: self::PER_PAGE, page: (int) ($request->validated('page') ?? 1));

        return response()->json([
            'data' => array_map(fn (Order $order): array => [
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'game' => $order->game->slug,
                'package_name' => $order->package->name,
                'player_id' => $order->player_id,
                'zone_id' => $order->zone_id,
                'player_name' => $order->player_name,
                'amount_usd' => $order->amount_usd,
                'amount_khr' => $order->amount_khr,
                'created_at' => $order->created_at->toIso8601ZuluString(),
                'completed_at' => $order->completed_at?->toIso8601ZuluString(),
            ], $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ], 200)->header('Cache-Control', 'no-store');
    }
}
