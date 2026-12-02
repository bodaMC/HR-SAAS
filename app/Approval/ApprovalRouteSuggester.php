<?php

namespace App\Approval;

use App\Enums\EmploymentStatus;
use App\Models\ApprovalRoute;
use App\Models\ApprovalRouteStep;
use App\Models\Employee;
use App\Models\OrgPosition;
use App\Models\Project;
use App\Models\ProjectAssignment;
use App\Organization\OrgService;
use App\Projects\ProjectAccess;
use Illuminate\Database\Eloquent\Collection;

/**
 * Phase 4.1.B: the "generate from the organization structure" preview.
 *
 * It reads the Phase 3.4 structure and the Phase 3.5 project staffing, proposes an ordered route, and reports
 * what the organization cannot currently resolve. It never saves: the caller reviews, edits and then confirms.
 *
 * The approved MISRCONSULT routing (specification section 6) is expressed here as sources and conditions, not as
 * names, employee ids or company ids.
 */
final class ApprovalRouteSuggester
{
    /** How many current employees are resolved one by one to measure coverage. */
    private const COVERAGE_SAMPLE = 200;

    public function __construct(private ApprovalRouteResolver $resolver) {}

    /**
     * @return array{request_type: string, steps: list<array<string, mixed>>, coverage: array<string, mixed>, diagnostics: list<array<string, mixed>>}
     */
    public function suggest(int $companyId, string $requestType, ?int $executivePositionId = null): array
    {
        $steps = $this->template($requestType, $executivePositionId);

        return [
            'request_type' => $requestType,
            'steps' => $steps,
            'coverage' => $this->coverage($companyId, $requestType, $steps),
            'diagnostics' => $this->diagnostics($companyId, $steps),
        ];
    }

    /**
     * The proposed route for a request type.
     *
     * @return list<array<string, mixed>>
     */
    public function template(string $requestType, ?int $executivePositionId = null): array
    {
        $manager = fn (array $conditions) => [
            'source' => ApprovalStepSource::DIRECT_MANAGER,
            'conditions' => $conditions,
            'allow_alternative' => true,
            'position_id' => null,
            'employee_id' => null,
        ];
        $projectManager = fn (array $conditions) => [
            'source' => ApprovalStepSource::PROJECT_MANAGER,
            'conditions' => $conditions,
            'allow_alternative' => true,
            'position_id' => null,
            'employee_id' => null,
        ];
        $executive = [
            'source' => ApprovalStepSource::EXECUTIVE_POSITION,
            'conditions' => [ApprovalStepCondition::REQUESTER_IS_DEPARTMENT_MANAGER],
            'allow_alternative' => true,
            'position_id' => $executivePositionId,
            'employee_id' => null,
        ];

        return match ($requestType) {
            // Leave and permission: substitute first (leave only), then direct manager, then one project manager.
            // A department manager goes straight to the executive position.
            ApprovalRequestType::LEAVE => [
                ['source' => ApprovalStepSource::SUBSTITUTE, 'conditions' => [ApprovalStepCondition::ALWAYS], 'allow_alternative' => false, 'position_id' => null, 'employee_id' => null],
                $manager([ApprovalStepCondition::REQUESTER_NOT_DEPARTMENT_MANAGER]),
                $projectManager([ApprovalStepCondition::HAS_PROJECT, ApprovalStepCondition::REQUESTER_NOT_DEPARTMENT_MANAGER]),
                $executive,
            ],
            ApprovalRequestType::PERMISSION => [
                $manager([ApprovalStepCondition::REQUESTER_NOT_DEPARTMENT_MANAGER]),
                $projectManager([ApprovalStepCondition::HAS_PROJECT, ApprovalStepCondition::REQUESTER_NOT_DEPARTMENT_MANAGER]),
                $executive,
            ],
            // Recorded on behalf of a designated executive position and approved automatically; no route steps.
            ApprovalRequestType::EXECUTIVE_LEAVE => [],
            // Project employees: the project manager only. No project: the direct manager. A project manager
            // submitting for themselves: their own direct manager.
            ApprovalRequestType::OVERTIME => [
                $projectManager([ApprovalStepCondition::HAS_PROJECT, ApprovalStepCondition::REQUESTER_NOT_PROJECT_MANAGER]),
                $manager([ApprovalStepCondition::NO_PROJECT, ApprovalStepCondition::REQUESTER_NOT_PROJECT_MANAGER]),
                $manager([ApprovalStepCondition::REQUESTER_IS_PROJECT_MANAGER]),
            ],
            ApprovalRequestType::BUSINESS_MISSION => [
                $manager([ApprovalStepCondition::ALWAYS]),
                $projectManager([ApprovalStepCondition::HAS_PROJECT]),
            ],
            // Emergency departure justification needs an authorized HR review.
            ApprovalRequestType::MIDDAY_DEPARTURE => [
                $manager([ApprovalStepCondition::ALWAYS]),
                ['source' => ApprovalStepSource::HR, 'conditions' => [ApprovalStepCondition::ALWAYS], 'allow_alternative' => false, 'position_id' => null, 'employee_id' => null],
            ],
            default => [],
        };
    }

