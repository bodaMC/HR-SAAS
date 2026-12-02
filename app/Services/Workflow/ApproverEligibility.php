<?php

namespace App\Services\Workflow;

use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Rbac\PermissionResolver;
use Carbon\CarbonInterface;

/**
 * Phase 4.1.B: one eligibility rule for "may this employee act on this request".
 *
 * Extracted from the 4.1.A transition service so a configured route, an alternative chosen in the preview and
 * an actual approval decision can never disagree about who is allowed to approve.
 */
final class ApproverEligibility
{
    public const MISSING_PERMISSION = 'approver_missing_permission';

    public const UNAVAILABLE = 'approver_unavailable';

    public static function substituteDepartmentAllowed(Employee $requester, Employee $candidate): bool
    {
        return (int) $requester->company_id === (int) $candidate->company_id
            && ((int) $requester->department_id === (int) $candidate->department_id
                || ($candidate->user && PermissionResolver::has($candidate->user, 'requests.substitute_cross_department')));
    }

    public function isEligible(?Employee $employee, int $companyId, CarbonInterface|string $date): bool
    {
        return $this->reason($employee, $companyId, $date, true) === null;
    }

    /**
     * Why this employee cannot act, or null when they can. A missing approval permission is reported apart from
     * "inactive, absent or without an account" so an administrator is told the fix is a role, not a person.
     */
    public function reason(?Employee $employee, int $companyId, CarbonInterface|string $date, bool $needsPermission): ?string
    {
        if (! $employee || (int) $employee->company_id !== $companyId) {
            return self::UNAVAILABLE;
        }
        $employee->loadMissing('user');

        if ($employee->employment_status !== EmploymentStatus::Active
            || ! $employee->user || ! $employee->user->is_active || (int) $employee->user->company_id !== $companyId
            || $employee->isAbsentOn($date)) {
            return self::UNAVAILABLE;
        }

        return $needsPermission && ! PermissionResolver::has($employee->user, 'requests.approve_assigned')
            ? self::MISSING_PERMISSION
            : null;
    }

    /**
     * A substitute approves as a colleague covering the requester's duties, so the substitute does not need the
     * approval permission. Everything else still applies: a current employee of this tenant, active, with an
     * account, and not absent on the day.
     */
    public function isEligibleSubstitute(?Employee $employee, int $companyId, CarbonInterface|string $date): bool
    {
        return $this->reason($employee, $companyId, $date, false) === null;
    }
}
