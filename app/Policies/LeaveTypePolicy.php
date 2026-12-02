<?php

namespace App\Policies;

use App\Models\LeaveType;
use App\Models\User;
use App\Rbac\PermissionResolver;

class LeaveTypePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, LeaveType $leaveType): bool
    {
        return $user->company_id === $leaveType->company_id;
    }

    /** Phase 4.1 remediation: the catalogue is managed through RBAC, not the legacy Owner/Admin role. */
    public function create(User $user): bool
    {
        return PermissionResolver::has($user, 'leave_types.manage');
    }

    public function update(User $user, LeaveType $leaveType): bool
    {
        return $this->create($user) && $user->company_id === $leaveType->company_id;
    }

    public function delete(User $user, LeaveType $leaveType): bool
    {
        return $this->update($user, $leaveType);
    }
}
