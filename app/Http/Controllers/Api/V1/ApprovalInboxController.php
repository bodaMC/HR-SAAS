<?php

namespace App\Http\Controllers\Api\V1;

use App\Approval\ApprovalStepSource;
use App\Http\Controllers\Controller;
use App\Models\ApprovalWorkflowStep;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PermissionRequest;
use App\Models\User;
use App\Rbac\PermissionResolver;
use App\Services\Workflow\ApprovalWorkflowTransitionService;
use App\Services\Workflow\ApproverEligibility;
use App\Services\Workflow\RequestCancellation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Phase 4.1.C: the read models behind the Approval Center and the HR request screens.
 *
 * Every scope is filtered to the caller's tenant by the models' tenant scope and by an explicit company
 * filter, and every capability flag mirrors the rule the transition service enforces, so the interface never
 * offers an action the API refuses.
 */
class ApprovalInboxController extends Controller
{
    public function __construct(
        private ApprovalWorkflowTransitionService $transition,
        private ApproverEligibility $eligibility
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = (string) $request->query('scope', 'pending');
        $employee = $user->employee;

        // An administrator without an employee record has no approval tasks of their own: an empty list, not an error.
        if ($scope === 'pending' && ! $employee) {
            return response()->json(['scope' => $scope, 'data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 0]]);
        }

        $query = match ($scope) {
            'pending' => $this->pendingQuery($employee),
            'completed' => $this->completedQuery($user),
            'unresolved' => $this->unresolvedQuery($user),
            'legacy' => $this->legacyQuery($user),
            default => null,
        };

        abort_if($query === null, 422, __('approvals.scope_unknown'));
        if ($request->filled('request_id')) {
            $filter = $request->validate(['request_id' => ['required', 'integer', 'min:1'], 'request_type' => ['required', 'in:leave,permission']]);
            $model = $filter['request_type'] === 'leave' ? LeaveRequest::class : PermissionRequest::class;
            $query->whereHas('workflow', fn ($q) => $q->where('approvable_type', $model)->where('approvable_id', $filter['request_id']));
        }

        if ($scope === 'unresolved') {
            $rows = $query->with('workflow.approvable')->get()->filter(fn ($step) => $this->transition->requiresResolution($step->workflow, $step, $step->workflow->approvable))->values();
            $page = max(1, $request->integer('page', 1));
            $paginator = new LengthAwarePaginator($rows->slice(($page - 1) * 20, 20), $rows->count(), 20, $page);
        } else {
            $paginator = $query->paginate(20);
        }

        return response()->json([
            'scope' => $scope,
            'data' => $this->items($paginator->items(), $user),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    private function pendingQuery(Employee $employee)
    {
        return ApprovalWorkflowStep::query()
            ->with(['workflow', 'approverEmployee.user', 'actionedBy'])
            ->where('status', 'pending')
            ->where('approver_employee_id', $employee->id)
            ->whereHas('workflow', fn ($q) => $q->where('status', 'pending')
                ->whereColumn('approval_workflows.current_step_order', 'approval_workflow_steps.step_order'))
            ->orderBy('created_at');
    }

    private function completedQuery(User $user)
    {
        return ApprovalWorkflowStep::query()
            ->with(['workflow', 'approverEmployee.user', 'actionedBy'])
            ->where('actioned_by_user_id', $user->id)
            ->whereIn('status', ['approved', 'rejected'])
            ->orderByDesc('actioned_at');
    }

    private function unresolvedQuery(User $user)
    {
        abort_unless(PermissionResolver::has($user, 'requests.resolve'), 403);

        return ApprovalWorkflowStep::query()
            ->with(['workflow', 'approverEmployee.user', 'actionedBy'])
            ->where('status', 'pending')
            ->whereHas('workflow', fn ($q) => $q->where('status', 'pending')
                ->whereColumn('approval_workflows.current_step_order', 'approval_workflow_steps.step_order'))
            ->orderBy('created_at');
    }

    /**
     * Requests whose workflow was created before Phase 4.1.A: no submitter, and a sequence that has to be
     * repaired before the request can move.
     */
    private function legacyQuery(User $user)
    {
        abort_unless(PermissionResolver::has($user, 'requests.resolve'), 403);

        return ApprovalWorkflowStep::query()
            ->with(['workflow', 'approverEmployee.user', 'actionedBy'])
            ->where('status', 'pending')
            ->whereHas('workflow', fn ($q) => $q->where('status', 'pending')
                ->whereNull('submitted_by_user_id')
                ->whereColumn('approval_workflows.current_step_order', 'approval_workflow_steps.step_order'))
            ->orderBy('created_at');
    }

    /**
     * @param  array<int, ApprovalWorkflowStep>  $steps
     * @return list<array<string, mixed>>
     */
    private function items(array $steps, User $user): array
    {
        $leaveIds = [];
        $permissionIds = [];

        foreach ($steps as $step) {
            $workflow = $step->workflow;
            if (! $workflow) {
                continue;
            }
            if ($workflow->approvable_type === LeaveRequest::class) {
                $leaveIds[] = (int) $workflow->approvable_id;
            } elseif ($workflow->approvable_type === PermissionRequest::class) {
                $permissionIds[] = (int) $workflow->approvable_id;
            }
        }

        $leaves = $leaveIds === [] ? collect() : LeaveRequest::with(['employee', 'leaveType', 'project'])
            ->whereIn('id', $leaveIds)->get()->keyBy('id');
        $permissions = $permissionIds === [] ? collect() : PermissionRequest::with(['employee', 'project'])
            ->whereIn('id', $permissionIds)->get()->keyBy('id');

        $canResolve = PermissionResolver::has($user, 'requests.resolve') || PermissionResolver::has($user, 'requests.reroute');
        $canIntervene = PermissionResolver::has($user, 'requests.intervene');
        // UAT-22: an approver sees that private evidence is attached, never the reference itself. HR holds the reference.
        $canSeeEvidence = PermissionResolver::has($user, 'employees.view_personal_data');

        $out = [];
        foreach ($steps as $step) {
            $workflow = $step->workflow;
            if (! $workflow) {
                continue;
            }
            $request = $workflow->approvable_type === LeaveRequest::class
                ? $leaves->get((int) $workflow->approvable_id)
                : $permissions->get((int) $workflow->approvable_id);
            if (! $request) {
                continue;
            }

            $isCurrent = $workflow->status === 'pending' && (int) $workflow->current_step_order === (int) $step->step_order;
            $requiresResolution = $isCurrent && $this->transition->requiresResolution($workflow, $step, $request);
            $day = $request instanceof LeaveRequest ? $request->start_date : $request->date;
            $isMyStep = $step->approver_employee_id !== null
                && $step->approverEmployee?->user_id === $user->id
                && (ApprovalStepSource::permissionExempt((string) $step->role_type)
                    ? $this->eligibility->isEligibleSubstitute($step->approverEmployee, (int) $workflow->company_id, $day)
                    : $this->eligibility->isEligible($step->approverEmployee, (int) $workflow->company_id, $day));

            $out[] = [
                'step' => [
                    'id' => $step->id,
                    'step_order' => (int) $step->step_order,
                    'source' => $step->role_type,
                    'status' => $step->status,
                    'comments' => $step->comments,
                    'actioned_at' => $step->actioned_at?->toISOString(),
                    'actioned_by' => $step->actionedBy ? ['id' => $step->actionedBy->id, 'name' => $step->actionedBy->name] : null,
                    'approver' => $step->approverEmployee ? [
                        'id' => $step->approverEmployee->id,
                        'name' => trim($step->approverEmployee->first_name.' '.$step->approverEmployee->last_name),
                    ] : null,
                    'requires_resolution' => $requiresResolution,
                ],
                'workflow' => [
                    'id' => $workflow->id,
                    'status' => $workflow->status,
                    'current_step_order' => (int) $workflow->current_step_order,
                    'total_steps' => (int) $workflow->total_steps,
                    'legacy' => $workflow->submitted_by_user_id === null,
                ],
                'request' => $request instanceof LeaveRequest
                    ? [
                        'type' => 'leave',
                        'id' => $request->id,
                        'uuid' => $request->uuid,
                        'status' => $request->status,
                        'employee' => $this->employee($request->employee),
                        'leave_type' => $request->leaveType?->name,
                        'evidence_reference' => $canSeeEvidence || $request->employee?->user_id === $user->id ? $request->evidence_reference : null,
                        'has_evidence' => $request->evidence_reference !== null,
                        'special_event_date' => $request->special_event_date?->toDateString(),
                        'start_date' => $request->start_date?->format('Y-m-d'),
                        'end_date' => $request->end_date?->format('Y-m-d'),
                        'deducted_leave_days' => (float) $request->deducted_leave_days,
                        'policy_exceptions' => $request->policy_exceptions ?? [],
                        'project' => $request->project?->name,
                        'reason' => $request->reason,
                        'rejection_reason' => $request->rejection_reason,
                        'created_at' => $request->created_at?->toISOString(),
                    ]
                    : [
                        'type' => 'permission',
                        'id' => $request->id,
                        'uuid' => $request->uuid,
                        'status' => $request->status,
                        'employee' => $this->employee($request->employee),
                        'permission_type' => $request->type,
                        'project' => $request->project?->name,
                        'date' => $request->date?->format('Y-m-d'),
                        'start_time' => $request->start_time,
                        'end_time' => $request->end_time,
                        'duration_hours' => (float) $request->duration_hours,
                        'policy_exceptions' => $request->policy_exceptions ?? [],
                        'settlement_components' => $request->settlement_components,
                        'reason' => $request->reason,
                        'rejection_reason' => $request->rejection_reason,
                        'created_at' => $request->created_at?->toISOString(),
                    ],
                'actions' => [
                    'can_decide' => $isCurrent && $isMyStep && ! $requiresResolution,
                    'can_reassign' => $isCurrent && $canResolve,
                    'can_intervene' => $isCurrent && $canIntervene,
                    'can_cancel' => RequestCancellation::allowed($user, $request),
                ],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function employee(?Employee $employee): ?array
    {
        return $employee ? [
            'id' => $employee->id,
            'name' => trim($employee->first_name.' '.$employee->last_name),
            'employee_number' => $employee->employee_number,
        ] : null;
    }
}
