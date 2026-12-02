<?php

namespace App\Approval;

use App\Models\ApprovalRoute;
use App\Models\Employee;
use App\Models\Project;
use App\Organization\OrgService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4.1 correction: which project a request may name, and whether naming one is required.
 *
 * The same rules run for the routing preview and for the submission, so what the requester is shown is what the
 * submission enforces. A project may only be one of the tenant's active projects that the requester is currently
 * assigned to; a route whose project step applies to the requester cannot be submitted without one, so the project
 * approval the tenant configured can never be dropped by leaving the project empty.
 */
final class ProjectRouting
{
    /** Issue codes the caller turns into a field error (lang/{en,ar}/approvals.php). */
    public const NOT_ASSIGNED = 'project_not_assigned';

    public const UNAVAILABLE = 'project_unavailable';

    /** The routing preview already reports this code for a project step that cannot resolve without a project. */
    public const MISSING_PROJECT = 'missing_project';

    /**
     * Projects the employee can name on a request: active, in the tenant, with a current assignment for them.
     *
     * @return list<array{id: int, name: string}>
     */
    /** The date defaults to today in the tenant's own time zone, never the server's. */
    public function eligibleProjects(Employee $employee, ?string $date = null): array
    {
        $today = $date ?? OrgService::today((int) $employee->company_id);

        return DB::table('project_assignments as a')
            ->join('projects as p', function ($join) {
                $join->on('p.id', '=', 'a.project_id')->on('p.company_id', '=', 'a.company_id');
            })
            ->where('a.company_id', $employee->company_id)
            ->where('a.employee_id', $employee->id)
            ->where('a.status', 'active')
            ->where('p.is_active', true)
            ->whereNull('p.deleted_at')
            ->where('p.status', 'active')
            ->where('a.starts_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))
            ->orderBy('p.name')
            ->get(['p.id', 'p.name'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->unique('id')
            ->values()
            ->all();
    }

    public function hasEligibleProject(Employee $employee, ?string $date = null): bool
    {
        return $this->eligibleProjects($employee, $date) !== [];
    }

    /**
     * The issue with the named project, or null when it may be used.
     */
    public function issueFor(Employee $employee, ?int $projectId, ?string $date = null): ?string
    {
        if ($projectId === null) {
            return null;
        }

        $project = Project::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->find($projectId);

        if (! $project || ! $project->is_active) {
            return self::UNAVAILABLE;
        }

        foreach ($this->eligibleProjects($employee, $date) as $eligible) {
            if ($eligible['id'] === $projectId) {
                return null;
            }
        }

        return self::NOT_ASSIGNED;
    }

    /** The route that applies to this employee: their department's override, else the tenant default. */
    public function routeFor(Employee $employee, string $requestType): ?ApprovalRoute
    {
        return ApprovalRoute::forType(
            (int) $employee->company_id,
            $requestType,
            $employee->department_id ? (int) $employee->department_id : null,
        );
    }

    /** Administrative or project based, for this employee's department and request type. */
    public function classificationFor(Employee $employee, string $requestType): string
    {
        return $this->routeFor($employee, $requestType)?->classification() ?? ApprovalRoutingMode::CLASSIFICATION_PROJECT_BASED;
    }

    /**
     * Project-Based Routing: an employee who holds an eligible active project must name one, and project manager
     * approval is mandatory. Employees without an eligible project follow the approved direct-manager route.
     */
    public function projectApprovalMandatory(Employee $employee, string $requestType, ?string $date = null): bool
    {
        return ! $employee->is_hod
            && $this->classificationFor($employee, $requestType) === ApprovalRoutingMode::CLASSIFICATION_PROJECT_BASED
            && $this->hasEligibleProject($employee, $date);
    }

    /**
     * Whether leaving the project empty would drop a project approval step that applies to this requester.
     *
     * The resolver reports every step it skipped because a condition did not hold. A skipped project step means the
     * route expects a project here, so an employee who has one to name must name it. An employee with no applicable
     * project assignment keeps the direct manager approval only, which is the approved behaviour.
     *
     * @param  list<array{step_order?: int, source?: string, reason?: string}>  $removed
     */
    public function requiresProject(Employee $employee, array $removed, ?string $date = null): bool
    {
        if ($employee->is_hod) {
            return false;
        }

        foreach ($removed as $step) {
            if (($step['source'] ?? null) === ApprovalStepSource::PROJECT_MANAGER && ($step['reason'] ?? null) === 'condition_not_met') {
                return $this->hasEligibleProject($employee, $date);
            }
        }

        return false;
    }
}
