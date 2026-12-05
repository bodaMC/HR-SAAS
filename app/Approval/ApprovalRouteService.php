<?php

namespace App\Approval;

use App\Models\ApprovalRoute;
use App\Models\ApprovalRouteStep;
use App\Models\Company;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4.1.B: reading and saving a tenant's configured routes.
 *
 * Saving replaces the route's steps in one transaction and is always audited with the previous and the new
 * route, so a change can be explained later. Nothing is saved before the caller explicitly confirms.
 */
final class ApprovalRouteService
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function all(int $companyId): array
    {
        return ApprovalRoute::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->with(['steps.position', 'steps.employee'])
            ->orderBy('request_type')->orderByRaw('department_id IS NOT NULL')->orderBy('department_id')
            ->get()
            ->map(fn (ApprovalRoute $route) => $this->payload($route))
            ->all();
    }

    /** Retire a definition; submitted workflows retain their independent step snapshots. */
    public function retire(User $actor, int $id, array $data): array
    {
        $data = Validator::make($data, ['confirm' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'preview_fingerprint' => ['required_if:confirm,true', 'string']])->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $actor = app(BalancePolicyService::class)->authorize($actor, 'approval_routes.manage', true);
            abort_unless(Schema::hasColumn('approval_routes', 'retired_at'), 409);
            $route = ApprovalRoute::withoutGlobalScopes()->where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($id);
            $before = $this->payload($route);
            $fingerprint = hash('sha256', json_encode($before, JSON_THROW_ON_ERROR));
            $result = ['route_id' => $id, 'steps_preserved' => $route->steps->count(),
                'replacement_required' => $route->department_id === null,
                'submitted_workflows_changed' => false, 'preview_fingerprint' => $fingerprint];
            if (! ($data['confirm'] ?? false)) {
                return $result + ['preview' => true];
            }
            abort_unless(hash_equals($fingerprint, $data['preview_fingerprint']), 409);
            if (! $route->retired_at) {
                $route->update(['retired_at' => now(), 'updated_by' => $actor->id]);
                $this->audit->record('approval_route.retired', $route, $before, $this->payload($route), $actor, $data['reason']);
            }

            return $result + ['preview' => false];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(ApprovalRoute $route): array
    {
        $route->loadMissing(['steps.position', 'steps.employee']);

        return [
            'id' => $route->id,
            'retired_at' => $route->retired_at?->toISOString(),
            'request_type' => $route->request_type,
            'department_id' => $route->department_id ? (int) $route->department_id : null,
            'classification' => $route->classification(),
            'mode' => $route->mode(),
            'source' => $route->source,
            'reminders_enabled' => (bool) $route->reminders_enabled,
            'reminder_after_hours' => (int) $route->reminder_after_hours,
            'reminder_repeat_hours' => (int) $route->reminder_repeat_hours,
            // UAT-17: what the tenant actually configured, and what applies when nothing is configured.
            'substitute_exempt_leave_type_ids' => $route->substitute_exempt_leave_type_ids,
            'substitute_exempt_leave_types_effective' => $this->exemptLeaveTypes($route),
            'updated_at' => $route->updated_at?->toISOString(),
            'steps' => $route->steps->map(fn (ApprovalRouteStep $step) => [
                'step_order' => (int) $step->step_order,
                'source' => $step->source,
                'conditions' => $step->conditions ?: [ApprovalStepCondition::ALWAYS],
                'allow_alternative' => (bool) $step->allow_alternative,
                'position' => $step->position ? ['id' => $step->position->id, 'title' => $step->position->title] : null,
                'employee' => $step->employee ? [
                    'id' => $step->employee->id,
                    'name' => trim($step->employee->first_name.' '.$step->employee->last_name),
                    'employee_number' => $step->employee->employee_number,
                ] : null,
            ])->values()->all(),
        ];
    }

    /** @return list<array{id:int,code:string|null,name:string}> */
    private function exemptLeaveTypes(ApprovalRoute $route): array
    {
        if ($route->request_type !== ApprovalRequestType::LEAVE) {
            return [];
        }
        $ids = app(ApprovalRouteResolver::class)->substituteExemptLeaveTypeIds((int) $route->company_id);

        return LeaveType::query()->where('company_id', $route->company_id)->whereIn('id', $ids)
            ->orderBy('name')->get(['id', 'code', 'name'])
            ->map(fn (LeaveType $type) => ['id' => (int) $type->id, 'code' => $type->code, 'name' => $type->name])->all();
    }

    /**
     * Project-Based Routing exists to make project manager approval mandatory, and Administrative Routing exists to
     * leave it out. A route whose steps say the opposite would be a setting that silently does the wrong thing.
     *
     * @param  list<array<string, mixed>>  $steps
     */
    private function assertClassificationMatchesSteps(string $requestType, array $steps, ?string $classification): void
    {
        if (! in_array($requestType, [ApprovalRequestType::LEAVE, ApprovalRequestType::PERMISSION], true)) {
            return;
        }
        // Ordinary leave always starts with the requester's substitute (owner rule), so a route cannot drop or
        // reorder it. The approved executive leave recording is a separate request type and is not affected.
        if ($requestType === ApprovalRequestType::LEAVE && (($steps[0]['source'] ?? null) !== ApprovalStepSource::SUBSTITUTE
            || array_diff($steps[0]['conditions'] ?? [ApprovalStepCondition::ALWAYS], [ApprovalStepCondition::ALWAYS]) !== [])) {
            throw ValidationException::withMessages(['steps' => [__('approvals.route_substitute_required')]]);
        }
        // Leave and permission keep the direct manager whatever the project says (the approved department-head
        // condition still applies). A project manager can be added, never substituted for the direct manager.
        $keepsDirectManager = collect($steps)->contains(fn (array $step) => ($step['source'] ?? null) === ApprovalStepSource::DIRECT_MANAGER
            && array_intersect($step['conditions'] ?? [], [
                ApprovalStepCondition::HAS_PROJECT, ApprovalStepCondition::NO_PROJECT,
                ApprovalStepCondition::REQUESTER_IS_PROJECT_MANAGER, ApprovalStepCondition::REQUESTER_NOT_PROJECT_MANAGER,
            ]) === []);
        if (! $keepsDirectManager) {
            throw ValidationException::withMessages(['steps' => [__('approvals.direct_manager_required')]]);
        }
        if ($classification === null) {
            return;
        }
        $hasProject = collect($steps)->contains(fn (array $step) => ($step['source'] ?? null) === ApprovalStepSource::PROJECT_MANAGER);
        if ($classification === ApprovalRoutingMode::CLASSIFICATION_PROJECT_BASED && ! $hasProject) {
            throw ValidationException::withMessages(['steps' => [__('approvals.project_step_required')]]);
        }
        if ($classification === ApprovalRoutingMode::CLASSIFICATION_ADMINISTRATIVE && $hasProject) {
            throw ValidationException::withMessages(['steps' => [__('approvals.administrative_has_project_step')]]);
        }
    }

    /**
     * Save a route after explicit confirmation.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array<string, mixed>
     */
    public function save(User $actor, string $requestType, array $steps, bool $remindersEnabled, int $reminderAfterHours, int $reminderRepeatHours, string $source = 'manual', ?int $departmentId = null, ?string $classification = null, ?array $substituteExemptLeaveTypeIds = null): array
    {
        $this->assertClassificationMatchesSteps($requestType, $steps, $classification);

        return DB::transaction(function () use ($actor, $requestType, $steps, $remindersEnabled, $reminderAfterHours, $reminderRepeatHours, $source, $departmentId, $classification, $substituteExemptLeaveTypeIds) {
            Company::withoutGlobalScopes()->whereKey($actor->company_id)->lockForUpdate()->firstOrFail();
            $route = ApprovalRoute::withoutGlobalScopes()
                ->current()
                ->where('company_id', $actor->company_id)
                ->where('request_type', $requestType)
                ->when($departmentId === null, fn ($q) => $q->whereNull('department_id'), fn ($q) => $q->where('department_id', $departmentId))
                ->lockForUpdate()
                ->first();

            $before = $route ? $this->payload($route) : null;

            if (! $route) {
                $route = new ApprovalRoute;
                $route->company_id = $actor->company_id;
                $route->request_type = $requestType;
                $route->department_id = $departmentId;
            }

            $route->routing_classification = $classification;
            // UAT-17: the tenant decides which leave types skip the substitute step. Omitted means "leave it as it is".
            if ($substituteExemptLeaveTypeIds !== null) {
                $route->substitute_exempt_leave_type_ids = $requestType === ApprovalRequestType::LEAVE
                    ? array_values(array_unique($substituteExemptLeaveTypeIds)) : null;
            }

            $route->source = $source;
            $route->reminders_enabled = $remindersEnabled;
            $route->reminder_after_hours = $reminderAfterHours;
            $route->reminder_repeat_hours = $reminderRepeatHours;
            $route->updated_by = $actor->id;
            $route->save();

            $route->steps()->delete();

            $order = 1;
            foreach ($steps as $step) {
                ApprovalRouteStep::create([
                    'company_id' => $actor->company_id,
                    'approval_route_id' => $route->id,
                    'step_order' => $order++,
                    'source' => $step['source'],
                    'position_id' => $step['position_id'] ?? null,
                    'employee_id' => $step['employee_id'] ?? null,
                    'conditions' => $step['conditions'] ?? [ApprovalStepCondition::ALWAYS],
                    'allow_alternative' => (bool) ($step['allow_alternative'] ?? true),
                ]);
            }

            $after = $this->payload($route->fresh());
            $this->audit->record(
                $before === null ? 'approval_route.created' : 'approval_route.updated',
                $route,
                $before,
                $after,
                $actor,
            );

            return $after;
        });
    }
}
