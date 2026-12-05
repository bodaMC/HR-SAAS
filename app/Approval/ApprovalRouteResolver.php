<?php

namespace App\Approval;

use App\Models\ApprovalRoute;
use App\Models\ApprovalRouteStep;
use App\Models\ApprovalWorkflowStep;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\OrgPosition;
use App\Models\OrgPositionAssignment;
use App\Models\Project;
use App\Models\ProjectAssignment;
use App\Projects\ProjectAccess;
use App\Services\Workflow\ApproverEligibility;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4.1.B: turns a configured route into the ordered approvers for one submission.
 *
 * Rules this resolver holds to:
 * - a step whose conditions do not hold is not part of this submission;
 * - a required step is never skipped because its approver is missing: it stays in the route as an unresolved
 *   step, which is what asks HR to resolve it;
 * - an acting or deputy holder covers an unavailable one, and only then is the step unresolved;
 * - the requester never approves their own request, and the same person is never asked twice.
 */
final class ApprovalRouteResolver
{
    public const RESOLVED = 'resolved';

    public const ALTERNATIVE = 'alternative';

    public const UNRESOLVED = 'unresolved';

    public const INVALID_ALTERNATIVE = 'invalid_alternative';

    /** Which project management role is asked first when a project has more than one. */
    private const PROJECT_MANAGER_RANK = [
        'main_manager' => 0,
        'acting_manager' => 1,
        'additional_manager' => 2,
        'deputy_manager' => 3,
        'assistant_manager' => 4,
    ];

    public function __construct(private ApproverEligibility $eligibility) {}

    /**
     * @return array{
     *     steps: list<array<string, mixed>>,
     *     removed: list<array<string, mixed>>,
     *     issues: list<string>,
     *     invalid_alternatives: list<int>,
     *     stale_alternatives: list<int>
     * }
     */
    public function resolve(ApprovalRoute $route, ApprovalRouteContext $context): array
    {
        $route->loadMissing('steps');

        $out = ['steps' => [], 'removed' => [], 'issues' => [], 'invalid_alternatives' => [], 'stale_alternatives' => []];
        $used = [];
        $order = 0;
        $alternativeOrders = [];

        foreach ($route->steps->sortBy('step_order') as $step) {
            $order++;
            $conditions = $this->conditionsOf($step);

            if (! ApprovalStepCondition::allMatch($conditions, $context)) {
                $out['removed'][] = ['step_order' => $order, 'source' => $step->source, 'reason' => 'condition_not_met', 'conditions' => $conditions];

                continue;
            }

            // UAT-17 (owner decision): casual and sick leave do not pass through the substitute step, and annual leave
            // keeps it. The skip is a routing decision for this submission only, so no existing workflow is rewritten.
            if ($this->substituteStepSkipped($step, $context)) {
                $out['removed'][] = ['step_order' => $order, 'source' => $step->source, 'reason' => 'substitute_not_required_for_leave_type', 'conditions' => $conditions];

                continue;
            }

            if ($step->allow_alternative) {
                $alternativeOrders[] = $order;
            }

            $chosen = $step->allow_alternative && isset($context->alternatives[$order])
                ? (int) $context->alternatives[$order] : null;

            if ($chosen !== null) {
                $candidate = $this->employeeInTenant($chosen, $context->companyId);
                if (! $candidate || $candidate->id === $context->employee->id || ! $this->alternativeAllowed($step, $candidate, $context)) {
                    $out['invalid_alternatives'][] = $order;
                    $out['steps'][] = $this->present($order, $step, $conditions, self::INVALID_ALTERNATIVE, 'alternative_ineligible', null);

                    continue;
                }
                if (isset($used[$candidate->id])) {
                    $out['removed'][] = ['step_order' => $order, 'source' => $step->source, 'reason' => 'duplicate_approver'];

                    continue;
                }
                $used[$candidate->id] = true;
                $out['steps'][] = $this->present($order, $step, $conditions, self::ALTERNATIVE, null, $candidate);

                continue;
            }

            $candidate = $this->candidateFor($step, $context);

            if ($candidate['employee'] === null) {
                $out['issues'][] = (string) $candidate['issue'];
                $out['steps'][] = $this->present($order, $step, $conditions, self::UNRESOLVED, $candidate['issue'], null);

                continue;
            }

            $approver = $candidate['employee'];

            if ($approver->id === $context->employee->id) {
                $out['removed'][] = ['step_order' => $order, 'source' => $step->source, 'reason' => 'self_approval'];

                continue;
            }

            $why = $this->ineligibleReason($step->source, $approver, $context);
            if ($why !== null) {
                $out['issues'][] = $why;
                $out['steps'][] = $this->present($order, $step, $conditions, self::UNRESOLVED, $why, $approver);

                continue;
            }

            if (isset($used[$approver->id])) {
                $out['removed'][] = ['step_order' => $order, 'source' => $step->source, 'reason' => 'duplicate_approver'];

                continue;
            }

            $used[$approver->id] = true;
            $out['steps'][] = $this->present($order, $step, $conditions, self::RESOLVED, null, $approver);
        }

        // A preview that named a step the route no longer offers must not be applied silently.
        foreach (array_keys($context->alternatives) as $chosenOrder) {
            if (! in_array((int) $chosenOrder, $alternativeOrders, true)) {
                $out['stale_alternatives'][] = (int) $chosenOrder;
            }
        }

        return $out;
    }