    /**
     * How many current employees this route resolves without a gap.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array<string, mixed>
     */
    private function coverage(int $companyId, string $requestType, array $steps): array
    {
        $employees = Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->where('employment_status', EmploymentStatus::Active->value)
            ->orderBy('id')
            ->limit(self::COVERAGE_SAMPLE + 1)
            ->get();

        $total = Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->where('employment_status', EmploymentStatus::Active->value)
            ->count();

        $sampled = $employees->take(self::COVERAGE_SAMPLE);
        $route = $this->probeRoute($companyId, $requestType, $steps);

        $fully = 0;
        $gaps = [];
        foreach ($sampled as $employee) {
            if ($route === null) {
                $fully++;

                continue;
            }
            $context = new ApprovalRouteContext($companyId, $requestType, $employee);
            $resolved = $this->resolver->resolve($route, $context);
            $unresolved = array_values(array_filter($resolved['steps'], fn ($s) => $s['status'] === ApprovalRouteResolver::UNRESOLVED));
            if ($unresolved === []) {
                $fully++;

                continue;
            }
            if (count($gaps) < 10) {
                $gaps[] = [
                    'employee_id' => $employee->id,
                    'employee_number' => $employee->employee_number,
                    'name' => trim($employee->first_name.' '.$employee->last_name),
                    'issues' => array_values(array_unique(array_map(fn ($s) => (string) $s['issue'], $unresolved))),
                ];
            }
        }

        return [
            'employees' => $total,
            'sampled' => $total > self::COVERAGE_SAMPLE,
            'fully_resolvable' => $fully,
            'with_gaps' => $sampled->count() - $fully,
            'gap_examples' => $gaps,
        ];
    }

    /** An unsaved route built from the proposed steps, so coverage runs through the real resolver. */
    private function probeRoute(int $companyId, string $requestType, array $steps): ?ApprovalRoute
    {
        if ($steps === []) {
            return null;
        }

        $route = new ApprovalRoute;
        $route->company_id = $companyId;
        $route->request_type = $requestType;

        $models = [];
        foreach ($steps as $index => $step) {
            // A substitute is named per submission, so it cannot be measured in advance and is not a gap here.
            if ($step['source'] === ApprovalStepSource::SUBSTITUTE) {
                continue;
            }
            $model = new ApprovalRouteStep;
            $model->company_id = $companyId;
            $model->step_order = $index + 1;
            $model->source = $step['source'];
            $model->conditions = $step['conditions'];
            $model->allow_alternative = (bool) $step['allow_alternative'];
            $model->position_id = $step['position_id'] ?? null;
            $model->employee_id = $step['employee_id'] ?? null;
            $models[] = $model;
        }

        if ($models === []) {
            return null;
        }

        $route->setRelation('steps', new Collection($models));

        return $route;
    }

    /**
     * Structural problems in the organization that this route will run into.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    private function diagnostics(int $companyId, array $steps): array
    {
        $out = [];

        $needsExecutive = collect($steps)->contains(fn ($s) => $s['source'] === ApprovalStepSource::EXECUTIVE_POSITION);
        if ($needsExecutive && collect($steps)->firstWhere('source', ApprovalStepSource::EXECUTIVE_POSITION)['position_id'] === null) {
            $out[] = ['code' => 'executive_position_not_configured', 'count' => null];
        }

        $needsProjectManager = collect($steps)->contains(fn ($s) => $s['source'] === ApprovalStepSource::PROJECT_MANAGER);
        if ($needsProjectManager) {
            $withManager = ProjectAssignment::query()
                ->where('company_id', $companyId)->where('status', 'active')
                ->whereIn('role_class', ProjectAccess::MANAGEMENT)
                ->distinct()->pluck('project_id')->all();
            $projects = Project::withoutGlobalScopes()->where('company_id', $companyId)
                ->where('is_active', true)->whereNotIn('id', $withManager)->count();
            if ($projects > 0) {
                $out[] = ['code' => 'projects_without_manager', 'count' => $projects];
            }
        }

        $needsManager = collect($steps)->contains(fn ($s) => in_array($s['source'], [ApprovalStepSource::DIRECT_MANAGER, ApprovalStepSource::ACTING_MANAGER], true));
        if ($needsManager) {
            $today = OrgService::today($companyId);
            $vacant = OrgPosition::withoutGlobalScopes()->where('company_id', $companyId)
                ->where('status', 'active')->where('kind', 'position')
                ->whereDoesntHave('assignments', fn ($q) => $q->where('status', 'active')
                    ->where('starts_on', '<=', $today)
                    ->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on', '>=', $today)))
                ->count();
            if ($vacant > 0) {
                $out[] = ['code' => 'vacant_positions', 'count' => $vacant];
            }
        }

        return $out;
    }
}
