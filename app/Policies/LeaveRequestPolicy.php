<?php

namespace App\Policies;

use App\Approval\ApprovalStepSource;
use App\Enums\UserRole;
use App\Models\ApprovalWorkflowStep;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Rbac\PermissionResolver;
use App\Services\Workflow\RequestCancellation;

class LeaveRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, LeaveRequest $leaveRequest): bool
    {
        if ($user->company_id !== $leaveRequest->company_id) {
            return false;
        }

        if (PermissionResolver::has($user, 'requests.view')) {
            return true;
        }

        if ($leaveRequest->employee?->user_id === $user->id) {
            return true;
        }

        if ($user->role === UserRole::Manager && $leaveRequest->employee?->isManagedBy($user)) {
            return true;
        }

        // Check if user's employee is an approver on this workflow
        $userEmployee = $user->employee;
        if ($userEmployee && $leaveRequest->workflow) {
            return $leaveRequest->workflow->steps()
                ->where('approver_employee_id', $userEmployee->id)
                ->exists();
        }

        return false;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function actionStep(User $user, LeaveRequest $leaveRequest): bool
    {
        $step = $leaveRequest->workflow?->currentStep();

        return $user->company_id === $leaveRequest->company_id
            && $leaveRequest->employee?->user_id !== $user->id
            && $step?->approverEmployee?->user_id === $user->id
            && ($this->mayApproveWithoutPermission($step) || PermissionResolver::has($user, 'requests.approve_assigned'));
    }

    /**
     * Phase 4.1.B: a substitute approves as a colleague covering the requester's duties, so the assigned
     * substitute does not need the approval permission. Every other approver does.
     */
    private function mayApproveWithoutPermission(?ApprovalWorkflowStep $step): bool
    {
        return $step !== null && ApprovalStepSource::permissionExempt((string) $step->role_type);
    }

    public function intervene(User $user, LeaveRequest $leaveRequest): bool
    {
        return $user->company_id === $leaveRequest->company_id && PermissionResolver::has($user, 'requests.intervene');
    }

    public function cancel(User $user, LeaveRequest $leaveRequest): bool
    {
        return RequestCancellation::allowed($user, $leaveRequest, true);
    }
}