    private function substituteStepSkipped(ApprovalRouteStep $step, ApprovalRouteContext $context): bool
    {
        if ($step->source !== ApprovalStepSource::SUBSTITUTE || $context->requestType !== ApprovalRequestType::LEAVE || $context->leaveTypeId === null) {
            return false;
        }

        return in_array($context->leaveTypeId, $this->substituteExemptLeaveTypeIds($context->companyId), true);
    }

    /**
     * Leave types whose submissions skip the substitute step. A saved list wins; otherwise the product default the owner
     * approved applies: casual and sick. A type that no longer exists simply never matches.
     *
     * @return list<int>
     */
    public function substituteExemptLeaveTypeIds(int $companyId): array
    {
        $configured = ApprovalRoute::query()->where('company_id', $companyId)
            ->current()->whereNull('department_id')
            ->where('request_type', ApprovalRequestType::LEAVE)->value('substitute_exempt_leave_type_ids');
        if (is_array($configured)) {
            return array_values(array_map('intval', $configured));
        }

        return LeaveType::query()->where('company_id', $companyId)
            ->where(fn ($query) => $query->accountingCategory('CASUAL')->orWhere(fn ($sick) => $sick->accountingCategory('SICK')))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** The approver and employee id of every resolved step, in order, for the workflow snapshot. */
    public function workflowSteps(ApprovalRoute $route, ApprovalRouteContext $context): array
    {
        $resolved = $this->resolve($route, $context);

        return array_map(fn (array $step) => [
            'role_type' => $step['source'],
            'approver_employee_id' => $step['approver_employee_id'],
        ], $resolved['steps']);
    }

    /**
     * @return list<string>
     */
    private function conditionsOf(ApprovalRouteStep $step): array
    {
        $conditions = $step->conditions;

        return is_array($conditions) && $conditions !== [] ? array_values(array_map('strval', $conditions)) : [ApprovalStepCondition::ALWAYS];
    }

    /**
     * @return array{employee: ?Employee, issue: ?string}
     */
    private function candidateFor(ApprovalRouteStep $step, ApprovalRouteContext $context): array
    {
        return match ($step->source) {
            ApprovalStepSource::DIRECT_MANAGER => $this->managerHolder($context, false),
            ApprovalStepSource::ACTING_MANAGER => $this->managerHolder($context, true),
            ApprovalStepSource::DEPARTMENT_MANAGER => $this->departmentHead($context),
            ApprovalStepSource::PROJECT_MANAGER => $this->projectManager($step, $context),
            ApprovalStepSource::EXECUTIVE_POSITION => $this->configuredPositionHolder($step, $context),
            ApprovalStepSource::DESIGNATED_APPROVER => $this->configuredEmployee($step, $context, 'missing_designated_approver'),
            ApprovalStepSource::HR => $step->employee_id
                ? $this->configuredEmployee($step, $context, 'hr_resolution_required')
                : $this->missing('hr_resolution_required'),
            ApprovalStepSource::SUBSTITUTE => $this->substitute($context),
            default => $this->missing('unknown_source'),
        };
    }

    /**
     * @return array{employee: ?Employee, issue: ?string}
     */
    private function managerHolder(ApprovalRouteContext $context, bool $actingOnly): array
    {
        $placement = $this->primaryPlacement($context);
        if (! $placement) {
            return $this->missing('missing_direct_manager');
        }

        $position = $this->managerPositionOf((int) $placement->position_id, $context->companyId);
        if (! $position) {
            return $this->missing('missing_direct_manager');
        }

        $assignments = $this->assignmentsFor((int) $position->id, $context);
        if ($actingOnly) {
            $assignments = $assignments->filter(fn ($a) => in_array($a->type, ['acting', 'deputy'], true))->values();
            if ($assignments->isEmpty()) {
                return $this->missing('missing_acting_manager');
            }
        } elseif ($assignments->isEmpty()) {
            return $this->missing('vacant_manager_position');
        }

        return $this->pickHolder($assignments, $context, $actingOnly ? ApprovalStepSource::ACTING_MANAGER : ApprovalStepSource::DIRECT_MANAGER);
    }

    /**
     * @return array{employee: ?Employee, issue: ?string}
     */
    private function departmentHead(ApprovalRouteContext $context): array
    {
        $departmentId = $context->employee->department_id;
        if (! $departmentId) {
            return $this->missing('missing_department');
        }

        $department = Department::withoutGlobalScopes()
            ->where('company_id', $context->companyId)->find($departmentId);
        if (! $department) {
            return $this->missing('missing_department');
        }

        if ($department->hod_employee_id) {
            $employee = $this->employeeInTenant((int) $department->hod_employee_id, $context->companyId);
            if ($employee) {
                return ['employee' => $employee, 'issue' => null];
            }
        }

        $heads = Employee::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('department_id', $departmentId)
            ->where('is_hod', true)
            ->whereNull('deleted_at')
            ->where('employment_status', '!=', 'terminated')
            ->limit(2)->get();

        if ($heads->count() === 1) {
            return ['employee' => $heads->first(), 'issue' => null];
        }

        return $this->missing($heads->count() > 1 ? 'ambiguous_department_manager' : 'missing_department_manager');
    }

    /**
     * @return array{employee: ?Employee, issue: ?string}
     */
    private function projectManager(ApprovalRouteStep $step, ApprovalRouteContext $context): array
    {
        if ($context->projectId === null) {
            return $this->missing('missing_project');
        }

        $project = Project::withoutGlobalScopes()
            ->where('company_id', $context->companyId)->find($context->projectId);
        if (! $project) {
            return $this->missing('missing_project');
        }

        $date = $context->date();
        $rows = ProjectAssignment::query()
            ->where('company_id', $context->companyId)
            ->where('project_id', $context->projectId)
            ->where('status', 'active')
            ->whereIn('role_class', ProjectAccess::MANAGEMENT)
            ->where('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))
            ->get()
            ->sortBy(fn ($row) => self::PROJECT_MANAGER_RANK[$row->role_class] ?? 99)
            ->values();

        if ($rows->isNotEmpty()) {
            $candidates = $rows;
            $employees = Employee::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->whereIn('id', $candidates->pluck('employee_id')->unique()->all())
                ->with('user')->get()->keyBy('id');
            $eligible = $candidates
                ->map(fn ($row) => $employees->get((int) $row->employee_id))
                ->filter(fn (?Employee $e) => $e && $this->eligibility->reason($e, $context->companyId, $date, ! ApprovalStepSource::permissionExempt(ApprovalStepSource::PROJECT_MANAGER)) === null)
                ->values();

            // The highest ranked role that has an eligible holder is asked; a lower ranked deputy covers an
            // unavailable main manager, and only when nobody holds the role is the step unresolved.
            if ($eligible->isNotEmpty()) {
                $rank = $rows->firstWhere('employee_id', $eligible->first()->id)->role_class;
                $ids = $rows->where('role_class', $rank)->pluck('employee_id');
                $eligible = $eligible->whereIn('id', $ids)->unique('id')->values();
            }
            if ($eligible->count() === 1) {
                return ['employee' => $eligible->first(), 'issue' => null];
            }
            if ($eligible->count() > 1) {
                return $this->missing('ambiguous_project_manager');
            }

            $first = $employees->get((int) $candidates->first()->employee_id);
            if ($first) {
                return ['employee' => $first, 'issue' => null];
            }
        }

        // Legacy projects created before Phase 3.5 staffing carry the project engineer directly on the record.
        if ($project->project_engineer_id) {
            $employee = $this->employeeInTenant((int) $project->project_engineer_id, $context->companyId);
            if ($employee) {
                return ['employee' => $employee, 'issue' => null];
            }
        }

        return $this->missing('missing_project_manager');
    }

    /**
     * @return array{employee: ?Employee, issue: ?string}
     */
    private function configuredPositionHolder(ApprovalRouteStep $step, ApprovalRouteContext $context): array
    {
        if (! $step->position_id) {
            return $this->missing('missing_executive_position');
        }

        $position = OrgPosition::withoutGlobalScopes()
            ->where('company_id', $context->companyId)->find($step->position_id);
        if (! $position || $position->status !== 'active') {
            return $this->missing('missing_executive_position');
        }

        $assignments = $this->assignmentsFor((int) $position->id, $context);
        if ($assignments->isEmpty()) {
            return $this->missing('vacant_position');
        }

        return $this->pickHolder($assignments, $context, ApprovalStepSource::EXECUTIVE_POSITION);
    }

    /**
     * @return array{employee: ?Employee, issue: ?string}
     */
    private function configuredEmployee(ApprovalRouteStep $step, ApprovalRouteContext $context, string $issue): array
    {
        $employee = $step->employee_id
            ? $this->employeeInTenant((int) $step->employee_id, $context->companyId)
            : null;

        return $employee ? ['employee' => $employee, 'issue' => null] : $this->missing($issue);
    }

    /**
     * @return array{employee: ?Employee, issue: ?string}
     */
    private function substitute(ApprovalRouteContext $context): array
    {
        if ($context->substituteEmployeeId === null) {
            return $this->missing('missing_substitute');
        }

        $employee = $this->employeeInTenant($context->substituteEmployeeId, $context->companyId);
        if (! $employee) {
            return $this->missing('missing_substitute');
        }
        if ($employee->id === $context->employee->id) {
            return $this->missing('substitute_is_requester');
        }
        if (! ApproverEligibility::substituteDepartmentAllowed($context->employee, $employee)) {
            throw ValidationException::withMessages(['substitute_employee_id' => [__('approvals.substitute_department_ineligible')]]);
        }

        return ['employee' => $employee, 'issue' => null];
    }

    public function administrativeCandidates(ApprovalWorkflowStep $step, ApprovalRouteContext $context): Collection
    {
        $date = $context->date();
        $ids = null;
        if (in_array($step->role_type, [ApprovalStepSource::DIRECT_MANAGER, ApprovalStepSource::ACTING_MANAGER], true)) {
            $placement = $this->primaryPlacement($context);
            $position = $placement ? $this->managerPositionOf((int) $placement->position_id, $context->companyId) : null;
            $assignments = $position ? $this->assignmentsFor((int) $position->id, $context) : collect();
            if ($step->role_type === ApprovalStepSource::ACTING_MANAGER) {
                $assignments = $assignments->whereIn('type', ['acting', 'deputy']);
            }
            $ids = $assignments->pluck('employee_id')->all();
        } elseif ($step->role_type === ApprovalStepSource::PROJECT_MANAGER) {
            $ids = ProjectAssignment::where('company_id', $context->companyId)->where('project_id', $context->projectId)
                ->where('status', 'active')->whereIn('role_class', ProjectAccess::MANAGEMENT)
                ->where('starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->pluck('employee_id')->all();
            $legacy = Project::where('company_id', $context->companyId)->find($context->projectId)?->project_engineer_id;
            if ($legacy) {
                $ids[] = $legacy;
            }
        } elseif ($step->role_type === ApprovalStepSource::EXECUTIVE_POSITION) {
            $route = ApprovalRoute::forType($context->companyId, $context->requestType, $context->employee->department_id);
            $positionIds = $route?->steps->where('source', ApprovalStepSource::EXECUTIVE_POSITION)->pluck('position_id')->filter()->all();
            $positions = OrgPosition::where('company_id', $context->companyId)->where('status', 'active')->where('kind', 'position');
            if ($positionIds) {
                $positions->whereIn('id', $positionIds);
            } else {
                $positions->whereNull('parent_id');
            }
            $ids = OrgPositionAssignment::where('company_id', $context->companyId)->whereIn('position_id', $positions->select('id'))
                ->where('status', 'active')->whereIn('type', ['primary', 'acting', 'deputy'])
                ->where('starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->pluck('employee_id')->all();
        } elseif ($step->role_type === ApprovalStepSource::DEPARTMENT_MANAGER) {
            $ids = array_filter([$this->departmentHead($context)['employee']?->id]);
        }

        return Employee::where('company_id', $context->companyId)->with('user')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->where('id', '!=', $context->employee->id)->orderBy('first_name')->get()
            ->filter(fn (Employee $e) => $this->ineligibleReason($step->role_type, $e, $context) === null
                && ($step->role_type !== ApprovalStepSource::SUBSTITUTE || ApproverEligibility::substituteDepartmentAllowed($context->employee, $e)));
    }

    private function primaryPlacement(ApprovalRouteContext $context): ?OrgPositionAssignment
    {
        $date = $context->date();
        $base = fn () => OrgPositionAssignment::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('employee_id', $context->employee->id)
            ->where('status', 'active')
            ->where('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date));

        return $base()->where('is_primary_placement', true)->first()
            ?? $base()->where('type', 'primary')->first();
    }

    private function managerPositionOf(int $positionId, int $companyId): ?OrgPosition
    {
        $child = OrgPosition::withoutGlobalScopes()->where('company_id', $companyId)->find($positionId);
        $guard = 0;

        while ($child && $child->parent_id && $guard++ < 25) {
            $parent = OrgPosition::withoutGlobalScopes()->where('company_id', $companyId)->find($child->parent_id);
            if (! $parent || $parent->status !== 'active') {
                return null;
            }
            if ($parent->kind === 'body') {
                $child = $parent;

                continue;
            }

            return $parent;
        }

        return null;
    }

    /**
     * @return Collection<int, OrgPositionAssignment>
     */
    private function assignmentsFor(int $positionId, ApprovalRouteContext $context): Collection
    {
        $date = $context->date();

        return OrgPositionAssignment::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('position_id', $positionId)
            ->where('status', 'active')
            ->where('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))
            ->with('employee.user')
            ->get()
            ->filter(fn ($a) => $a->employee !== null)
            ->sortBy(fn ($a) => match ($a->type) {
                'acting' => 0,
                'primary' => 1,
                default => 2,
            })
            ->values();
    }

    /**
     * @param  Collection<int, OrgPositionAssignment>  $assignments
     * @return array{employee: ?Employee, issue: ?string}
     */
    private function pickHolder(Collection $assignments, ApprovalRouteContext $context, string $source): array
    {
        $date = $context->date();

        foreach ($assignments as $assignment) {
            if ($this->eligibility->reason($assignment->employee, $context->companyId, $date, ! ApprovalStepSource::permissionExempt($source)) === null) {
                return ['employee' => $assignment->employee, 'issue' => null];
            }
        }

        // Nobody currently covering the position may approve. Keep the first holder so the step records who it
        // was meant for; the step stays unresolved and HR resolves it.
        return ['employee' => $assignments->first()->employee, 'issue' => null];
    }

    /**
     * A requester may nominate an alternative approver, but the nomination never creates managerial authority.
     * A person with the substitute or relationship based authority (the step's own holder) is accepted as the
     * holder; anyone else must hold the explicit approval permission, which is the supported delegation. An
     * unrelated colleague without that permission is refused, so choosing them for a manager step, or for two
     * steps that would then be folded into one, cannot make them an approver.
     */
    private function alternativeAllowed(ApprovalRouteStep $step, Employee $candidate, ApprovalRouteContext $context): bool
    {
        // A generic approval permission never authorizes a requester-selected alternative (F1). The nominee must stand in the
        // step's own managerial relationship: hold an active assignment (primary, acting or deputy) on the manager position
        // of a direct or acting manager step, or be the step's authoritative holder for any other managerial source.
        // The tenant has no scoped delegation model, so an explicit delegation is not accepted here (owner decision pending).
        if (! ApprovalStepSource::permissionExempt($step->source) || $step->source === ApprovalStepSource::SUBSTITUTE) {
            return false;
        }
        if ($this->ineligibleReason($step->source, $candidate, $context) !== null) {
            return false;
        }
        if (in_array($step->source, [ApprovalStepSource::DIRECT_MANAGER, ApprovalStepSource::ACTING_MANAGER], true)) {
            $placement = $this->primaryPlacement($context);
            $position = $placement ? $this->managerPositionOf((int) $placement->position_id, $context->companyId) : null;

            return $position !== null
                && $this->assignmentsFor((int) $position->id, $context)->contains(fn ($a) => (int) $a->employee_id === (int) $candidate->id);
        }
        $holder = $this->candidateFor($step, $context)['employee'];

        return $holder !== null && (int) $holder->id === (int) $candidate->id;
    }

    private function ineligibleReason(string $source, Employee $employee, ApprovalRouteContext $context): ?string
    {
        return $this->eligibility->reason($employee, $context->companyId, $context->date(), ! ApprovalStepSource::permissionExempt($source));
    }

    private function employeeInTenant(int $employeeId, int $companyId): ?Employee
    {
        return Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->with('user')
            ->find($employeeId);
    }

    /**
     * @return array{employee: null, issue: string}
     */
    private function missing(string $issue): array
    {
        return ['employee' => null, 'issue' => $issue];
    }

    /**
     * @param  list<string>  $conditions
     * @return array<string, mixed>
     */
    private function present(int $order, ApprovalRouteStep $step, array $conditions, string $status, ?string $issue, ?Employee $employee): array
    {
        return [
            'step_order' => $order,
            'source' => $step->source,
            'conditions' => $conditions,
            'allow_alternative' => (bool) $step->allow_alternative,
            'status' => $status,
            'issue' => $issue,
            'approver_employee_id' => $employee?->id,
            'approver' => $employee ? $this->describe($employee) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Employee $employee): array
    {
        $employee->loadMissing(['user', 'jobTitle', 'department']);

        return [
            'id' => $employee->id,
            'name' => trim($employee->first_name.' '.$employee->last_name),
            'employee_number' => $employee->employee_number,
            'job_title' => $employee->jobTitle?->name,
            'department' => $employee->department?->name,
        ];
    }
}
