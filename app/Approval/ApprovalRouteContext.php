<?php

namespace App\Approval;

use App\Models\Employee;
use App\Models\ProjectAssignment;
use App\Organization\OrgService;
use App\Projects\ProjectAccess;

/**
 * Phase 4.1.B: everything the resolver needs about one submission.
 *
 * The context carries the requester, the project selected on the request, the substitute the requester named
 * and any alternative approvers chosen from the preview. Nothing here is trusted blindly: the resolver
 * re-checks every chosen alternative against the same eligibility rule the transition service uses.
 */
final class ApprovalRouteContext
{
    private ?bool $managesProject = null;

    /**
     * @param  array<int, int>  $alternatives  step order => chosen approver employee id
     */
    public function __construct(
        public readonly int $companyId,
        public readonly string $requestType,
        public readonly Employee $employee,
        public readonly ?int $projectId = null,
        public readonly ?int $substituteEmployeeId = null,
        public readonly array $alternatives = [],
        public readonly ?string $date = null,
        /** UAT-17: the leave type of the submission, so the route can skip a step that this type does not need. */
        public readonly ?int $leaveTypeId = null,
    ) {}

    /** The date the route is evaluated for: the request's own date where it has one. */
    public function date(): string
    {
        return $this->date ?? OrgService::today($this->companyId);
    }

    public function requesterManagesAProject(): bool
    {
        if ($this->managesProject !== null) {
            return $this->managesProject;
        }

        $today = $this->date();

        return $this->managesProject = ProjectAssignment::query()
            ->where('company_id', $this->companyId)
            ->where('employee_id', $this->employee->id)
            ->where('status', 'active')
            ->whereIn('role_class', ProjectAccess::MANAGEMENT)
            ->where('starts_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->exists();
    }
}
