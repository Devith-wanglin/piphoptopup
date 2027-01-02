<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\MappingState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListMappingsRequest;
use App\Http\Requests\Admin\UpdateMappingRequest;
use App\Http\Requests\Admin\UpdateSupplierRequest;
use App\Services\Inventory\SupplierBalanceService;
use App\Services\Inventory\SupplierMappingService;
use Illuminate\Http\JsonResponse;

class SupplierController extends Controller
{
    public function index(SupplierMappingService $service): JsonResponse
    {
        return response()->json(['data' => $service->suppliers()], 200);
    }

    public function update(UpdateSupplierRequest $request, string $code, SupplierBalanceService $balances): JsonResponse
    {
        return response()->json(['data' => $balances->setLimit($code, (string) $request->validated('low_balance_usd'), $request->user()->id)], 200);
    }

    public function mappings(ListMappingsRequest $request, SupplierMappingService $service): JsonResponse
    {
        return response()->json($service->list($request->validated()), 200);
    }

    public function updateMapping(UpdateMappingRequest $request, string $id, SupplierMappingService $service): JsonResponse
    {
        $mapping = $service->update(
            (int) $id,
            $request->user()->id,
            MappingState::from($request->validated('state')),
            $request->validated('primary_sku'),
            $request->validated('region'),
            $request->validated('note'),
        );

        return response()->json(['data' => $mapping], 200);
    }
}
