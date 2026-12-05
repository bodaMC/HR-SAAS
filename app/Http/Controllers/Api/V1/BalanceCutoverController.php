<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\Leave\BalanceCutoverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BalanceCutoverController extends Controller
{
    public function __construct(private BalanceCutoverService $cutovers) {}

    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cutovers->status($request->user())]);
    }

    public function activate(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cutovers->activate($request->user(), $request->all())]);
    }

    public function review(Request $request, int $employee): JsonResponse
    {
        $subject = Employee::where('company_id', $request->user()->company_id)->findOrFail($employee);

        return response()->json(['data' => $this->cutovers->review($request->user(), $subject, $request->all())]);
    }
}
