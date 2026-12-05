<?php

namespace App\Services\Notification;

use App\Approval\ApprovalStepSource;
use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Notification;
use App\Models\PermissionRequest;
use App\Models\User;
use App\Rbac\PermissionResolver;
use App\Services\Workflow\ApproverEligibility;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Phase 4.1.D: in-app notifications for the approval lifecycle, on the existing notifications table.
 *
 * Every notification carries a stable de-duplication key, so a retried request, a repeated scheduled reminder
 * or two concurrent writers can never produce the same message twice for the same user. Notifications never
 * change a request: nothing here approves, rejects or escalates anything.
 */
class WorkflowNotificationService
{
    public function notifyBalanceMovement(BalanceMovement $movement): void
    {
        $administrative = in_array($movement->kind, ['admin_reward', 'admin_deduction'], true) && BalancePolicy::where('company_id', $movement->company_id)->whereKey($movement->balance_policy_id)->first()?->rules['notify_admin_awards'] === true;
        if (! $administrative && ! in_array($movement->kind, ['annual_grant', 'qualification_adjustment', 'annual_carryover', 'annual_carryover_adjustment', 'sick_year_end_settlement'], true)) {
            return;
        }
        $employee = Employee::where('company_id', $movement->company_id)->findOrFail($movement->employee_id);
        if ($user = $employee->user) {
            $this->createNotification($movement->company_id, $user->id, 'balance_updated', 'Balance updated', $administrative ? 'A reviewed administrative action was recorded.' : 'An automatic entitlement or settlement was recorded.',
                ['movement_id' => $movement->id, 'kind' => $movement->kind, 'amount' => $movement->amount, 'unit' => $movement->unit, 'year' => $movement->metadata['year'] ?? $movement->effective_date->year],
                "balance:{$movement->id}:{$user->id}");
        }
    }

    /**
     * Notify approvers and requester on new request submission.
     */
    public function notifyRequestSubmitted(LeaveRequest|PermissionRequest $request): void
    {
        $requesterUser = $request->employee?->user;
        $requestType = $request instanceof LeaveRequest ? 'Leave' : 'Permission';

        if ($requesterUser) {
            $this->createNotification(
                $request->company_id,
                $requesterUser->id,
                'request_submitted',
                "{$requestType} Request Submitted",
                "Your {$requestType} request has been submitted successfully.",
                ['request_id' => $request->id, 'uuid' => $request->uuid, 'type' => $requestType],
                "request:{$requestType}:{$request->id}:submitted:{$requesterUser->id}"
            );
        }

        $workflow = $request->workflow;
        if ($workflow) {
            $currentStep = $workflow->currentStep();
            if ($currentStep && ! $this->stepAvailable($currentStep, $request)) {
                $this->notifyResolutionRequired($workflow);

                return;
            }
            if ($currentStep && $currentStep->approverEmployee?->user) {
                $this->createNotification(
                    $request->company_id,
                    $currentStep->approverEmployee->user->id,
                    'approval_required',
                    "New {$requestType} Request Requires Approval",
                    "A new {$requestType} request from {$request->employee->first_name} {$request->employee->last_name} requires your approval.",
                    [
                        'request_id' => $request->id,
                        'uuid' => $request->uuid,
                        'type' => $requestType,
                        'workflow_id' => $workflow->id,
                        'step_id' => $currentStep->id,
                    ],
                    "step:{$currentStep->id}:assignment:{$currentStep->approverEmployee->user->id}"
                );
            }
        }
    }

    /**
     * Notify requester that a workflow step was approved.
     */
    public function notifyStepApproved(ApprovalWorkflow $workflow, ApprovalWorkflowStep $step): void
    {
        $requesterUser = $workflow->approvable?->employee?->user;
        if (! $requesterUser) {
            return;
        }

        $requestType = $workflow->approvable instanceof LeaveRequest ? 'Leave' : 'Permission';
        $approverName = $step->actionedBy?->name ?? 'Approver';

        $this->createNotification(
            $workflow->company_id,
            $requesterUser->id,
            'step_approved',
            "{$requestType} Request Step Approved",
            "Your {$requestType} request was approved at Step {$step->step_order} ({$step->role_type}) by {$approverName}.",
            [
                'request_id' => $workflow->approvable_id,
                'type' => $requestType,
                'workflow_id' => $workflow->id,
                'step_order' => $step->step_order,
            ],
            "step:{$step->id}:approved:{$requesterUser->id}"
        );
    }

    /**
     * Notify the next approver in the workflow.
     */
    public function notifyNextApprover(ApprovalWorkflow $workflow): void
    {
        $currentStep = $workflow->currentStep();
        if (! $currentStep) {
            return;
        }
        if (! $this->stepAvailable($currentStep, $workflow->approvable)) {
            $this->notifyResolutionRequired($workflow);

            return;
        }

        $approvable = $workflow->approvable;
        $requestType = $approvable instanceof LeaveRequest ? 'Leave' : 'Permission';
        $employee = $approvable?->employee;
        $requesterName = $employee ? "{$employee->first_name} {$employee->last_name}" : 'An employee';
        $userId = $currentStep->approverEmployee->user->id;

        $this->createNotification(
            $workflow->company_id,
            $userId,
            'approval_required',
            "{$requestType} Request Requires Your Approval",
            "{$requesterName} submitted a {$requestType} request that is now awaiting your approval.",
            [
                'request_id' => $workflow->approvable_id,
                'type' => $requestType,
                'workflow_id' => $workflow->id,
                'step_id' => $currentStep->id,
            ],
            "step:{$currentStep->id}:assignment:{$userId}"
        );
    }

