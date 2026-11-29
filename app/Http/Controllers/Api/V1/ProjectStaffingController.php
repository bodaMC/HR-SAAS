<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Projects\ProjectAccess;
use App\Projects\ProjectBase;
use App\Projects\ProjectReadModel;
use App\Projects\ProjectStaffingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectStaffingController extends Controller
{
    public function __construct(private ProjectStaffingService $svc, private ProjectReadModel $read, private ProjectAccess $access) {}

    private function out(?array $d): JsonResponse
    {
        if ($d === null) {
            throw ProjectBase::deny(404, 'not_found');
        }

        return response()->json($d);
    }

    private function gate(Request $r): void
    {
        if (! $this->access->hasReadCapability($r->user())) {
            throw ProjectBase::deny(403, 'forbidden');
        }
    }

    public function team(Request $r, int $project): JsonResponse
    {
        $this->gate($r);

        return $this->out($this->read->team($r->user(), $project, $r->only(['show', 'role_class', 'department_id', 'q', 'subproject_id', 'phase_id'])));
    }

    public function management(Request $r, int $project): JsonResponse
    {
        $this->gate($r);
        if (! $this->read->visible($r->user(), $project)) {
            throw ProjectBase::deny(404, 'not_found');
        }

        return response()->json(['data' => $this->read->management($r->user(), $project)]);
    }

    public function matrix(Request $r, int $project): JsonResponse
    {
        $this->gate($r);
        $m = $this->read->matrix($r->user(), $project);

        return $m === null ? $this->out(null) : response()->json(['data' => $m]);
    }

    public function structure(Request $r, int $project): JsonResponse
    {
        $this->gate($r);
        $m = $this->read->structure($r->user(), $project);

        return $m === null ? $this->out(null) : response()->json(['data' => $m]);
    }

    public function history(Request $r, int $project): JsonResponse
    {
        $this->gate($r);
        $m = $this->read->history($r->user(), $project);
        if ($m === null) {
            return $this->out(null);
        }
        if (isset($m['forbidden'])) {
            throw ProjectBase::deny(403, 'forbidden');
        }

        return response()->json(['data' => $m]);
    }

    public function eligible(Request $r, int $project): JsonResponse
    {
        $this->gate($r);

        return $this->out($this->read->eligibleEmployees($r->user(), $project, $r->only(['q', 'department_id', 'job_title_id'])));
    }

    public function assign(Request $r, int $project): JsonResponse
    {
        $v = $r->validate([
            'assignments' => ['required', 'array', 'min:1', 'max:200'],
            'assignments.*.employee_id' => ['required', 'integer'],
            'assignments.*.project_role_id' => ['required', 'integer'],
            'assignments.*.scope_type' => ['nullable', 'in:project,subproject,phase'],
            'assignments.*.subproject_id' => ['nullable', 'integer'],
            'assignments.*.phase_id' => ['nullable', 'integer'],
            'assignments.*.starts_on' => ['nullable', 'date'],
            'assignments.*.ends_on' => ['nullable', 'date'],
            'assignments.*.notes' => ['nullable', 'string', 'max:1000'],
            'assignments.*.allocation_percent' => ['prohibited'],
            'assignments.*.allocation' => ['prohibited'],
        ]);
        $rows = $this->svc->assign($r->user(), $project, $v['assignments']);

        return response()->json(['data' => ['created' => collect($rows)->pluck('id')->all()]], 201);
    }

    public function end(Request $r, int $project, int $assignment): JsonResponse
    {
        $v = $r->validate(['ends_on' => ['nullable', 'date'], 'reason' => ['nullable', 'string']]);
        $a = $this->svc->end($r->user(), $project, $assignment, $v['ends_on'] ?? null, $v['reason'] ?? null);

        return response()->json(['data' => ['id' => $a->id, 'status' => $a->status, 'ends_on' => $a->ends_on?->toDateString()]]);
    }

    public function note(Request $r, int $project, int $assignment): JsonResponse
    {
        $v = $r->validate(['notes' => ['nullable', 'string', 'max:1000']]);
        $a = $this->svc->updateNote($r->user(), $project, $assignment, $v['notes'] ?? null);

        return response()->json(['data' => ['id' => $a->id]]);
    }

    public function correct(Request $r, int $project, int $assignment): JsonResponse
    {
        $v = $r->validate(['reason' => ['required', 'string', 'max:500'], 'project_role_id' => ['sometimes', 'integer'], 'starts_on' => ['sometimes', 'nullable', 'date'], 'ends_on' => ['sometimes', 'nullable', 'date'], 'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'allocation_percent' => ['prohibited'], 'allocation' => ['prohibited']]);
        $a = $this->svc->correct($r->user(), $project, $assignment, $v);

        return response()->json(['data' => ['id' => $a->id, 'replaces' => $assignment, 'correction_id' => $a->correction_id]]);
    }

    public function voidIt(Request $r, int $project, int $assignment): JsonResponse
    {
        $v = $r->validate(['reason' => ['required', 'string', 'max:500']]);
        $a = $this->svc->voidAssignment($r->user(), $project, $assignment, $v['reason']);

        return response()->json(['data' => ['id' => $a->id, 'status' => $a->status]]);
    }

    public function replace(Request $r, int $project, int $assignment): JsonResponse
    {
        $v = $r->validate(['employee_id' => ['required', 'integer'], 'effective_on' => ['nullable', 'date'], 'project_role_id' => ['sometimes', 'integer'], 'ends_on' => ['nullable', 'date'], 'reason' => ['nullable', 'string', 'max:500'], 'allocation_percent' => ['prohibited']]);
        $a = $this->svc->replace($r->user(), $project, $assignment, $v);

        return response()->json(['data' => ['id' => $a->id, 'replaces' => $assignment, 'starts_on' => $a->starts_on->toDateString()]], 201);
    }

    public function employeeImpact(Request $r, int $employee): JsonResponse
    {
        $action = $r->query('action', 'terminate');
        $e = Employee::withoutGlobalScopes()->where('company_id', $r->user()->company_id)->whereKey($employee)->whereNull('deleted_at')->first();
        if (! $e) {
            throw ProjectBase::deny(404, 'not_found');
        }
        $this->authorize($action === 'delete' ? 'delete' : 'update', $e);

        $date = $action === 'terminate' ? $r->query('date') : null;
        if ($date !== null && (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
            throw ProjectBase::deny(422, 'invalid_date');
        }

        return $this->out($this->read->employeeImpact($r->user(), $employee, $date));
    }

    public function mine(Request $r): JsonResponse
    {
        return response()->json($this->read->mine($r->user()));
    }

    public function employeeProjects(Request $r, int $employee): JsonResponse
    {
        return $this->out($this->read->employeeTab($r->user(), $employee));
    }
}
