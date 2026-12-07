<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Attendance\AttendanceCorrections;
use App\Services\Attendance\AttendanceIntake;
use App\Services\Attendance\AttendanceWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AttendanceController extends Controller
{
    public function __construct(private AttendanceIntake $attendance, private AttendanceCorrections $corrections) {}

    public function correctionPreview(Request $request): JsonResponse
    {
        return $this->data($this->corrections->preview($request->user(), $this->correctionInput($request)));
    }

    public function correctionApply(Request $request): JsonResponse
    {
        $input = $this->correctionInput($request) + $request->validate([
            'request_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:1000'],
            'token' => ['sometimes', 'regex:/^[a-f0-9]{64}$/D'], 'state' => ['required', 'list', 'size:2'],
            'state.*' => ['required', 'integer', 'min:0'],
        ]);
        $input['state'] = array_map('intval', $input['state']);

        return $this->data($this->corrections->apply($request->user(), $input));
    }

    private function correctionInput(Request $request): array
    {
        $action = $request->validate(['action' => ['required', 'in:edit,restore,approve,reject,move,reverse,replace,prospective,historical,recover,repair,withdraw']])['action'];
        $rules = match ($action) {
            'edit', 'restore' => [
                'employee' => ['required', 'integer', 'min:1'], 'date' => ['required', 'date_format:Y-m-d'],
                'field' => ['required', 'in:clock_in,clock_out'], 'pending' => ['sometimes', 'in:keep,reject'],
                ...($action === 'edit' ? [
                    'value' => ['present', 'nullable', 'date_format:H:i'],
                    'current' => ['present', 'nullable', 'date_format:H:i'],
                ] : ['previous' => ['required', 'integer', 'min:1']]),
            ],
            'approve', 'reject' => [
                'employee' => ['required', 'integer', 'min:1'], 'date' => ['required', 'date_format:Y-m-d'],
                'proposal' => ['required', 'integer', 'min:1'],
            ],
            default => [
                'report' => ['required', 'integer', 'min:1'], 'resolution' => ['sometimes', 'in:keep,incoming'],
                ...match ($action) {
                    'move' => ['new_date' => ['required', 'date_format:Y-m-d'], 'date_confirmed' => ['required', 'accepted']],
                    'replace' => ['replacement' => ['required', 'integer', 'min:1']],
                    'reverse' => [],
                    'withdraw' => ['source_row' => ['required', 'integer', 'min:2', 'max:2000']],
                    default => ['source_row' => ['required', 'integer', 'min:2', 'max:2000'], 'target' => ['required', 'integer', 'min:1'],
                        ...($action === 'repair' ? ['clock_in' => ['present', 'nullable', 'date_format:H:i'],
                            'clock_out' => ['present', 'nullable', 'date_format:H:i']] : []),
                    ],
                },
            ],
        };
        $data = $request->validate($rules);
        foreach (['employee', 'previous', 'proposal', 'report', 'replacement', 'source_row', 'target'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }

        return ['action' => $action] + $data;
    }

    public function daily(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'], 'q' => ['nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'in:complete,missing,gap,review'], 'department_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        return $this->data($this->attendance->daily($request->user(), $filters['date'] ?? null, $filters));
    }

    public function roster(Request $request): JsonResponse
    {
        $input = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'q' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        return $this->data($this->attendance->roster($request->user(), $input['date'], $input['q'] ?? ''));
    }

    public function imports(Request $request): JsonResponse
    {
        $this->validatePage($request);

        $input = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']]);

        return $this->data($this->attendance->imports($request->user(), $input['date'] ?? null));
    }

    public function history(Request $request, int $id): JsonResponse
    {
        $this->validatePage($request);

        return $this->data($this->attendance->historyDetail($request->user(), $id));
    }

    public function day(Request $request, int $employee): JsonResponse
    {
        $this->validatePage($request);
        $input = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return $this->data($this->attendance->dayDetail($request->user(), $employee, $input['date']));
    }

    public function mappings(Request $request): JsonResponse
    {
        $this->validatePage($request);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return $this->data($this->attendance->mappings($request->user(), $input['q'] ?? ''));
    }

    public function preview(Request $request): JsonResponse
    {
        $this->attendance->authorize($request->user(), 'attendance.import.manage');
        $input = $request->validate([
            'file' => ['required', 'file', 'max:'.(AttendanceWorkbook::MAX_BYTES / 1024)],
            'date' => ['required', 'date_format:Y-m-d'], 'date_confirmed' => ['required', 'accepted'], 'full_company' => ['required', 'accepted'],
        ]);

        return $this->data($this->attendance->preview($request->user(), $input['file'], $input['date']));
    }

    public function refresh(Request $request, string $preview): JsonResponse
    {
        return $this->data($this->attendance->refresh($request->user(), $preview));
    }

    public function apply(Request $request, string $preview): JsonResponse
    {
        $input = $request->validate([
            'request_key' => ['required', 'uuid'], 'plan_token' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'partial' => ['required', 'boolean'], ...$this->decisionRules(),
        ]);

        return $this->data($this->attendance->apply($request->user(), $preview, $input));
    }

    public function plan(Request $request, string $preview): JsonResponse
    {
        return $this->data($this->attendance->plan($request->user(), $preview, $request->validate([
            ...$this->decisionRules(), 'groups_confirmed' => ['sometimes', 'boolean'],
        ])));
    }

    private function decisionRules(): array
    {
        return [
            'token' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'decisions' => ['present', 'array', 'max:'.AttendanceWorkbook::MAX_ROWS],
            'decisions.*' => ['array:row,employee_id,replace,skip,manual'],
            'decisions.*.row' => ['required', 'integer', 'min:2', 'max:'.AttendanceWorkbook::MAX_ROWS, 'distinct'],
            'decisions.*.employee_id' => ['nullable', 'integer', 'min:1'],
            'decisions.*.replace' => ['sometimes', 'boolean'],
            'decisions.*.skip' => ['sometimes', 'boolean'],
            'decisions.*.manual' => ['sometimes', 'boolean'],
        ];
    }

    private function validatePage(Request $request): void
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
    }

    private function data(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }
}
