<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\User;
use App\Rbac\PermissionResolver;

class CompensatoryTimePolicy
{
    public function view(User $user, Employee $employee): bool
    {
        if ($user->company_id !== $employee->company_id) {
            return false;
        }

        if ($user->role === UserRole::Owner || $user->role === UserRole::Admin) {
            return true;
        }

        // Owner decision (5 Dec 2026): the tenant RBAC capability is the authoritative permission for compensatory
        // conversion and reversal, and it also lets its holder read the balance it acts on.
        if (PermissionResolver::has($user, 'balances.manage')) {
            return true;
        }

        if ($employee->user_id === $user->id) {
            return true;
        }

        if ($user->role === UserRole::Manager && $employee->isManagedBy($user)) {
            return true;
        }

        return false;
    }

    /**
     * Owner decision (5 Dec 2026): `balances.manage` is the authoritative permission for converting and reversing
     * compensatory time. The legacy Owner/Admin account type grants nothing here on its own, managers and employees
     * without the capability are refused, and a platform administrator gets no implicit tenant authority because the
     * resolver is tenant-scoped and deny-by-default.
     */
    public function manage(User $user): bool
    {
        return PermissionResolver::has($user, 'balances.manage');
    }
}
