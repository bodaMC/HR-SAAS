<?php

namespace App\Policies;

use App\Approval\ApprovalStepSource;
use App\Enums\UserRole;
use App\Models\ApprovalWorkflowStep;
use App\Models\PermissionRequest;
use App\Models\User;
use App\Rbac\PermissionResolver;
use App\Services\Workflow\RequestCancellation;

class PermissionRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, PermissionRequest $permissionRequest): bool
    {
        if ($user->company_id !== $permissionRequest->company_id) {
            return false;
        }

        if (PermissionResolver::has($user, 'requests.view')) {
            return true;
        }

        if ($permissionRequest->employee?->user_id === $user->id) {
            return true;
        }

        if ($user->role === UserRole::Manager && $permissionRequest->employee?->isManagedBy($user)) {
            return true;
        }

        $userEmployee = $user->employee;
        if ($userEmployee && $permissionRequest->workflow) {
            return $permissionRequest->workflow->steps()
                ->where('approver_employee_id', $userEmployee->id)
                ->exists();
        }

        return false;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function actionStep(User $user, PermissionRequest $permissionRequest): bool
    {
        $step = $permissionRequest->workflow?->currentStep();

        return $user->company_id === $permissionRequest->company_id
            && $permissionRequest->employee?->user_id !== $user->id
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

    public function intervene(User $user, PermissionRequest $permissionRequest): bool
    {
        return $user->company_id === $permissionRequest->company_id && PermissionResolver::has($user, 'requests.intervene');
    }

    public function cancel(User $user, PermissionRequest $permissionRequest): bool
    {
        return RequestCancellation::allowed($user, $permissionRequest, true);
    }
}
