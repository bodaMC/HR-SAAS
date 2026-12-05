<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BalancePolicyController extends Controller
{
    public function __construct(private BalancePolicyService $policies) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->policies->catalog($request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->policies->savePreset($request->user(), null, $request->json()->all())], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->policies->savePreset($request->user(), $id, $request->json()->all())]);
    }

    public function upgrade(Request $request, int $id): JsonResponse
    {
        $request->validate(['confirm' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->policies->upgrade($request->user(), $id, $request->boolean('confirm'))]);
    }

    public function remove(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->policies->removePreset($request->user(), $id, $request->all())]);
    }

    public function apply(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->policies->apply($request->user(), $id, $request->json()->all())]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->policies->cancel($request->user(), $id, $data['reason']);

        return response()->json(['ok' => true]);
    }

    public function correct(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->policies->correct($request->user(), $id, $request->all())]);
    }

    public function end(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->policies->end($request->user(), $id, $request->all())]);
    }
}