    /**
     * Phase 4.1.D: the requester is told when their request is moved to a different approver.
     */
    public function notifyReassigned(ApprovalWorkflow $workflow, ApprovalWorkflowStep $step, ?string $reason): void
    {
        $requesterUser = $workflow->approvable?->employee?->user;
        if (! $requesterUser) {
            return;
        }

        $requestType = $workflow->approvable instanceof LeaveRequest ? 'Leave' : 'Permission';
        $step->loadMissing('approverEmployee');
        $name = $step->approverEmployee
            ? trim($step->approverEmployee->first_name.' '.$step->approverEmployee->last_name)
            : 'another approver';

        $this->createNotification(
            $workflow->company_id,
            $requesterUser->id,
            'request_reassigned',
            "{$requestType} Request Reassigned",
            "Your {$requestType} request is now awaiting approval from {$name}.".($reason ? " Reason: {$reason}" : ''),
            [
                'request_id' => $workflow->approvable_id,
                'type' => $requestType,
                'workflow_id' => $workflow->id,
                'step_id' => $step->id,
            ],
            "step:{$step->id}:reassigned:{$requesterUser->id}"
        );
    }

    private function stepAvailable(ApprovalWorkflowStep $step, LeaveRequest|PermissionRequest $request): bool
    {
        $date = $request instanceof LeaveRequest ? $request->start_date : $request->date;

        return app(ApproverEligibility::class)->reason($step->approverEmployee, (int) $request->company_id, $date,
            ! ApprovalStepSource::permissionExempt($step->role_type)) === null;
    }

    private function notifyResolutionRequired(ApprovalWorkflow $workflow): void
    {
        $request = $workflow->approvable;
        $step = $workflow->currentStep();
        foreach (User::where('company_id', $workflow->company_id)->where('is_active', true)->get() as $user) {
            if (PermissionResolver::has($user, 'requests.resolve')) {
                $this->createNotification($workflow->company_id, $user->id, 'resolution_required', 'Approval needs resolution',
                    'A required approver is unavailable.', ['type' => $request instanceof LeaveRequest ? 'Leave' : 'Permission', 'request_id' => $request->id, 'step_id' => $step->id],
                    "step:{$step->id}:resolution:{$user->id}");
            }
        }
    }

    /**
     * Notify requester that their request was rejected.
     */
    public function notifyRejected(LeaveRequest|PermissionRequest $request, ?string $rejectionReason): void
    {
        $requesterUser = $request->employee?->user;
        if (! $requesterUser) {
            return;
        }

        $requestType = $request instanceof LeaveRequest ? 'Leave' : 'Permission';

        $this->createNotification(
            $request->company_id,
            $requesterUser->id,
            'request_rejected',
            "{$requestType} Request Rejected",
            "Your {$requestType} request has been rejected.".($rejectionReason ? " Reason: {$rejectionReason}" : ''),
            [
                'request_id' => $request->id,
                'uuid' => $request->uuid,
                'type' => $requestType,
                'rejection_reason' => $rejectionReason,
            ],
            "request:{$requestType}:{$request->id}:rejected:{$requesterUser->id}"
        );
    }

    public function notifyCancelled(ApprovalWorkflow|LeaveRequest|PermissionRequest $subject): void
    {
        $workflow = $subject instanceof ApprovalWorkflow ? $subject : $subject->workflow;
        $request = $subject instanceof ApprovalWorkflow ? $subject->approvable : $subject;
        $steps = $workflow ? $workflow->steps()->with(['approverEmployee.user', 'actionedBy'])->get() : collect();
        $ids = $steps->flatMap(fn ($step) => [$step->approverEmployee?->user, $step->actionedBy])
            ->push($request->employee?->user)
            ->filter(fn ($user) => $user && $user->company_id === $request->company_id)->pluck('id')->unique();
        $type = $request instanceof LeaveRequest ? 'Leave' : 'Permission';
        foreach ($ids as $userId) {
            $this->createNotification($request->company_id, $userId, 'request_cancelled', 'Request cancelled',
                'A request in your approval workflow has been cancelled.', ['workflow_id' => $workflow?->id, 'request_id' => $request->id, 'type' => $type],
                "request:{$type}:{$request->id}:cancelled:{$userId}");
        }
    }

    public function notifyExecutiveLeaveRecorded(LeaveRequest $request): void
    {
        if ($userId = $request->employee?->user_id) {
            $this->createNotification($request->company_id, $userId, 'executive_leave_recorded', 'Leave recorded',
                'Your leave was recorded on your behalf and approved.', ['request_id' => $request->id, 'type' => 'Leave'],
                "request:{$request->id}:executive_recorded:{$userId}");
        }
    }

    /**
     * Phase 4.1.D: a pending approval that has waited longer than the route allows.
     *
     * @param  array<string, mixed>  $data
     */
    public function notifyPendingReminder(int $companyId, int $userId, string $title, string $message, array $data, string $dedupeKey): bool
    {
        return $this->createNotification($companyId, $userId, 'approval_reminder', $title, $message, $data, $dedupeKey) !== null;
    }

    /**
     * Create a notification record.
     *
     * A de-duplication key makes the write idempotent: the same key for the same user is written once, and a
     * concurrent duplicate that loses the race is dropped rather than failing the caller's transaction.
     *
     * @param  array<string, mixed>|null  $data
     */
    protected function createNotification(
        int $companyId,
        int $userId,
        string $type,
        string $title,
        string $message,
        ?array $data = null,
        ?string $dedupeKey = null
    ): ?Notification {
        if ($dedupeKey !== null && Notification::withoutGlobalScopes()
            ->where('company_id', $companyId)->where('user_id', $userId)->where('dedupe_key', $dedupeKey)->exists()) {
            return null;
        }

        try {
            return Notification::create([
                'company_id' => $companyId,
                'user_id' => $userId,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'data' => $data,
                'dedupe_key' => $dedupeKey,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}
