<?php

namespace App\Services\Workflow;

use App\Approval\ApprovalRouteContext;
use App\Approval\ApprovalRouteResolver;
use App\Approval\ApprovalStepSource;
use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use App\Models\CasualLeaveTracker;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\User;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use App\Services\Leave\SickLeaveService;
use App\Services\Notification\WorkflowNotificationService;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalWorkflowTransitionService
{
    public function __construct(
        protected WorkflowNotificationService $notificationService,
        protected AuditLogger $audit,
        protected SickLeaveService $sickLeaveService,
        protected ApproverEligibility $eligibility
    ) {}

    public function decide(ApprovalWorkflowStep $target, User $actor, string $decision, ?string $reason, bool $exceptional = false): void
    {
        DB::transaction(function () use ($target, $actor, $decision, $reason, $exceptional) {
            [$workflow, $step, $request] = $this->pendingStep($target, $actor);
            abort_unless(in_array($decision, ['approved', 'rejected'], true), 422);

            if ($exceptional) {
                abort_unless(PermissionResolver::has($actor, 'requests.intervene'), 403);
            } else {
                abort_unless($step->approverEmployee?->user_id === $actor->id && $this->available($step->approverEmployee, $request, $step), 403);
            }

            $this->applyDecision($workflow, $step, $request, $actor, $decision, $reason, $exceptional ? 'workflow.step.exceptional_' : 'workflow.step.');
        });
    }

    /** The platform support endpoint has its own explicit tenant selection and mandatory audit reason. */
    public function decideForSupport(ApprovalWorkflow $workflow, User $actor, int $stepId, string $decision, string $reason): void
    {
        abort_unless($actor->isSuperAdmin() && $actor->is_active, 403);
        abort_unless(mb_strlen(trim($reason)) >= 15 && in_array($decision, ['approved', 'rejected'], true), 422);
        $context = app(TenantContext::class);
        $previous = $context->get();
        $context->set($workflow->company()->firstOrFail());
        try {
            DB::transaction(function () use ($workflow, $actor, $stepId, $decision, $reason) {
                $workflow = ApprovalWorkflow::lockForUpdate()->findOrFail($workflow->id);
                $request = $workflow->approvable()->lockForUpdate()->firstOrFail();
                $step = $workflow->currentStep();
                abort_if($request->employee?->user_id === $actor->id || $workflow->submitted_by_user_id === $actor->id, 403);
                abort_unless($workflow->status === 'pending' && $request->status === 'pending' && $step?->id === $stepId && $step->status === 'pending', 409);
                $this->applyDecision($workflow, $step, $request, $actor, $decision, $reason, 'super_admin.workflow_step_');
            });
        } finally {
            $context->set($previous);
        }
    }

    private function applyDecision(ApprovalWorkflow $workflow, ApprovalWorkflowStep $step, LeaveRequest|PermissionRequest $request, User $actor, string $decision, ?string $reason, string $action): void
    {
        if ($workflow->submitted_by_user_id === null) {
            $completed = $workflow->steps()->where('step_order', '<', $step->step_order)->whereIn('status', ['approved', 'skipped'])->pluck('step_order')->all();
            abort_unless(($step->step_order === 1 ? [] : range(1, $step->step_order - 1)) === $completed
                && $workflow->total_steps >= $workflow->steps()->max('step_order'), 409, 'Resolve the legacy workflow sequence first.');
        }
        $before = $this->state($workflow, $step, $request);
        $step->update(['status' => $decision, 'actioned_by_user_id' => $actor->id, 'actioned_at' => now(), 'comments' => $reason]);

        if ($decision === 'rejected') {
            $workflow->update(['status' => 'rejected']);
            $request->update(['status' => 'rejected', 'final_actioned_by_user_id' => $actor->id, 'final_actioned_at' => now(), 'rejection_reason' => $reason]);
            $workflow->steps()->where('status', 'pending')->update(['status' => 'cancelled']);
            $this->releaseBalances($request);
            $this->notificationService->notifyRejected($request, $reason);
        } else {
            $workflow->current_step_order++;
            if ($workflow->current_step_order > $workflow->total_steps) {
                $workflow->status = 'approved';
                $this->finalizeRequestApproval($request, $actor);
            }
            $workflow->save();
            $this->notificationService->notifyStepApproved($workflow, $step);
            if ($workflow->status === 'pending') {
                $this->notificationService->notifyNextApprover($workflow);
            }
        }
        $this->audit->record($action.$decision, $step, $before, $this->state($workflow, $step, $request), $actor, $reason);
    }

    public function reassign(ApprovalWorkflowStep $target, User $actor, int $employeeId, ?string $reason): void
    {
        DB::transaction(function () use ($target, $actor, $employeeId, $reason) {
            [$workflow, $step, $request] = $this->pendingStep($target, $actor);
            $permission = $this->requiresResolution($workflow, $step, $request) ? 'requests.resolve' : 'requests.reroute';
            abort_unless(PermissionResolver::has($actor, $permission), 403);
            $replacement = Employee::where('company_id', $actor->company_id)->findOrFail($employeeId);
            abort_if($employeeId === $step->approver_employee_id, 409, 'This approver is already assigned.');
            abort_unless($employeeId !== $request->employee_id && $replacement->user_id !== $actor->id
                && $replacement->user_id !== $workflow->submitted_by_user_id && $this->available($replacement, $request, $step), 422, 'Choose an eligible approver.');
            $context = new ApprovalRouteContext((int) $request->company_id, $request instanceof LeaveRequest ? 'leave' : 'permission',
                $request->employee, $request->project_id, date: ($request instanceof LeaveRequest ? $request->start_date : $request->date)->toDateString());
            abort_unless(app(ApprovalRouteResolver::class)->administrativeCandidates($step, $context)->contains('id', $employeeId), 422, 'Choose an eligible approver for this step.');
            $before = $this->state($workflow, $step, $request);
            $step->update(['approver_employee_id' => $employeeId]);
            $this->audit->record('workflow.step.reassigned', $step, $before, $this->state($workflow, $step, $request), $actor, $reason);
            $this->notificationService->notifyNextApprover($workflow);
            $this->notificationService->notifyReassigned($workflow, $step, $reason);
        });
    }

    public function requiresResolution(ApprovalWorkflow $workflow, ApprovalWorkflowStep $step, LeaveRequest|PermissionRequest $request): bool
    {
        return $step->approver_employee_id === $request->employee_id || $step->approverEmployee?->user_id === $workflow->submitted_by_user_id
            || ! $this->available($step->approverEmployee, $request, $step);
    }

    /**
     * Phase 4.1.B: the eligibility rule lives in one place (ApproverEligibility), so a configured route, an
     * alternative chosen in the preview and an actual decision cannot disagree about who may approve.
     *
     * A substitute step is the one addition: the substitute is a colleague covering the requester's duties, so
     * it does not need the approval permission. Everything else about them still applies.
     */
    private function available(?Employee $employee, LeaveRequest|PermissionRequest $request, ?ApprovalWorkflowStep $step = null): bool
    {
        if (! $employee) {
            return false;
        }
        $date = $request instanceof LeaveRequest ? $request->start_date : $request->date;

        return $step && ApprovalStepSource::permissionExempt((string) $step->role_type)
            ? $this->eligibility->isEligibleSubstitute($employee, (int) $request->company_id, $date)
            : $this->eligibility->isEligible($employee, (int) $request->company_id, $date);
    }

    private function state(ApprovalWorkflow $workflow, ApprovalWorkflowStep $step, LeaveRequest|PermissionRequest $request): array
    {
        return ['request_id' => $request->id, 'request_type' => $request::class, 'request_status' => $request->status,
            'workflow_status' => $workflow->status, 'current_step_order' => $workflow->current_step_order,
            'step_order' => $step->step_order, 'step_status' => $step->status, 'approver_employee_id' => $step->approver_employee_id,
            'actioned_by_user_id' => $step->actioned_by_user_id];
    }

    private function pendingStep(ApprovalWorkflowStep $target, User $actor): array
    {
        abort_unless($actor->is_active && ! $actor->isSuperAdmin() && $actor->company_id === app(TenantContext::class)->id() && $target->company_id === $actor->company_id, 403);
        $workflow = ApprovalWorkflow::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($target->approval_workflow_id);
        $request = $workflow->approvable()->where('company_id', $actor->company_id)->lockForUpdate()->firstOrFail();
        $step = $workflow->currentStep();
        abort_unless($request->status === 'pending' && $workflow->status === 'pending' && $step?->id === $target->id && $step->status === 'pending', 409, 'This step is no longer current.');
        abort_unless($step->approver_employee_id === $target->approver_employee_id, 409, 'The assignment has changed.');
        abort_if($request->employee?->user_id === $actor->id || $workflow->submitted_by_user_id === $actor->id, 403);

        return [$workflow, $step, $request];
    }

    public function cancel(LeaveRequest|PermissionRequest $request, User $actor, ?string $reason, ?string $resolution = null, ?string $evidence = null, array $usage = []): void
    {
        DB::transaction(function () use ($request, $actor, $reason, $resolution, $evidence, $usage) {
            abort_unless($actor->is_active && ! $actor->isSuperAdmin() && $actor->company_id === app(TenantContext::class)->id() && $actor->company_id === $request->company_id, 403);
            $workflow = $request->workflow()->lockForUpdate()->first();
            $request = $request->newQuery()->lockForUpdate()->findOrFail($request->id);
            $before = $request->status;
            abort_unless(in_array($before, ['pending', 'approved'], true) && (! $workflow || $workflow->status === $before), 409);
            abort_unless(RequestCancellation::allowed($actor, $request), 403);
            if ($before === 'approved') {
                if (trim($reason ?? '') === '') {
                    throw ValidationException::withMessages(['reason' => [__('approvals.cancellation_reason_required')]]);
                }
            }
            if ($resolution !== null) {
                abort_unless(PermissionResolver::has($actor, 'requests.correct') && $request->employee?->user_id !== $actor->id, 403);
                abort_unless($request->balance_postings === null && in_array($resolution, ['no_usage', 'already_settled', 'verified_usage'], true) && mb_strlen(trim($evidence ?? '')) >= 10, 422);
                if ($resolution === 'verified_usage') {
                    abort_unless($before === 'approved' && $usage !== [], 422);
                    $request->balance_postings = RequestBalancePostings::fromEvidence($request, $usage);
                    RequestBalancePostings::reverse($request);
                }
                $this->audit->record('workflow.balance_reconciled', $request, ['status' => $before], ['resolution' => $resolution, 'evidence' => $evidence, 'verified_postings' => $request->balance_postings], $actor, $reason);
            } else {
                $this->releaseBalances($request);
            }
            $request->update(['status' => 'cancelled']);
            if ($workflow) {
                $workflow->update(['status' => 'cancelled']);
                $workflow->steps()->where('status', 'pending')->update(['status' => 'cancelled']);
            }
            $this->notificationService->notifyCancelled($workflow ?? $request);
            $this->audit->record('workflow.request.cancelled', $request, ['status' => $before], ['status' => 'cancelled', 'reversed_postings' => $request->balance_postings], $actor, $reason);
            if ($before === 'approved' && RequestCancellation::retrospective($request)) {
                $this->audit->record('workflow.request.retrospectively_corrected', $request, ['status' => $before], ['status' => 'cancelled'], $actor, $reason);
            }
        });
    }

    private function releaseBalances(LeaveRequest|PermissionRequest $request): void
    {
        if ($request->balance_postings === null) {
            abort_unless($request instanceof PermissionRequest && $request->type === 'deduction', 409, 'Historical balance usage requires a documented administrative resolution.');

            return;
        }
        RequestBalancePostings::reverse($request);
    }

    /**
     * Finalize balances upon final request approval.
     */
    public function finalizeRequestApproval(
        LeaveRequest|PermissionRequest $request,
        ?User $actionedBy
    ): void {
        $this->releaseBalances($request);
        $postings = [];
        $request->status = 'approved';
        $request->final_actioned_by_user_id = $actionedBy?->id;
        $request->final_actioned_at = now();
        $request->save();

        if ($request instanceof LeaveRequest) {
            $year = $request->start_date->year;
            $leaveType = $request->leaveType;
            $deductedDays = (float) $request->deducted_leave_days;

            // 1. If Casual Leave, increment casual tracker
            if ($leaveType->accountingCode() === 'CASUAL') {
                $casualTracker = CasualLeaveTracker::lockForUpdate()->firstOrCreate(
                    ['company_id' => $request->company_id, 'employee_id' => $request->employee_id, 'year' => $year],
                    ['max_quota_days' => 7.00, 'used_quota_days' => 0.00, 'pending_quota_days' => 0.00]
                );
                $casualTracker->used_quota_days += $deductedDays;
                $postings[] = RequestBalancePostings::save($casualTracker);
            }

            // 2. If Sick Leave, update tracker and check 0.25-day penalty
            if ($leaveType->accountingCode() === 'SICK') {
                $postings = $this->sickLeaveService->recordApprovedSickDays($request->employee, $year, $deductedDays);
            }

            // 3. Deduct from Annual Leave balance if leaveType is Annual or Casual
            if ($leaveType->accountingCode() === 'ANNUAL' || $leaveType->deducts_from_annual_balance) {
                $annualAllocation = LeaveAllocation::where('employee_id', $request->employee_id)
                    ->where('year', $year)
                    ->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))
                    ->lockForUpdate()
                    ->first();

                if ($annualAllocation) {
                    $annualAllocation->used_days += $deductedDays;
                    $postings[] = RequestBalancePostings::save($annualAllocation);
                }
            }
        } elseif ($request instanceof PermissionRequest) {
            // Normal permission: update monthly used hours
            if ($request->type === 'normal') {
                $balance = PermissionMonthlyBalance::where('employee_id', $request->employee_id)
                    ->where('year', $request->date->year)
                    ->where('month', $request->date->month)
                    ->lockForUpdate()
                    ->first();

                if ($balance) {
                    $balance->normal_used_hours += (float) $request->duration_hours;
                    $postings[] = RequestBalancePostings::save($balance);
                }
            }
            // Compensatory permission: update compensatory balance used hours
            elseif ($request->type === 'compensatory') {
                $compBalance = $request->employee->compensatoryBalance()->lockForUpdate()->first();
                if ($compBalance) {
                    $compBalance->used_as_permission_hours += (float) $request->duration_hours;
                    $postings[] = RequestBalancePostings::save($compBalance);
                }
            }
        }
        $request->balance_postings = $postings;
        $request->save();
    }
}
