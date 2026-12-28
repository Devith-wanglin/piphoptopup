<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddIssueNoteRequest;
use App\Http\Requests\Admin\ListActionCenterRequest;
use App\Http\Requests\Admin\ResolveIssueRequest;
use App\Services\ActionCenter\ActionCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActionCenterController extends Controller
{
    public function summary(ActionCenterService $service): JsonResponse
    {
        return response()->json(['data' => $service->summary()], 200);
    }

    public function index(ListActionCenterRequest $request, ActionCenterService $service): JsonResponse
    {
        return response()->json($service->list($request->validated()), 200);
    }

    public function show(string $issue, ActionCenterService $service): JsonResponse
    {
        return response()->json(['data' => $service->get($issue)], 200);
    }

    public function storeNote(AddIssueNoteRequest $request, string $issue, ActionCenterService $service): JsonResponse
    {
        return response()->json([
            'data' => $service->addNote($issue, $request->user()->id, $request->validated('body')),
        ], 201);
    }

    public function acknowledge(Request $request, string $issue, ActionCenterService $service): JsonResponse
    {
        return response()->json(['data' => $service->acknowledge($issue, $request->user()->id)], 200);
    }

    public function resolve(ResolveIssueRequest $request, string $issue, ActionCenterService $service): JsonResponse
    {
        return response()->json([
            'data' => $service->resolve($issue, $request->user()->id, $request->validated('note')),
        ], 200);
    }
}
