<?php

namespace App\Http\Controllers\Api\V1;

use App\Approval\ApprovalRequestType;
use App\Approval\ApprovalRouteContext;
use App\Approval\ApprovalRouteResolver;
use App\Approval\ApprovalRouteService;
use App\Approval\ApprovalRouteSuggester;
use App\Approval\ApprovalRoutingMode;
use App\Approval\ApprovalStepCondition;
use App\Approval\ApprovalStepSource;
use App\Approval\ProjectRouting;
use App\Approval\RouteGovernance;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Approval\SaveApprovalRouteRequest;
use App\Models\ApprovalWorkflowStep;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\OrgPosition;
use App\Models\Project;
use App\Models\User;
use App\Organization\OrgReadModel;
use App\Organization\OrgService;
use App\Rbac\PermissionResolver;
use App\Services\Workflow\ApprovalWorkflowGenerator;
use App\Services\Workflow\ApprovalWorkflowTransitionService;
use App\Services\Workflow\ApproverEligibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 4.1.B: approval route configuration, the organization-based preview, and the routing preview a
 * requester sees before submitting.
 */
class ApprovalRouteController extends Controller
{
    public function __construct(
        private ApprovalRouteService $routes,
        private ApprovalRouteSuggester $suggester,
        private ApprovalRouteResolver $resolver,
        private ApprovalWorkflowGenerator $generator,
        private ApproverEligibility $eligibility,
        private ProjectRouting $projectRouting
    ) {}

