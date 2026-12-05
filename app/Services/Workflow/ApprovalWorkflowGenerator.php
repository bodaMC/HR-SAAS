<?php

namespace App\Services\Workflow;

use App\Approval\ApprovalRequestType;
use App\Approval\ApprovalRouteContext;
use App\Approval\ApprovalRouteResolver;
use App\Approval\ProjectRouting;
use App\Approval\RouteGovernance;
use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PermissionRequest;
use App\Models\Project;
use App\Models\User;
use App\Organization\OrgReadModel;
use App\Organization\OrgService;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalWorkflowGenerator
{
    public function __construct(
        private AuditLogger $audit,
        private ApprovalRouteResolver $resolver,
        private ProjectRouting $projectRouting
    ) {}

    /**
     * Generate the approval workflow for a LeaveRequest.
     *
     * A tenant with a configured route for leave gets that route. A tenant without one keeps the previous
     * hardcoded routing, so nothing changes for a tenant that has not configured anything.
     *
     * @param  array{alternatives?: array<int, int>, substitute_employee_id?: int|null}  $routing
     */
    public function generateForLeave(LeaveRequest $request, User $actor, bool $executiveRecording = false, array $routing = []): ApprovalWorkflow
    {
        return DB::transaction(function () use ($request, $actor, $executiveRecording, $routing) {
            $employee = $request->employee;
            $company = $request->company;
            $this->authorizeSubmission($request, $actor);
            if ($executiveRecording) {
                abort_unless($employee->user_id !== $actor->id && PermissionResolver::has($actor, 'requests.submit_on_behalf'), 403);
                abort_unless(OrgReadModel::effective($actor->company_id)
                    ->where('employee_id', $employee->id)->where('type', 'primary')
                    ->whereHas('position', fn ($q) => $q->where('status', 'active')->where('executive_leave_recording', true))->exists(), 422, 'This employee does not hold a designated executive position.');

                return $this->createAutoApprovedWorkflow($request, $actor);
            }

            $projectId = $request->project_id ? (int) $request->project_id : null;
            $date = $request->start_date?->toDateString();
            $projectIssue = $this->projectRouting->issueFor($employee, $projectId, $date);
            if ($projectIssue !== null) {
                throw ValidationException::withMessages(['project_id' => [__('approvals.'.$projectIssue)]]);
            }

            $stepsData = $this->configuredSteps(
                ApprovalRequestType::LEAVE,
                $request->company_id,
                $employee,
                $projectId,
                $routing,
                $date,
                $request->leave_type_id ? (int) $request->leave_type_id : null,
            );

            return $this->buildWorkflow($request, $stepsData, $actor);
        });
    }

    /**
     * Generate the approval workflow for a PermissionRequest (Project Engineer excluded in the previous routing).
     *
     * @param  array{alternatives?: array<int, int>, substitute_employee_id?: int|null}  $routing
     */
    public function generateForPermission(PermissionRequest $request, User $actor, array $routing = []): ApprovalWorkflow
    {
        return DB::transaction(function () use ($request, $actor, $routing) {
            $employee = $request->employee;
            $company = $request->company;
            $this->authorizeSubmission($request, $actor);
            $projectId = $request->project_id ? (int) $request->project_id : null;
            $date = $request->date?->toDateString();
            $projectIssue = $this->projectRouting->issueFor($employee, $projectId, $date);
            if ($projectIssue !== null) {
                throw ValidationException::withMessages(['project_id' => [__('approvals.'.$projectIssue)]]);
            }

            $stepsData = $this->configuredSteps(
                ApprovalRequestType::PERMISSION,
                $request->company_id,
                $employee,
                $projectId,
                $routing,
                $date,
            );

            return $this->buildWorkflow($request, $stepsData, $actor);
        });
    }

    /**
     * The steps of the route this submission uses: the tenant's saved route, or the approved default when the
     * tenant saved none. Every route, old or new, passes RouteGovernance before anything is created.
     *
     * @param  array{alternatives?: array<int, int>, substitute_employee_id?: int|null}  $routing
     * @return list<array{role_type: string, approver_employee_id: int|null}>
     */
    private function configuredSteps(string $requestType, int $companyId, Employee $employee, ?int $projectId, array $routing, ?string $date, ?int $leaveTypeId = null): array
    {
        $date ??= OrgService::today($companyId);

        // Project-Based Routing: an employee with an eligible active project must name one, whether or not the
        // tenant configured a route, so no routing path can skip the project.
        if ($projectId === null && $this->projectRouting->projectApprovalMandatory($employee, $requestType, $date)) {
            throw ValidationException::withMessages(['project_id' => [__('approvals.missing_project')]]);
        }

        $route = RouteGovernance::effectiveRoute($this->projectRouting, $employee, $requestType);

        $context = new ApprovalRouteContext(
            companyId: $companyId,
            requestType: $requestType,
            employee: $employee,
            projectId: $projectId,
            substituteEmployeeId: isset($routing['substitute_employee_id']) ? (int) $routing['substitute_employee_id'] : null,
            alternatives: $routing['alternatives'] ?? [],
            date: $date,
            leaveTypeId: $leaveTypeId,
        );

        $resolved = $this->resolver->resolve($route, $context);

        if ($resolved['stale_alternatives'] !== []) {
            throw ValidationException::withMessages([
                'alternative_approvers' => [__('approvals.route_changed')],
            ]);
        }
        if ($resolved['invalid_alternatives'] !== []) {
            throw ValidationException::withMessages([
                'alternative_approvers' => [__('approvals.alternative_ineligible')],
            ]);
        }

        $issue = RouteGovernance::issue($requestType, $resolved, $context, $this->projectRouting);
        if ($issue !== null) {
            throw ValidationException::withMessages([$issue === RouteGovernance::PROJECT_APPROVAL_REQUIRED ? 'project_id' : 'route' => [__('approvals.'.$issue)]]);
        }

        if ($resolved['steps'] === []) {
            // Nothing in the route applies to this submission. It must still be approved by someone: an
            // unresolved step keeps it with HR rather than approving it automatically.
            return [['role_type' => 'hr_resolution', 'approver_employee_id' => null]];
        }

        return array_map(fn (array $step) => [
            'role_type' => $step['source'],
            'approver_employee_id' => $step['approver_employee_id'],
        ], $resolved['steps']);
    }

    /**
     * The previous hardcoded leave routing, kept for tenants without a configured route.
     *
     * @return list<array{role_type: string, approver_employee_id: int|null}>
     */
    public function legacyLeaveSteps(Employee $employee, ?Project $project, ?Company $company): array
    {
        $stepsData = [];
        $ceoId = $company?->ceo_employee_id;

        // 2. HOD Leave: HOD -> CEO
        if ($employee->is_hod) {
            $stepsData[] = ['role_type' => 'ceo', 'approver_employee_id' => $ceoId];
        }
        // 3. Team Leader Leave: TL -> HOD -> (Project Engineer if project) -> CEO
        elseif ($employee->is_team_leader) {
            $stepsData[] = ['role_type' => 'hod', 'approver_employee_id' => $employee->department?->hod_employee_id];

            if ($project) {
                $peId = $project->project_engineer_id;
                if ($peId !== $employee->id) {
                    $stepsData[] = ['role_type' => 'project_engineer', 'approver_employee_id' => $peId];
                }
            }

            $stepsData[] = ['role_type' => 'ceo', 'approver_employee_id' => $ceoId];
        }
        // 4. Regular Employee Leave: Employee -> Team Leader -> (Project Engineer if project) -> CEO
        else {
            $tlId = $employee->team_leader_id ?? $employee->manager_id;
            $stepsData[] = ['role_type' => 'team_leader', 'approver_employee_id' => $tlId];

            if ($project) {
                $peId = $project->project_engineer_id;
                if ($peId !== $employee->id && (! $peId || $peId !== $tlId)) {
                    $stepsData[] = ['role_type' => 'project_engineer', 'approver_employee_id' => $peId];
                }
            }

            $stepsData[] = ['role_type' => 'ceo', 'approver_employee_id' => $ceoId];
        }

        return $stepsData;
    }

    /**
     * The previous hardcoded permission routing, kept for tenants without a configured route.
     *
     * @return list<array{role_type: string, approver_employee_id: int|null}>
     */
    public function legacyPermissionSteps(Employee $employee, ?Company $company): array
    {
        $stepsData = [];
        $ceoId = $company?->ceo_employee_id;

        // 2. HOD: HOD -> CEO
        if ($employee->is_hod) {
            $stepsData[] = ['role_type' => 'ceo', 'approver_employee_id' => $ceoId];
        }
        // 3. Team Leader: TL -> HOD -> CEO
        elseif ($employee->is_team_leader) {
            $stepsData[] = ['role_type' => 'hod', 'approver_employee_id' => $employee->department?->hod_employee_id];
            $stepsData[] = ['role_type' => 'ceo', 'approver_employee_id' => $ceoId];
        }
        // 4. Regular Employee: Employee -> Team Leader -> HOD -> CEO
        else {
            $tlId = $employee->team_leader_id ?? $employee->manager_id;
            $stepsData[] = ['role_type' => 'team_leader', 'approver_employee_id' => $tlId];

            $hodId = $employee->department?->hod_employee_id;
            if ($employee->department_id && (! $hodId || ($hodId !== $employee->id && $hodId !== $tlId))) {
                $stepsData[] = ['role_type' => 'hod', 'approver_employee_id' => $hodId];
            }

            $stepsData[] = ['role_type' => 'ceo', 'approver_employee_id' => $ceoId];
        }

        return $stepsData;
    }

    /**
     * Snapshot ordinary assignments and retain pending steps for unresolved required approvers.
     *
     * @param  list<array{role_type: string, approver_employee_id: int|null}>  $stepsData
     */
    protected function buildWorkflow(
        LeaveRequest|PermissionRequest $request,
        array $stepsData,
        User $actor
    ): ApprovalWorkflow {
        $workflow = ApprovalWorkflow::create([
            'company_id' => $request->company_id,
            'submitted_by_user_id' => $actor->id,
            'approvable_type' => get_class($request),
            'approvable_id' => $request->id,
            'status' => 'pending',
            'current_step_order' => 1,
            'total_steps' => count($stepsData),
        ]);

        $order = 1;
        $tenantEmployees = Employee::where('company_id', $request->company_id)
            ->whereIn('id', array_filter(array_column($stepsData, 'approver_employee_id')))->pluck('id')->all();
        $assigned = [];
        foreach ($stepsData as $data) {
            $id = $data['approver_employee_id'];
            if ($id && in_array($id, $assigned, true)) {
                continue;
            }
            $assigned[] = $id;
            ApprovalWorkflowStep::create([
                'company_id' => $request->company_id,
                'approval_workflow_id' => $workflow->id,
                'step_order' => $order++,
                'role_type' => $data['role_type'],
                'approver_employee_id' => $id !== $request->employee_id && in_array($id, $tenantEmployees, true) ? $id : null,
                'status' => 'pending',
            ]);
        }

        $workflow->update(['total_steps' => $order - 1]);

        return $workflow->fresh(['steps']);
    }

    private function authorizeSubmission(LeaveRequest|PermissionRequest $request, User $actor): void
    {
        abort_unless($actor->is_active && ! $actor->isSuperAdmin() && $actor->company_id === $request->company_id && $actor->company_id === app(TenantContext::class)->id(), 403);
        abort_unless($request->employee?->user_id === $actor->id || PermissionResolver::has($actor, 'requests.submit_on_behalf'), 403);
        $locked = $request->newQuery()->lockForUpdate()->findOrFail($request->id);
        abort_if($locked->status !== 'pending' || $locked->workflow()->exists(), 409);
    }

    private function createAutoApprovedWorkflow(LeaveRequest $request, User $actor): ApprovalWorkflow
    {
        $workflow = ApprovalWorkflow::create([
            'company_id' => $request->company_id,
            'submitted_by_user_id' => $actor->id,
            'approvable_type' => get_class($request),
            'approvable_id' => $request->id,
            'status' => 'approved',
            'current_step_order' => 2,
            'total_steps' => 1,
        ]);

        ApprovalWorkflowStep::create([
            'company_id' => $request->company_id,
            'approval_workflow_id' => $workflow->id,
            'step_order' => 1,
            'role_type' => 'executive_leave_recording',
            'actioned_by_user_id' => $actor->id,
            'status' => 'approved',
            'actioned_at' => now(),
            'comments' => 'Authorized on-behalf executive leave recording.',
        ]);

        $request->update(['status' => 'approved']);

        $this->audit->record('workflow.executive_leave_recorded', $workflow, ['status' => 'pending'], ['status' => 'approved', 'employee_id' => $request->employee_id], $actor);

        return $workflow;
    }
}
