<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\Leave\BalanceImportService;
use App\Services\Leave\LegacyBalanceWorkbook;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BalanceImportController extends Controller
{
    public function __construct(private BalanceImportService $imports, private BalancePolicyService $policies) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->imports->catalog($request->user()));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->imports->catalog($request->user(), $id));
    }

    public function stage(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->imports->stage($request->user(), $request->all())], 201);
    }

    public function match(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->imports->match($request->user(), $id, $request->all())]);
    }

    public function apply(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->imports->apply($request->user(), $id, $request->all())]);
    }

    /** UAT-02: cancel a staged batch, reversing its applied rows when the caller confirms. */
    public function cancel(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->imports->cancelBatch($request->user(), $id, $request->all())]);
    }

    /** UAT-02: reverse one applied row, so a partially applied batch can be corrected row by row. */
    public function reverseRow(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);

        return response()->json(['data' => $this->imports->reverseRow($request->user(), $id, $data['reason'])]);
    }

    public function profile(Request $request): JsonResponse
    {
        return response()->json(['data' => ['id' => app(LegacyBalanceWorkbook::class)->saveProfile($request->user(), $request->all())]], 201);
    }

    public function workbook(Request $request): JsonResponse
    {
        $this->policies->authorize($request->user(), 'balances.import.manage');
        $data = $request->validate(['file' => ['required', 'file', 'max:5120'], 'action' => ['required', 'in:inspect,stage,misrconsult_preview,misrconsult_stage'], 'header_row' => ['required_if:action,inspect', 'integer', 'between:1,65534'],
            'profile_id' => ['required_if:action,stage', 'integer'], 'settings' => ['required_if:action,stage', 'json']]);
        $reader = app(LegacyBalanceWorkbook::class);
        if ($data['action'] === 'misrconsult_preview') {
            return response()->json(['data' => $reader->misrconsultPreview($request->user(), $request->file('file'))]);
        }
        if ($data['action'] === 'misrconsult_stage') {
            $settings = $request->validate(['settings' => ['required', 'json']]);
            $settings = json_decode($settings['settings'], true, flags: JSON_THROW_ON_ERROR);
            abort_unless(is_array($settings), 422);

            return response()->json(['data' => $reader->stageMisrconsult($request->user(), $request->file('file'), $settings)]);
        }

        return response()->json(['data' => $data['action'] === 'inspect' ? $reader->inspect($request->user(), $request->file('file'), $data['header_row']) : $reader->stage($request->user(), $request->file('file'), $data['profile_id'], json_decode($data['settings'], true, flags: JSON_THROW_ON_ERROR))]);
    }

    public function employees(Request $request): JsonResponse
    {
        $this->policies->authorize($request->user(), 'balances.import.manage');
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $query = trim($data['q'] ?? '');
        $rows = Employee::where('company_id', $request->user()->company_id)->when($query !== '', fn ($q) => $q->whereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", ['%'.mb_strtolower($query).'%']))
            ->orderBy('id')->limit(50)->get(['uuid', 'first_name', 'last_name', 'hire_date'])->map(fn ($e) => ['uuid' => $e->uuid, 'name' => trim($e->first_name.' '.$e->last_name), 'hire_date' => $e->hire_date?->toDateString()]);

        return response()->json(['data' => $rows]);
    }
}