    /**
     * Every request type with its configured route, if any.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(PermissionResolver::has($user, 'approval_routes.view') || PermissionResolver::has($user, 'approval_routes.manage'), 403);

        $allRoutes = collect($this->routes->all((int) $user->company_id));
        $all = $allRoutes->whereNull('retired_at');
        $configured = $all->whereNull('department_id')->keyBy('request_type');
        $canManage = PermissionResolver::has($user, 'approval_routes.manage');

        return response()->json([
            'can_manage' => $canManage,
            'request_types' => array_map(fn (string $type) => [
                'type' => $type,
                'live' => ApprovalRequestType::isLive($type),
                'configured' => $configured->has($type),
            ], ApprovalRequestType::ALL),
            'routes' => $all->values()->all(),
            'archived_routes' => $allRoutes->whereNotNull('retired_at')->values()->all(),
            'modes' => ApprovalRoutingMode::ALL,
            'departments' => $canManage ? $this->departments((int) $user->company_id) : [],
            'sources' => ApprovalStepSource::ALL,
            'conditions' => ApprovalStepCondition::ALL,
            // Phase 4.1.C: the configuration form picks a position or an employee for a step. Both lists stay inside
            // the tenant and are only sent to someone who can actually save a route.
            'positions' => $canManage ? $this->positions((int) $user->company_id) : [],
            'employees' => $canManage ? $this->employees((int) $user->company_id) : [],
        ]);
    }

    public function retire(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->routes->retire($request->user(), $id, $request->all())]);
    }

    /**
     * Departments an override may be scoped to.
     *
     * @return list<array<string, mixed>>
     */
    private function departments(int $companyId): array
    {
        return Department::query()
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Department $d) => ['id' => (int) $d->id, 'name' => $d->name])
            ->values()
            ->all();
    }

    /**
     * Active positions a route step may name.
     *
     * @return list<array<string, mixed>>
     */
    private function positions(int $companyId): array
    {
        return OrgPosition::query()
            ->where('company_id', $companyId)
            ->where('kind', 'position')
            ->where('status', 'active')
            ->orderBy('title')
            ->get(['id', 'title', 'executive_leave_recording'])
            ->map(fn (OrgPosition $position) => [
                'id' => (int) $position->id,
                'title' => $position->title,
                'executive_leave_recording' => (bool) $position->executive_leave_recording,
            ])
            ->values()
            ->all();
    }

    /**
     * Active employees a route step may designate as its approver.
     *
     * @return list<array<string, mixed>>
     */
    private function employees(int $companyId): array
    {
        return Employee::query()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->where('employment_status', 'active')
            ->orderBy('first_name')
            ->limit(300)
            ->get(['id', 'first_name', 'last_name', 'employee_number'])
            ->map(fn (Employee $employee) => [
                'id' => (int) $employee->id,
                'name' => trim($employee->first_name.' '.$employee->last_name),
                'employee_number' => $employee->employee_number,
            ])
            ->values()
            ->all();
    }

    /**
     * Phase 4.1 correction: search any active employee of the tenant by name or employee number, so a designated
     * approver is never out of reach because the tenant has more employees than a fixed list would show.
     */
    public function searchEmployees(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(PermissionResolver::has($user, 'approval_routes.manage'), 403);

        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $term = trim((string) ($data['q'] ?? ''));

        $query = Employee::query()
            ->where('company_id', $user->company_id)
            ->whereNull('deleted_at')
            ->where('employment_status', 'active');

        if ($term !== '') {
            $needle = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($term)).'%';
            $query->where(fn ($w) => $w->whereRaw("LOWER(first_name) LIKE ? ESCAPE '\\'", [$needle])
                ->orWhereRaw("LOWER(last_name) LIKE ? ESCAPE '\\'", [$needle])
                ->orWhereRaw("LOWER(first_name || ' ' || last_name) LIKE ? ESCAPE '\\'", [$needle])
                ->orWhereRaw("LOWER(employee_number) LIKE ? ESCAPE '\\'", [$needle]));
        }

        $total = (clone $query)->count();

        return response()->json([
            'total' => $total,
            'employees' => $query->orderBy('first_name')->orderBy('last_name')->limit(50)
                ->get(['id', 'first_name', 'last_name', 'employee_number'])
                ->map(fn (Employee $employee) => [
                    'id' => (int) $employee->id,
                    'name' => trim($employee->first_name.' '.$employee->last_name),
                    'employee_number' => $employee->employee_number,
                ])->values()->all(),
        ]);
    }

    /**
     * The preview generated from the organization structure. It never saves anything.
     */
    public function suggest(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(PermissionResolver::has($user, 'approval_routes.manage'), 403);

        $data = $request->validate([
            'request_type' => ['required', 'string', Rule::in(ApprovalRequestType::ALL)],
            'executive_position_id' => ['nullable', 'integer', Rule::exists('org_positions', 'id')->where('company_id', $user->company_id)],
        ]);

        return response()->json($this->suggester->suggest(
            (int) $user->company_id,
            (string) $data['request_type'],
            isset($data['executive_position_id']) ? (int) $data['executive_position_id'] : null,
        ));
    }

    /**
     * Save a route. The request must carry an explicit confirmation, and every change is audited.
     */
    public function save(SaveApprovalRouteRequest $request, string $requestType): JsonResponse
    {
        $user = $request->user();
        abort_unless(PermissionResolver::has($user, 'approval_routes.manage'), 403);
        abort_unless(ApprovalRequestType::isKnown($requestType), 404);

        $steps = array_map(fn (array $step) => [
            'source' => $step['source'],
            'position_id' => $step['position_id'] ?? null,
            'employee_id' => $step['employee_id'] ?? null,
            'conditions' => $step['conditions'] ?? [ApprovalStepCondition::ALWAYS],
            'allow_alternative' => (bool) ($step['allow_alternative'] ?? true),
        ], $request->input('steps', []));

        $saved = $this->routes->save(
            $user,
            $requestType,
            $steps,
            $request->boolean('reminders_enabled', true),
            (int) $request->input('reminder_after_hours', 24),
            (int) $request->input('reminder_repeat_hours', 24),
            (string) $request->input('source', 'manual'),
            $request->filled('department_id') ? (int) $request->input('department_id') : null,
            $request->filled('classification') ? (string) $request->input('classification') : null,
            $request->has('substitute_exempt_leave_type_ids') ? array_map('intval', (array) $request->input('substitute_exempt_leave_type_ids')) : null,
        );

        return response()->json(['route' => $saved]);
    }

    /**
     * The routing preview shown to a requester before submitting, and to HR before recording on behalf.
     *
     * It runs the same resolver the submission runs, so what is shown is what will be created.
     */
    public function preview(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'request_type' => ['required', 'string', Rule::in(ApprovalRequestType::LIVE)],
            'employee_id' => ['nullable', 'integer'],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('company_id', $user->company_id)],
            'substitute_employee_id' => ['nullable', 'integer'],
            'leave_type_id' => ['nullable', 'integer'],
            'date' => ['nullable', 'date'],
        ]);

        $employee = $this->targetEmployee($user, $data['employee_id'] ?? null);
        abort_unless($employee, 422, __('approvals.employee_required'));

        $requestType = (string) $data['request_type'];
        $projectId = isset($data['project_id']) ? (int) $data['project_id'] : null;
        $substituteId = isset($data['substitute_employee_id']) ? (int) $data['substitute_employee_id'] : null;
        $date = $data['date'] ?? null;

        $date = $date ?: OrgService::today((int) $user->company_id);
        $route = RouteGovernance::effectiveRoute($this->projectRouting, $employee, $requestType);
        $configured = $this->projectRouting->routeFor($employee, $requestType) !== null;

        // The projects the requester may name on the request date, and whether the named one can be used at all.
        $projects = $this->projectRouting->eligibleProjects($employee, $date);
        $projectIssue = $this->projectRouting->issueFor($employee, $projectId, $date);
        $projectProblems = $projectIssue === null ? [] : [$projectIssue];

        if (! $route) {
            return response()->json([
                'request_type' => $requestType,
                'configured' => false,
                'employee' => $this->describe($employee),
                'steps' => $this->legacyPreview($requestType, $employee, $projectId, $date),
                'removed' => [],
                'issues' => $projectProblems,
                'projects' => $projects,
                'project_required' => false,
                'classification' => ApprovalRoutingMode::CLASSIFICATION_PROJECT_BASED,
                'substitute_required' => false,
            ]);
        }

        $context = new ApprovalRouteContext(
            companyId: (int) $user->company_id,
            requestType: $requestType,
            employee: $employee,
            projectId: $projectId,
            substituteEmployeeId: $substituteId,
            date: $date,
            leaveTypeId: isset($data['leave_type_id']) ? (int) $data['leave_type_id'] : null,
        );
        $resolved = $this->resolver->resolve($route, $context);
        $governance = RouteGovernance::issue($requestType, $resolved, $context, $this->projectRouting);
        $issues = array_values(array_unique(array_merge($resolved['issues'], $projectProblems, $governance === null ? [] : [$governance])));

        return response()->json([
            'request_type' => $requestType,
            'configured' => $configured,
            'employee' => $this->describe($employee),
            'steps' => $resolved['steps'],
            'removed' => $resolved['removed'],
            'issues' => $issues,
            'projects' => $projects,
            'project_required' => $projectId === null && ($this->projectRouting->projectApprovalMandatory($employee, $requestType, $date) || $this->projectRouting->requiresProject($employee, $resolved['removed'], $date)),
            'project_approval_mandatory' => $this->projectRouting->projectApprovalMandatory($employee, $requestType, $date),
            'classification' => $route->classification(),
            'substitute_required' => collect($resolved['steps'])->contains(fn ($s) => $s['source'] === ApprovalStepSource::SUBSTITUTE),
        ]);
    }

    /**
     * Candidates the requester may choose from: alternative approvers, and colleagues who can substitute.
     */
    public function candidates(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = trim((string) $request->query('q', ''));
        $employee = $user->employee;
        if ($request->filled('step_id')) {
            $step = ApprovalWorkflowStep::with('workflow.approvable.employee')->findOrFail($request->integer('step_id'));
            $workflow = $step->workflow;
            $target = $workflow->approvable;
            $transition = app(ApprovalWorkflowTransitionService::class);
            abort_unless($workflow->status === 'pending' && $workflow->currentStep()?->id === $step->id, 409);
            $permission = $transition->requiresResolution($workflow, $step, $target) ? 'requests.resolve' : 'requests.reroute';
            abort_unless(PermissionResolver::has($user, $permission), 403);
            $context = new ApprovalRouteContext((int) $user->company_id, $target instanceof LeaveRequest ? 'leave' : 'permission',
                $target->employee, $target->project_id, date: ($target instanceof LeaveRequest ? $target->start_date : $target->date)->toDateString());
            $rows = app(ApprovalRouteResolver::class)->administrativeCandidates($step, $context)
                ->filter(fn ($e) => $e->user_id !== $user->id && $e->user_id !== $workflow->submitted_by_user_id && $e->id !== $step->approver_employee_id)
                ->filter(fn ($e) => $q === '' || str_contains(mb_strtolower($e->first_name.' '.$e->last_name.' '.$e->employee_number), mb_strtolower($q)));

            return response()->json(['approvers' => $rows->take(40)->map(fn ($e) => $this->describe($e))->values(), 'colleagues' => []]);
        }
        abort_unless($employee, 403);

        $base = Employee::query()
            ->where('company_id', $user->company_id)
            ->whereNull('deleted_at')
            ->where('employment_status', 'active')
            ->where('id', '!=', $employee->id)
            ->with(['user', 'jobTitle', 'department']);

        if ($q !== '') {
            $needle = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
            $base->where(fn ($w) => $w->where('first_name', 'like', $needle)
                ->orWhere('last_name', 'like', $needle)
                ->orWhere('employee_number', 'like', $needle));
        }

        $rows = $base->orderBy('first_name')->limit(40)->get();

        $approvers = $rows->filter(fn (Employee $e) => $e->user && PermissionResolver::has($e->user, 'requests.approve_assigned'));
        $day = $request->validate(['date' => ['nullable', 'date']])['date'] ?? OrgService::today((int) $user->company_id);
        $colleagues = $rows->filter(fn (Employee $e) => ApproverEligibility::substituteDepartmentAllowed($employee, $e)
            && app(ApproverEligibility::class)->reason($e, (int) $user->company_id, $day, false) === null);

        return response()->json([
            'approvers' => $approvers->take(20)->map(fn (Employee $e) => $this->describe($e))->values()->all(),
            'colleagues' => $colleagues->take(20)->map(fn (Employee $e) => $this->describe($e))->values()->all(),
        ]);
    }

    /**
     * The routing a tenant without a configured route still uses, shown so the requester is never guessing.
     *
     * @return list<array<string, mixed>>
     */
    private function legacyPreview(string $requestType, Employee $employee, ?int $projectId, ?string $date): array
    {
        $company = $employee->company;
        $project = $projectId ? Project::withoutGlobalScopes()->where('company_id', $employee->company_id)->find($projectId) : null;

        $steps = $requestType === ApprovalRequestType::LEAVE
            ? $this->generator->legacyLeaveSteps($employee, $project, $company)
            : $this->generator->legacyPermissionSteps($employee, $company);

        $day = $date ?: OrgService::today((int) $employee->company_id);
        $out = [];
        $order = 0;
        foreach ($steps as $step) {
            $order++;
            $approver = $step['approver_employee_id']
                ? Employee::withoutGlobalScopes()->where('company_id', $employee->company_id)->with(['user', 'jobTitle', 'department'])->find($step['approver_employee_id'])
                : null;
            $why = $approver ? $this->eligibility->reason($approver, (int) $employee->company_id, $day, true) : 'missing_approver';
            $eligible = $why === null;
            $out[] = [
                'step_order' => $order,
                'source' => $step['role_type'],
                'conditions' => [ApprovalStepCondition::ALWAYS],
                'allow_alternative' => false,
                'status' => $eligible ? ApprovalRouteResolver::RESOLVED : ApprovalRouteResolver::UNRESOLVED,
                'issue' => $why,
                'approver_employee_id' => $approver?->id,
                'approver' => $approver ? $this->describe($approver) : null,
            ];
        }

        return $out;
    }

    private function targetEmployee(User $user, ?int $employeeId): ?Employee
    {
        $own = $user->employee;
        if ($employeeId === null || $employeeId === $own?->id) {
            return $own;
        }
        abort_unless(PermissionResolver::has($user, 'requests.submit_on_behalf'), 403);

        return Employee::where('company_id', $user->company_id)->find($employeeId);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Employee $employee): array
    {
        return OrgReadModel::card($employee) + [
            'employee_number' => $employee->employee_number,
        ];
    }
}
