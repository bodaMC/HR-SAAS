<?php

use App\Accounts\AccountGuard;
use App\Approval\ApprovalRoutingMode;
use App\Approval\ProjectRouting;
use App\Models\ApprovalRoute;
use App\Models\ApprovalWorkflow;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Models\OrgPosition;
use App\Models\OrgPositionAssignment;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\Project;
use App\Models\ProjectAssignment;
use App\Projects\ProjectStructureService;
use App\Rbac\PermissionResolver;
use App\Rbac\RbacService;
use App\Rbac\RoleReconciler;
use App\Services\Leave\LeaveDayCalculator;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->world = lc_world();
    $this->date = now()->next('Monday')->toDateString();
});

function rt_position(Company $c, string $code, ?OrgPosition $parent = null, ?int $departmentId = null): OrgPosition
{
    app(TenantContext::class)->set($c);
    $p = OrgPosition::create([
        'code' => $code, 'title' => $code, 'kind' => 'position', 'status' => 'active',
        'parent_id' => $parent?->id, 'department_id' => $departmentId,
    ]);
    app(TenantContext::class)->clear();

    return $p;
}

function rt_assign(Company $c, OrgPosition $position, Employee $employee, string $type = 'primary', bool $placement = true): void
{
    app(TenantContext::class)->set($c);
    OrgPositionAssignment::create([
        'position_id' => $position->id, 'employee_id' => $employee->id, 'type' => $type,
        'starts_on' => now()->subYear()->toDateString(), 'status' => 'active', 'is_primary_placement' => $placement,
    ]);
    app(TenantContext::class)->clear();
}

function rt_route($test, string $token, string $type, array $steps, array $extra = [])
{
    // Phase 4.1 governance (F2): a leave route always starts with the mandatory substitute step.
    if ($type === 'leave' && ! collect($steps)->contains(fn ($s) => ($s['source'] ?? '') === 'substitute') && empty($extra['__no_sub'])) {
        array_unshift($steps, ['source' => 'substitute', 'conditions' => ['always'], 'allow_alternative' => false]);
    }
    unset($extra['__no_sub']);

    return lc_call($test, $token, 'PUT', "/api/v1/approval-routes/$type", $extra + [
        'confirm' => true,
        'reminders_enabled' => true,
        'reminder_after_hours' => 24,
        'reminder_repeat_hours' => 24,
        'steps' => $steps,
    ]);
}

function rt_leave($test, array $extra = [])
{
    $w = $test->world;
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::firstOrCreate(['code' => 'SPECIAL'], ['name' => 'Special leave', 'is_active' => true]);
    app(TenantContext::class)->clear();

    return lc_call($test, $w['empT'], 'POST', '/api/v1/leave-requests', $extra + [
        'substitute_employee_id' => $w['eNone']->id,
        'leave_type_id' => $type->id, 'start_date' => $test->date, 'end_date' => $test->date, 'reason' => 'Routing test',
    ]);
}

function rt_permission($test, array $extra = [], ?string $token = null)
{
    $w = $test->world;

    return lc_call($test, $token ?? $w['empT'], 'POST', '/api/v1/permission-requests', $extra + [
        'date' => $test->date, 'start_time' => '10:00', 'end_time' => '11:00:00', 'type' => 'deduction', 'duration_hours' => 1,
    ]);
}

function rt_project(Company $c, Employee $manager, array $role = ['main_manager']): Project
{
    app(TenantContext::class)->set($c);
    $project = Project::create([
        'name' => 'Routing project', 'code' => 'PRJ-'.strtoupper(Str::random(6)),
        'start_date' => now()->subMonth()->toDateString(), 'is_active' => true, 'status' => 'active',
    ]);
    ProjectStructureService::ensureDefaults((int) $c->id);
    foreach ($role as $class) {
        $assignment = new ProjectAssignment;
        $assignment->company_id = $c->id;
        $assignment->fill([
            'project_id' => $project->id, 'employee_id' => $manager->id, 'role_class' => $class,
            'project_role_id' => DB::table('project_roles')->where('company_id', $c->id)
                ->where('functional_class', $class)->value('id'),
            'scope_type' => 'project', 'starts_on' => now()->subMonth()->toDateString(), 'status' => 'active',
        ]);
        $assignment->save();
    }
    app(TenantContext::class)->clear();

    return $project;
}

test('a configured leave route replaces the previous routing and resolves the direct manager', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => true],
    ])->assertOk();

    $id = rt_leave($this)->assertCreated()->json('data.id');
    $flow = LeaveRequest::findOrFail($id)->workflow;

    expect($flow->steps)->toHaveCount(2)
        ->and($flow->steps[1]->role_type)->toBe('direct_manager')
        ->and($flow->steps[1]->approver_employee_id)->toBe($w['eHr']->id)
        ->and($flow->steps[1]->status)->toBe('pending');
});

test('a tenant without a configured route keeps the previous routing', function () {
    $w = $this->world;
    $w['eEmp']->update(['manager_id' => $w['eHr']->id]);
    $w['c']->forceFill(['ceo_employee_id' => $w['eSa']->id])->save();
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);

    $id = rt_permission($this)->assertCreated()->json('data.id');
    $roles = PermissionRequest::findOrFail($id)->workflow->steps->pluck('role_type')->all();

    expect($roles)->toBe(['direct_manager']);
});

test('a project step applies only when the request carries a project', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr2']);
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'project_manager', 'conditions' => ['has_project']],
    ])->assertOk();

    // Project-Based Routing: an employee with an eligible active project cannot skip the project approval.
    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');

    $with = LeaveRequest::findOrFail(rt_leave($this, ['project_id' => $project->id])->json('data.id'))->workflow;
    expect($with->steps)->toHaveCount(3)
        ->and($with->steps[2]->role_type)->toBe('project_manager')
        ->and($with->steps[2]->approver_employee_id)->toBe($w['eHr2']->id);
});

test('the requester is never an approver of their own request', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    // The requester holds the manager position above their own placement.
    rt_assign($w['c'], $manager, $w['eEmp'], 'primary', false);
    rt_assign($w['c'], $own, $w['eEmp']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();

    $id = rt_leave($this)->assertCreated()->json('data.id');
    $flow = LeaveRequest::findOrFail($id)->workflow;

    // Phase 4.1: the self-approval step is waived (never routed to the requester); the mandatory substitute remains.
    expect($flow->steps)->toHaveCount(1)
        ->and($flow->steps[0]->role_type)->toBe('substitute')
        ->and($flow->steps->pluck('approver_employee_id')->all())->not->toContain($w['eEmp']->id);
});

test('the same person is asked once when two steps resolve to them', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    $project = rt_project($w['c'], $w['eHr']);
    rt_member($w['c'], $project, $w['eEmp']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'project_manager', 'conditions' => ['has_project']],
    ])->assertOk();

    $flow = LeaveRequest::findOrFail(rt_leave($this, ['project_id' => $project->id])->json('data.id'))->workflow;

    expect($flow->steps)->toHaveCount(2)->and($flow->steps[1]->approver_employee_id)->toBe($w['eHr']->id);
});

test('a required step without a resolvable approver stays and waits for HR resolution', function () {
    $w = $this->world;
    // No position, no manager: the direct manager cannot be resolved.
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();

    $id = rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id])->assertCreated()->json('data.id');
    $flow = LeaveRequest::findOrFail($id)->workflow;

    expect($flow->steps)->toHaveCount(2)
        ->and($flow->steps[1]->approver_employee_id)->toBeNull()
        ->and($flow->steps[1]->status)->toBe('pending');

    lc_role($w['c'], ['requests.resolve'], $w['hr2']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr2']);
    rt_manager_world($this);
    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $flow->steps[0]->id])->assertOk();
    lc_call($this, $w['saT'], 'GET', "/api/v1/leave-requests/$id")->assertOk()
        ->assertJsonPath('meta.approval_requires_resolution', true);

    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/reassign", [
        'step_id' => $flow->steps[1]->id, 'approver_employee_id' => $w['eHr']->id,
    ])->assertOk();
    lc_call($this, $w['saT'], 'GET', "/api/v1/leave-requests/$id")->assertOk()
        ->assertJsonPath('meta.approval_requires_resolution', false);
});

test('an alternative approver chosen by the requester must stand in the step managerial relationship', function () {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $managerPosition = OrgPosition::where('code', 'MGR')->firstOrFail();
    rt_assign($w['c'], $managerPosition, $w['eHr2'], 'deputy', false);
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => true],
    ])->assertOk();

    // The deputy on the manager position is a valid alternative and is used.
    $chosen = rt_leave($this, [
        'alternative_approvers' => [['step_order' => 2, 'employee_id' => $w['eHr2']->id]],
    ])->assertCreated()->json('data.id');
    expect(LeaveRequest::findOrFail($chosen)->workflow->steps[1]->approver_employee_id)->toBe($w['eHr2']->id);

    // eNone has no relationship to the step, so the choice is refused instead of silently replaced.
    rt_leave($this, [
        'alternative_approvers' => [['step_order' => 2, 'employee_id' => $w['eNone']->id]],
    ])->assertStatus(422)->assertJsonPath('codes.alternative_approvers.0', 'alternative_ineligible');

    // A step the route no longer offers cannot be applied.
    rt_leave($this, [
        'alternative_approvers' => [['step_order' => 9, 'employee_id' => $w['eHr']->id]],
    ])->assertStatus(422)->assertJsonPath('codes.alternative_approvers.0', 'route_changed');
});

test('a leave substitute approves first without needing the approval permission', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'substitute', 'conditions' => ['always'], 'allow_alternative' => false],
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();

    $without = LeaveRequest::findOrFail(rt_leave($this, ['substitute_employee_id' => null])->json('data.id'))->workflow;
    expect($without->steps[0]->role_type)->toBe('substitute')
        ->and($without->steps[0]->approver_employee_id)->toBeNull();

    $id = rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id])->assertCreated()->json('data.id');
    $flow = LeaveRequest::findOrFail($id)->workflow;
    expect($flow->steps[0]->approver_employee_id)->toBe($w['eHr2']->id);

    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $flow->steps[0]->id])->assertOk();
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $flow->steps[1]->id])->assertOk();
    expect(LeaveRequest::findOrFail($id)->status)->toBe('approved');
});

test('a department manager is routed to the configured executive position', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $ceo, $w['eSa']);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    $w['eEmp']->update(['is_hod' => true]);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['requester_not_department_manager']],
        ['source' => 'executive_position', 'position_id' => $ceo->id, 'conditions' => ['requester_is_department_manager']],
    ])->assertOk();

    $flow = LeaveRequest::findOrFail(rt_leave($this)->json('data.id'))->workflow;

    expect($flow->steps)->toHaveCount(2)
        ->and($flow->steps[1]->role_type)->toBe('executive_position')
        ->and($flow->steps[1]->approver_employee_id)->toBe($w['eSa']->id);
});

test('an acting holder covers a vacant manager position', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr'], 'acting');
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();

    $flow = LeaveRequest::findOrFail(rt_leave($this)->json('data.id'))->workflow;
    expect($flow->steps[1]->approver_employee_id)->toBe($w['eHr']->id);
});

test('an absent approver is replaced by the position deputy, otherwise left for HR', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $manager, $w['eHr2'], 'deputy', false);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr2']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();

    // The manager is on approved leave on the request date.
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::firstOrCreate(['code' => 'SPECIAL'], ['name' => 'Special leave', 'is_active' => true]);
    LeaveRequest::factory()->approved()->create([
        'employee_id' => $w['eHr']->id, 'leave_type_id' => $type->id,
        'start_date' => $this->date, 'end_date' => $this->date,
    ]);
    app(TenantContext::class)->clear();

    $flow = LeaveRequest::findOrFail(rt_leave($this)->json('data.id'))->workflow;
    expect($flow->steps[1]->approver_employee_id)->toBe($w['eHr2']->id);

    // Without a deputy the step is kept and left unresolved.
    $w['eHr2']->update(['employment_status' => 'terminated']);
    $second = LeaveRequest::findOrFail(rt_leave($this)->json('data.id'))->workflow;
    expect($second->steps[1]->approver_employee_id)->toBe($w['eHr']->id)
        ->and($second->steps[1]->status)->toBe('pending');
});

test('a route step cannot point at another tenant, and saving needs confirmation', function () {
    $w = $this->world;
    $other = lc_world('b.test');
    $foreign = rt_position($other['c'], 'FOREIGN');

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'executive_position', 'position_id' => $foreign->id, 'conditions' => ['always']],
    ])->assertStatus(422);

    lc_call($this, $w['saT'], 'PUT', '/api/v1/approval-routes/leave', [
        'reminders_enabled' => true, 'reminder_after_hours' => 24, 'reminder_repeat_hours' => 24,
        'steps' => [['source' => 'direct_manager', 'conditions' => ['always']]],
    ])->assertStatus(422);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();
    expect(AuditLog::where('action', 'approval_route.created')->count())->toBe(1)
        ->and(ApprovalRoute::withoutGlobalScopes()->where('company_id', $w['c']->id)->count())->toBe(1)
        ->and(ApprovalRoute::withoutGlobalScopes()->where('company_id', $other['c']->id)->count())->toBe(0);
});

test('route configuration is gated by its own permission', function () {
    $w = $this->world;
    $steps = [['source' => 'direct_manager', 'conditions' => ['always']]];

    lc_call($this, $w['empT'], 'GET', '/api/v1/approval-routes')->assertForbidden();
    rt_route($this, $w['empT'], 'leave', $steps)->assertForbidden();

    lc_role($w['c'], ['approval_routes.view'], $w['emp']);
    lc_call($this, $w['empT'], 'GET', '/api/v1/approval-routes')->assertOk()
        ->assertJsonPath('can_manage', false);
    rt_route($this, $w['empT'], 'leave', $steps)->assertForbidden();
    lc_call($this, $w['empT'], 'GET', '/api/v1/approval-routes/suggest?request_type=leave')->assertForbidden();
});

test('the routing preview shows exactly the steps the submission creates', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();

    $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=leave')->assertOk()->json();
    $flow = LeaveRequest::findOrFail(rt_leave($this)->json('data.id'))->workflow;

    expect($preview['configured'])->toBeTrue()
        ->and($preview['steps'][1]['approver_employee_id'])->toBe($w['eHr']->id)
        ->and($flow->steps[1]->approver_employee_id)->toBe($w['eHr']->id)
        ->and($preview['steps'][1]['step_order'])->toBe($flow->steps[1]->step_order);
});

test('the approval center lists only what the caller may act on', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();
    $id = rt_leave($this, ['substitute_employee_id' => $w['eHr']->id])->assertCreated()->json('data.id');

    $pending = lc_call($this, $w['hrT'], 'GET', '/api/v1/approvals?scope=pending')->assertOk()->json('data');
    expect($pending)->toHaveCount(1)
        ->and($pending[0]['request']['id'])->toBe($id)
        ->and($pending[0]['actions']['can_decide'])->toBeTrue();

    expect(lc_call($this, $w['empT'], 'GET', '/api/v1/approvals?scope=pending')->json('data'))->toHaveCount(0);
    lc_call($this, $w['empT'], 'GET', '/api/v1/approvals?scope=unresolved')->assertForbidden();

    $step = LeaveRequest::findOrFail($id)->workflow->steps[0];
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $step->id])->assertOk();

    $completed = lc_call($this, $w['hrT'], 'GET', '/api/v1/approvals?scope=completed')->assertOk()->json('data');
    expect($completed)->toHaveCount(1)->and($completed[0]['step']['status'])->toBe('approved');
});

test('a legacy workflow is listed for repair only to a resolver', function () {
    $w = $this->world;
    lc_role($w['c'], ['requests.resolve'], $w['hr2']);
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::firstOrCreate(['code' => 'SPECIAL'], ['name' => 'Special leave', 'is_active' => true]);
    $request = LeaveRequest::create([
        'employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id,
        'start_date' => $this->date, 'end_date' => $this->date, 'calendar_days_count' => 1,
        'deducted_leave_days' => 1, 'status' => 'pending',
    ]);
    $flow = ApprovalWorkflow::create([
        'submitted_by_user_id' => null, 'approvable_type' => LeaveRequest::class, 'approvable_id' => $request->id,
        'status' => 'pending', 'current_step_order' => 1, 'total_steps' => 1,
    ]);
    $flow->steps()->create(['step_order' => 1, 'role_type' => 'team_leader', 'status' => 'pending']);
    app(TenantContext::class)->clear();

    lc_call($this, $w['empT'], 'GET', '/api/v1/approvals?scope=legacy')->assertForbidden();
    $rows = lc_call($this, $w['hr2T'], 'GET', '/api/v1/approvals?scope=legacy')->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0]['workflow']['legacy'])->toBeTrue();
});

test('reminders follow the configured timing, are de-duplicated and never approve anything', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ], ['reminder_after_hours' => 1, 'reminder_repeat_hours' => 24])->assertOk();

    $id = rt_leave($this, ['substitute_employee_id' => $w['eHr']->id])->assertCreated()->json('data.id');

    $this->artisan('approvals:send-reminders')->assertSuccessful();
    expect(Notification::where('type', 'approval_reminder')->count())->toBe(0);

    $this->travel(2)->hours();
    $this->artisan('approvals:send-reminders')->assertSuccessful();
    $this->artisan('approvals:send-reminders')->assertSuccessful();
    expect(Notification::where('type', 'approval_reminder')->count())->toBe(1)
        ->and(Notification::where('type', 'approval_reminder')->sole()->user_id)->toBe($w['hr']->id);

    $this->travel(25)->hours();
    $this->artisan('approvals:send-reminders')->assertSuccessful();
    expect(Notification::where('type', 'approval_reminder')->count())->toBe(2)
        ->and(LeaveRequest::findOrFail($id)->status)->toBe('pending')
        ->and(LeaveRequest::findOrFail($id)->workflow->status)->toBe('pending');
});

test('the tenant initialization is explicit, repeatable and never overwrites', function () {
    $w = $this->world;

    $this->artisan('approvals:initialize')->assertFailed();
    $this->artisan('approvals:initialize', ['--company' => 999999])->assertFailed();

    $this->artisan('approvals:initialize', ['--company' => $w['c']->id, '--dry-run' => true])->assertSuccessful();
    expect(ApprovalRoute::withoutGlobalScopes()->where('company_id', $w['c']->id)->count())->toBe(0);

    $this->artisan('approvals:initialize', ['--company' => $w['c']->id])->assertSuccessful();
    expect(ApprovalRoute::withoutGlobalScopes()->where('company_id', $w['c']->id)->count())->toBe(6);

    app(TenantContext::class)->set($w['c']);
    $leave = ApprovalRoute::forType($w['c']->id, 'leave');
    $sources = $leave->steps->pluck('source')->all();
    expect($sources)->toBe(['substitute', 'direct_manager', 'project_manager', 'executive_position'])
        ->and($leave->steps->firstWhere('source', 'executive_position')->position_id)->toBeNull();

    // A second run leaves every route untouched.
    $before = $leave->updated_at->toDateTimeString();
    $this->travel(1)->hours();
    $this->artisan('approvals:initialize', ['--company' => $w['c']->id])->assertSuccessful();
    expect(ApprovalRoute::withoutGlobalScopes()->where('company_id', $w['c']->id)->count())->toBe(6)
        ->and(ApprovalRoute::forType($w['c']->id, 'leave')->updated_at->toDateTimeString())->toBe($before);
    app(TenantContext::class)->clear();
});

test('the requester own list is narrowed to the caller even with a broader view permission', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::firstOrCreate(['code' => 'SPECIAL'], ['name' => 'Special leave', 'is_active' => true]);
    app(TenantContext::class)->clear();
    $body = ['leave_type_id' => $type->id, 'start_date' => $this->date, 'end_date' => $this->date, 'reason' => 'Own list test'];

    lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', $body)->assertSuccessful();
    lc_call($this, $w['hr2T'], 'POST', '/api/v1/leave-requests', $body)->assertSuccessful();
    lc_role($w['c'], ['requests.view'], $w['emp']);

    // Without the filter the broader view permission still returns the whole tenant.
    lc_call($this, $w['empT'], 'GET', '/api/v1/leave-requests')->assertOk()->assertJsonCount(2, 'data');

    lc_call($this, $w['empT'], 'GET', '/api/v1/leave-requests?mine=1')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employee.id', $w['eEmp']->id);

    lc_call($this, $w['empT'], 'GET', '/api/v1/permission-requests?mine=1')->assertOk()->assertJsonCount(0, 'data');
});

test('the route configuration read carries the positions and employees a step may name', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    lc_role($w['c'], ['approval_routes.view'], $w['emp']);

    lc_call($this, $w['empT'], 'GET', '/api/v1/approval-routes')->assertOk()
        ->assertJsonPath('can_manage', false)
        ->assertJsonCount(0, 'positions')
        ->assertJsonCount(0, 'employees');

    lc_role($w['c'], ['approval_routes.manage'], $w['hr2']);
    $res = lc_call($this, $w['hr2T'], 'GET', '/api/v1/approval-routes')->assertOk()->assertJsonPath('can_manage', true);

    expect(collect($res->json('positions'))->pluck('id'))->toContain($ceo->id)
        ->and(collect($res->json('employees'))->pluck('id'))->toContain($w['eEmp']->id);
});

test('the system super admin receives the approval route permissions by reconciliation and can delegate them', function () {
    $w = $this->world;
    app(RbacService::class)->ensureSystemRoles($w['c']);
    $this->artisan('rbac:reconcile-roles', ['--company' => $w['c']->id])->assertSuccessful();

    $held = fn (string $key) => DB::table('role_permissions')
        ->where('role_id', DB::table('roles')->where('company_id', $w['c']->id)->where('key', $key)->value('id'))
        ->pluck('permission')->all();

    // The tenant System Super Admin holds the new group by reconciliation, and HR Administrator does not.
    expect($held('system_super_admin'))->toContain('approval_routes.view', 'approval_routes.manage')
        ->and($held('hr_administrator'))->not->toContain('approval_routes.view')
        ->and($held('hr_administrator'))->not->toContain('approval_routes.manage');

    // HR cannot hand it out either: the delegation boundary refuses the role it would need.
    lc_call($this, $w['hrT'], 'POST', '/api/v1/access/roles', ['name' => 'Route Owner', 'permissions' => ['approval_routes.manage']])
        ->assertForbidden();

    // The System Super Admin delegates it like any other assignable permission.
    $created = lc_call($this, $w['saT'], 'POST', '/api/v1/access/roles', [
        'name' => 'Route Owner', 'permissions' => ['approval_routes.view', 'approval_routes.manage'],
    ])->assertCreated();
    $roleId = (int) ($created->json('data.id') ?? $created->json('id'));

    DB::table('user_roles')->insert(['company_id' => $w['c']->id, 'user_id' => $w['hr2']->id, 'role_id' => $roleId, 'created_at' => now()]);
    PermissionResolver::flush();

    expect(PermissionResolver::has($w['hr2']->fresh(), 'approval_routes.manage'))->toBeTrue();

    // And the delegated permission is real: the holder configures the route.
    rt_route($this, $w['hr2T'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => true],
    ])->assertOk();
});

function rt_member(Company $c, Project $project, Employee $employee): void
{
    DB::table('project_assignments')->insert([
        'uuid' => (string) Str::uuid(), 'company_id' => $c->id, 'project_id' => $project->id,
        'employee_id' => $employee->id, 'role_class' => 'member',
        'project_role_id' => DB::table('project_roles')->where('company_id', $c->id)->where('functional_class', 'member')->value('id'),
        'scope_type' => 'project', 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => null,
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** The world every permission-routing test below needs: a manager chain, an approver, and one staffed project. */
function rt_permission_world($test): array
{
    $w = $test->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr2']);
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);

    rt_route($test, $w['saT'], 'permission', [
        ['source' => 'direct_manager', 'conditions' => ['requester_not_department_manager']],
        ['source' => 'project_manager', 'conditions' => ['has_project', 'requester_not_department_manager']],
    ])->assertOk();

    return [$w, $project];
}

test('a permission names its project so the project manager approves after the direct manager', function () {
    [$w, $project] = rt_permission_world($this);

    $id = rt_permission($this, ['project_id' => $project->id])->assertCreated()->json('data.id');
    $flow = PermissionRequest::findOrFail($id)->workflow;

    expect($flow->steps)->toHaveCount(2)
        ->and($flow->steps[0]->role_type)->toBe('direct_manager')
        ->and($flow->steps[0]->approver_employee_id)->toBe($w['eHr']->id)
        ->and($flow->steps[1]->role_type)->toBe('project_manager')
        ->and($flow->steps[1]->approver_employee_id)->toBe($w['eHr2']->id)
        ->and(PermissionRequest::findOrFail($id)->project_id)->toBe($project->id);
});

test('a project-assigned employee cannot drop the project approval by omitting the project', function () {
    [$w, $project] = rt_permission_world($this);

    rt_permission($this)->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');
    expect(PermissionRequest::where('employee_id', $w['eEmp']->id)->count())->toBe(0);
});

test('a permission cannot name a project the requester is not assigned to', function () {
    [$w, $project] = rt_permission_world($this);
    $foreign = rt_project($w['c'], $w['eHr2']);

    rt_permission($this, ['project_id' => $foreign->id])->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'project_not_assigned');
});

test('an employee without a project assignment keeps the direct manager approval only', function () {
    $w = $this->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    rt_project($w['c'], $w['eHr2']);
    rt_route($this, $w['saT'], 'permission', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'project_manager', 'conditions' => ['has_project']],
    ])->assertOk();

    $id = rt_permission($this)->assertCreated()->json('data.id');
    $flow = PermissionRequest::findOrFail($id)->workflow;

    expect($flow->steps)->toHaveCount(1)->and($flow->steps[0]->role_type)->toBe('direct_manager');
});

test('the routing preview offers the selectable projects and reports the project requirement', function () {
    [$w, $project] = rt_permission_world($this);

    $without = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=permission&date='.$this->date);
    $without->assertOk();
    expect(collect($without->json('projects'))->pluck('id')->all())->toBe([$project->id])
        ->and($without->json('project_required'))->toBeTrue();

    $with = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=permission&date='.$this->date.'&project_id='.$project->id);
    $with->assertOk();
    expect($with->json('project_required'))->toBeFalse()
        ->and(collect($with->json('steps'))->pluck('source')->all())->toBe(['direct_manager', 'project_manager']);
});

test('a designated approver is found by search past the first page of the directory', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $extra = Employee::factory()->count(310)->create(['company_id' => $w['c']->id, 'employment_status' => 'active']);
    app(TenantContext::class)->clear();

    $index = lc_call($this, $w['saT'], 'GET', '/api/v1/approval-routes');
    $index->assertOk();
    $listed = collect($index->json('employees'))->pluck('id')->all();
    $target = $extra->first(fn (Employee $e) => ! in_array($e->id, $listed, true));
    expect($target)->not->toBeNull();

    $found = lc_call($this, $w['saT'], 'GET', '/api/v1/approval-routes/employees?q='.urlencode((string) $target->employee_number));
    $found->assertOk();
    expect(collect($found->json('employees'))->pluck('id')->all())->toContain($target->id);

    lc_call($this, $w['empT'], 'GET', '/api/v1/approval-routes/employees')->assertForbidden();
});

// ───────────── Phase 4.1 owner UAT remediation ─────────────

function rt_manager_world($test): array
{
    $w = $test->world;
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $w['eHr']);
    rt_assign($w['c'], $own, $w['eEmp']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr2']);

    return $w;
}

test('administrative routing keeps real project assignments and asks for no project approval', function () {
    $w = rt_manager_world($this);
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ], ['classification' => 'administrative'])->assertOk()->assertJsonPath('route.classification', 'administrative');

    $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=leave&date='.$this->date);
    $preview->assertOk();
    expect($preview->json('project_required'))->toBeFalse()->and($preview->json('classification'))->toBe('administrative');

    $flow = LeaveRequest::findOrFail(rt_leave($this)->assertCreated()->json('data.id'))->workflow;
    expect($flow->steps)->toHaveCount(2)->and($flow->steps[1]->role_type)->toBe('direct_manager');
});

test('project based routing cannot be bypassed through the API or by naming a project the employee is not on', function () {
    $w = rt_manager_world($this);
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);
    $other = rt_project($w['c'], $w['eHr2']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'project_manager', 'conditions' => ['has_project']],
    ], ['classification' => 'project_based'])->assertOk();

    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');
    rt_leave($this, ['project_id' => $other->id])->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'project_not_assigned');
    $flow = LeaveRequest::findOrFail(rt_leave($this, ['project_id' => $project->id])->assertCreated()->json('data.id'))->workflow;
    expect($flow->steps->pluck('role_type')->all())->toBe(['substitute', 'direct_manager', 'project_manager']);
});

test('a stored project based route with no project step is refused at submission, not silently skipped', function () {
    $w = rt_manager_world($this);
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);

    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();
    // Saving refuses this combination; a row written around the service must still never skip the approval.
    DB::table('approval_routes')->where('company_id', $w['c']->id)->update(['routing_classification' => 'project_based']);

    rt_leave($this, ['project_id' => $project->id])->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'project_approval_required');
});

test('a department override wins over the tenant default and other departments keep the default', function () {
    $w = rt_manager_world($this);
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);

    app(TenantContext::class)->set($w['c']);
    $home = DB::table('departments')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'Home', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(TenantContext::class)->clear();
    $w['eEmp']->update(['department_id' => $home]);

    $w['eHr']->update(['department_id' => $home]);

    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'administrative'])->assertOk();
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'project_manager', 'conditions' => ['has_project']],
    ], ['classification' => 'project_based', 'department_id' => $home])->assertOk();

    expect(ApprovalRoute::withoutGlobalScopes()->where('company_id', $w['c']->id)->where('request_type', 'leave')->count())->toBe(2);

    $own = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=leave&date='.$this->date);
    expect($own->json('classification'))->toBe('project_based')->and($own->json('project_required'))->toBeTrue();
    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');

    // Another department, same tenant, falls back to the tenant default.
    app(TenantContext::class)->set($w['c']);
    $dept = DB::table('departments')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'Other', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(TenantContext::class)->clear();
    $w['eEmp']->update(['department_id' => $dept]);
    $default = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=leave&date='.$this->date);
    expect($default->json('classification'))->toBe('administrative')->and($default->json('project_required'))->toBeFalse();
});

test('a department of another tenant cannot carry a route', function () {
    $w = $this->world;
    $foreign = Company::factory()->create();
    app(TenantContext::class)->set($foreign);
    $dept = DB::table('departments')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $foreign->id, 'name' => 'Foreign', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(TenantContext::class)->clear();

    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['department_id' => $dept])->assertUnprocessable();
});

test('a designated approver without the approval permission is reported as missing a permission, not as unavailable', function () {
    $w = $this->world;
    [$mu, $muT] = lc_user($w['c'], 'employee', ['email' => 'mgr@a.test']);
    $eMgr = lc_emp($w['c'], ['user_id' => $mu->id, 'email' => 'w.mgr@a.test']);
    $ceo = rt_position($w['c'], 'CEO');
    $manager = rt_position($w['c'], 'MGR', $ceo);
    $own = rt_position($w['c'], 'EMP', $manager);
    rt_assign($w['c'], $manager, $eMgr);
    rt_assign($w['c'], $own, $w['eEmp']);
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']], ['source' => 'designated_approver', 'conditions' => ['always'], 'employee_id' => $eMgr->id]])->assertOk();

    $without = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=leave&date='.$this->date);
    expect($without->json('steps.2.issue'))->toBe('approver_missing_permission')->and($without->json('steps.2.status'))->toBe('unresolved');

    // The ready-made approver role is the supported fix, and it carries exactly one permission.
    $role = app(RbacService::class)->ensureSystemRoles($w['c'], 'request_approver');
    expect(DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all())->toBe(['requests.approve_assigned']);
    DB::table('user_roles')->insert(['company_id' => $w['c']->id, 'user_id' => $mu->id, 'role_id' => $role->id, 'created_at' => now()]);
    PermissionResolver::flush();

    $with = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=leave&date='.$this->date);
    expect($with->json('steps.2.issue'))->toBeNull()->and($with->json('steps.2.status'))->not->toBe('unresolved');
    expect(PermissionResolver::has($mu, 'requests.view'))->toBeFalse()->and(PermissionResolver::has($mu, 'requests.reroute'))->toBeFalse();
    expect(AccountGuard::protectedRoleKeys($mu))->not->toContain('request_approver');
});

test('an inactive approver stays unavailable, which is a different problem from a missing permission', function () {
    $w = rt_manager_world($this);
    $w['eHr']->update(['employment_status' => 'terminated']);
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]])->assertOk();

    $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=leave&date='.$this->date);
    expect($preview->json('steps.1.issue'))->toBe('approver_unavailable');
});

test('the HR Administrator definition opens the request queues without routing configuration or exceptional powers', function () {
    $w = $this->world;
    $role = app(RbacService::class)->ensureSystemRoles($w['c']);
    $codes = DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all();

    expect($codes)->toContain('requests.view', 'requests.resolve', 'requests.approve_assigned', 'leave_types.manage')
        ->and($codes)->toContain('requests.correct', 'requests.correct_leave_retrospective')
        ->and($codes)->not->toContain('approval_routes.manage', 'approval_routes.view', 'requests.reroute', 'requests.intervene', 'requests.submit_on_behalf');
});

test('reconciliation adds the approver role and the HR requests set, leaves custom roles and tenants alone', function () {
    $w = $this->world;
    $other = Company::factory()->create();
    $hr = app(RbacService::class)->ensureSystemRoles($w['c']);
    DB::table('role_permissions')->where('role_id', $hr->id)->whereIn('permission', ['requests.view', 'requests.resolve'])->delete();
    $custom = lc_role($w['c'], ['requests.view'], null, 'Restricted');
    $before = DB::table('role_permissions')->where('role_id', $custom)->pluck('permission')->all();

    $dry = app(RoleReconciler::class)->reconcile($w['c'], true);
    expect(DB::table('roles')->where('company_id', $w['c']->id)->where('key', 'request_approver')->exists())->toBeFalse();
    $dryHr = collect($dry['roles'])->firstWhere('role', 'hr_administrator');
    expect($dryHr['add'])->toContain('requests.view', 'requests.resolve');

    app(RoleReconciler::class)->reconcile($w['c'], false);
    expect(DB::table('role_permissions')->where('role_id', $hr->id)->pluck('permission')->all())->toContain('requests.view', 'requests.resolve')
        ->and(DB::table('roles')->where('company_id', $w['c']->id)->where('key', 'request_approver')->exists())->toBeTrue()
        ->and(DB::table('role_permissions')->where('role_id', $custom)->pluck('permission')->all())->toBe($before)
        ->and(DB::table('roles')->where('company_id', $other->id)->where('key', 'request_approver')->exists())->toBeFalse();

    // Idempotent.
    $again = app(RoleReconciler::class)->reconcile($w['c'], false);
    expect(collect($again['roles'])->where('changed', true)->where('role', 'hr_administrator')->count())->toBe(0);
});

test('an administrator without an employee record sees an empty Approval Center, not an error', function () {
    $w = $this->world;
    $none = lc_call($this, $w['saT'], 'GET', '/api/v1/approvals?scope=pending');
    $none->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
});

test('an ordinary employee chosen as substitute can act without any approval permission', function () {
    $w = rt_manager_world($this);
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'substitute', 'conditions' => ['always'], 'allow_alternative' => false],
        ['source' => 'direct_manager', 'conditions' => ['always']],
    ])->assertOk();
    expect(PermissionResolver::has($w['hr2'], 'requests.approve_assigned'))->toBeTrue();
    // Take the permission away: the substitute must still be listed and able to act.
    DB::table('user_roles')->where('user_id', $w['hr2']->id)->delete();
    PermissionResolver::flush();
    expect(PermissionResolver::has($w['hr2'], 'requests.approve_assigned'))->toBeFalse();

    $id = rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id])->assertCreated()->json('data.id');
    $flow = LeaveRequest::findOrFail($id)->workflow;
    $inbox = lc_call($this, $w['hr2T'], 'GET', '/api/v1/approvals?scope=pending');
    expect(collect($inbox->json('data'))->count())->toBe(1)
        ->and($inbox->json('data.0.actions.can_decide'))->toBeTrue();
    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $flow->steps[0]->id])->assertOk();
    // The same person is not allowed to act on a manager step.
    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $flow->steps[1]->id])->assertForbidden();
});

test('leave types are managed through RBAC, and only the manage permission can create one', function () {
    $w = $this->world;
    $payload = ['name' => 'Annual', 'code' => 'ANNUAL'];
    lc_call($this, $w['empT'], 'POST', '/api/v1/leave-types', $payload)->assertForbidden();
    // A legacy Owner/Admin role no longer opens the catalogue; the permission does.
    [$legacy, $legacyT] = lc_user($w['c'], 'admin', ['email' => 'legacy@a.test']);
    lc_call($this, $legacyT, 'POST', '/api/v1/leave-types', $payload)->assertForbidden();

    lc_call($this, $w['hrT'], 'POST', '/api/v1/leave-types', $payload)->assertCreated();
    $id = LeaveType::withoutGlobalScopes()->where('company_id', $w['c']->id)->where('code', 'ANNUAL')->value('id');
    lc_call($this, $w['hrT'], 'PUT', "/api/v1/leave-types/$id", ['is_active' => false])->assertOk();

    expect(count(lc_call($this, $w['empT'], 'GET', '/api/v1/leave-types')->json('data')))->toBe(0)
        ->and(count(lc_call($this, $w['hrT'], 'GET', '/api/v1/leave-types?all=1')->json('data')))->toBe(1)
        ->and(count(lc_call($this, $w['empT'], 'GET', '/api/v1/leave-types?all=1')->json('data')))->toBe(0);

    $foreign = Company::factory()->create();
    app(TenantContext::class)->set($foreign);
    $theirs = LeaveType::create(['code' => 'THEIRS', 'name' => 'Theirs']);
    app(TenantContext::class)->clear();
    lc_call($this, $w['hrT'], 'PUT', "/api/v1/leave-types/{$theirs->id}", ['name' => 'x'])->assertNotFound();
});

test('leave and permission refusals carry stable codes', function () {
    $w = rt_manager_world($this);
    rt_permission($this, ['type' => 'compensatory'])->assertUnprocessable()->assertJsonPath('codes.duration_hours.0', 'compensatory_balance_insufficient');
    rt_permission($this, ['type' => 'normal', 'duration_hours' => 0.5])->assertUnprocessable()->assertJsonPath('codes.duration_hours.0', 'permission_min_normal');
    $weekend = now()->next('Friday')->toDateString();
    rt_leave($this, ['start_date' => $weekend, 'end_date' => $weekend])->assertUnprocessable()->assertJsonPath('codes.start_date.0', 'zero_working_days');
});

test('a route cannot say the opposite of its classification', function () {
    $w = $this->world;
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'project_based'])
        ->assertUnprocessable()->assertJsonPath('codes.steps.0', 'project_step_required');
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'project_manager', 'conditions' => ['has_project']],
    ], ['classification' => 'administrative'])->assertUnprocessable()->assertJsonPath('codes.steps.0', 'administrative_has_project_step');
});

test('leave and permission routes always keep the direct manager, so Project Manager Only is not a leave mode', function () {
    $w = $this->world;
    foreach (['leave', 'permission'] as $type) {
        rt_route($this, $w['saT'], $type, [['source' => 'project_manager', 'conditions' => ['has_project']]], ['classification' => 'project_based'])
            ->assertUnprocessable()->assertJsonPath('codes.steps.0', 'direct_manager_required');
        rt_route($this, $w['saT'], $type, [
            ['source' => 'project_manager', 'conditions' => ['has_project']],
            ['source' => 'direct_manager', 'conditions' => ['no_project']],
        ])->assertUnprocessable()->assertJsonPath('codes.steps.0', 'direct_manager_required');
    }
    expect(ApprovalRoutingMode::canonicalSteps('project_manager_only', 'leave'))->toBeNull()
        ->and(ApprovalRoutingMode::canonicalSteps('project_manager_only', 'permission'))->toBeNull()
        ->and(ApprovalRoutingMode::canonicalSteps('project_manager_only', 'overtime'))->not->toBeNull();
});

test('a route that never stored a classification is project based, never inferred administrative', function () {
    $w = rt_manager_world($this);
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]])->assertOk();
    DB::table('approval_routes')->where('company_id', $w['c']->id)->update(['routing_classification' => null]);

    $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=leave&date='.$this->date);
    expect($preview->json('classification'))->toBe('project_based')->and($preview->json('project_required'))->toBeTrue();
    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');
    rt_leave($this, ['project_id' => $project->id])->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'project_approval_required');
});

test('with no configured route a project assigned employee still has to name the project', function () {
    $w = rt_manager_world($this);
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);
    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');
});

test('the database keeps one tenant default and one override per department, inside one tenant', function () {
    $w = $this->world;
    $other = Company::factory()->create();
    $mk = fn (int $cid, string $n) => DB::table('departments')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $cid, 'name' => $n, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $d1 = $mk($w['c']->id, 'D1');
    $d2 = $mk($w['c']->id, 'D2');
    $foreign = $mk($other->id, 'F1');
    $row = fn (int $cid, ?int $dept, string $type = 'leave') => ['uuid' => (string) Str::uuid(), 'company_id' => $cid, 'request_type' => $type, 'department_id' => $dept, 'source' => 'manual', 'reminders_enabled' => true, 'reminder_after_hours' => 24, 'reminder_repeat_hours' => 24, 'created_at' => now(), 'updated_at' => now()];
    $insert = fn (array $r) => DB::table('approval_routes')->insert($r);
    $fails = function (array $r) use ($insert) {
        try {
            DB::transaction(fn () => $insert($r));
        } catch (QueryException) {
            return true;
        }

        return false;
    };

    $insert($row($w['c']->id, null));
    expect($fails($row($w['c']->id, null)))->toBeTrue('a second tenant default for the same type');
    $insert($row($w['c']->id, null, 'permission'));
    $insert($row($other->id, null));
    $insert($row($w['c']->id, $d1));
    expect($fails($row($w['c']->id, $d1)))->toBeTrue('a second override for the same department');
    $insert($row($w['c']->id, $d2));
    expect($fails($row($w['c']->id, $foreign)))->toBeTrue('a department of another tenant');
    expect($fails($row($w['c']->id, null) + ['routing_classification' => 'bogus']))->toBeTrue();
    $other2 = $row($w['c']->id, $d1, 'permission') + ['routing_classification' => 'bogus'];
    if (DB::getDriverName() === 'pgsql') {
        expect($fails($other2))->toBeTrue('the classification check constraint');
    }
});

test('a direct manager acts on the assigned task without any role, and only on that task', function () {
    $w = rt_manager_world($this);
    // Remove every role from the manager: authority comes from the persisted step alone.
    DB::table('user_roles')->where('user_id', $w['hr']->id)->delete();
    PermissionResolver::flush();
    expect(PermissionResolver::has($w['hr'], 'requests.approve_assigned'))->toBeFalse();
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'administrative'])->assertOk();
    $id = rt_leave($this, ['substitute_employee_id' => $w['eHr']->id])->assertCreated()->json('data.id');
    $step = LeaveRequest::findOrFail($id)->workflow->steps[0];

    // Unrelated employee, the requester, unauthenticated and another tenant's admin cannot act.
    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $step->id])->assertForbidden();
    lc_call($this, $w['empT'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $step->id])->assertForbidden();
    expect(in_array(lc_call($this, null, 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $step->id])->status(), [401, 403], true))->toBeTrue();
    $other = Company::factory()->create();
    [, $otherT] = lc_user($other, 'sysadmin', ['email' => 'other-admin@b.test']);
    lc_call($this, $otherT, 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $step->id])->assertStatus(404);

    $inbox = lc_call($this, $w['hrT'], 'GET', '/api/v1/approvals?scope=pending');
    expect($inbox->json('data.0.actions.can_decide'))->toBeTrue()
        ->and($inbox->json('data.0.actions.can_reassign'))->toBeFalse()
        ->and($inbox->json('data.0.actions.can_intervene'))->toBeFalse();
    // Not tenant wide: no access to a request the manager is not assigned to, no reroute, no on-behalf submission.
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$id/reassign", ['step_id' => $step->id, 'approver_employee_id' => $w['eHr2']->id])->assertForbidden();
    lc_call($this, $w['hrT'], 'POST', '/api/v1/leave-requests', ['employee_id' => $w['eEmp']->id, 'leave_type_id' => LeaveRequest::findOrFail($id)->leave_type_id, 'start_date' => $this->date, 'end_date' => $this->date, 'reason' => 'x'])->assertForbidden();
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $step->id])->assertOk();
});

test('a manager cannot approve their own request, an inactive account cannot act, and later steps wait their turn', function () {
    $w = rt_manager_world($this);
    DB::table('user_roles')->where('user_id', $w['hr']->id)->delete();
    PermissionResolver::flush();
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'executive_position', 'conditions' => ['always'], 'position_id' => rt_position($w['c'], 'EXEC2')->id],
    ], ['classification' => 'administrative']);
    $id = rt_leave($this)->assertCreated()->json('data.id');
    $flow = LeaveRequest::findOrFail($id)->workflow;
    // Sequential: the second step is not actionable before the first.
    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $flow->steps[1]->id])->assertForbidden();
    // An inactive manager account cannot act on the assigned task.
    DB::table('users')->where('id', $w['hr']->id)->update(['is_active' => false]);
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $flow->steps[0]->id])->assertStatus(403);
    DB::table('users')->where('id', $w['hr']->id)->update(['is_active' => true]);
    // A manager's own request never reaches the manager: self approval stays prevented.
    $own = lc_call($this, $w['hrT'], 'POST', '/api/v1/leave-requests', ['leave_type_id' => LeaveRequest::findOrFail($id)->leave_type_id, 'start_date' => $this->date, 'end_date' => $this->date, 'reason' => 'own']);
    if ($own->status() === 201) {
        $ownFlow = LeaveRequest::findOrFail($own->json('data.id'))->workflow;
        lc_call($this, $w['hrT'], 'POST', '/api/v1/leave-requests/'.$own->json('data.id').'/approve', ['step_id' => $ownFlow->steps[0]->id])->assertForbidden();
    }
});

test('the HR exceptional capabilities are available only through an explicit custom role grant', function () {
    $w = rt_manager_world($this);
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'administrative'])->assertOk();
    $id = rt_leave($this, ['substitute_employee_id' => $w['eHr']->id])->assertCreated()->json('data.id');
    $step = LeaveRequest::findOrFail($id)->workflow->steps[0];
    [$alt] = lc_user($w['c']);
    $altEmployee = lc_emp($w['c'], ['user_id' => $alt->id]);
    lc_role($w['c'], ['requests.approve_assigned'], $alt);
    $reroute = ['step_id' => $step->id, 'approver_employee_id' => $altEmployee->id];

    // The default HR administrator role (hr2 holds only the approval permission here) cannot use any of them.
    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/reassign", $reroute)->assertForbidden();
    lc_call($this, $alt->createToken('unauthorized-cancel')->plainTextToken, 'POST', "/api/v1/leave-requests/$id/cancel")->assertForbidden();
    // An administrator grants them explicitly through a custom role, and the same calls then work.
    $custom = lc_role($w['c'], ['requests.view', 'requests.reroute', 'requests.correct', 'requests.intervene', 'requests.submit_on_behalf'], $w['hr2'], 'HR exceptional');
    expect(PermissionResolver::has($w['hr2'], 'requests.reroute'))->toBeTrue();
    lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/reassign", $reroute)->assertOk();
    lc_call($this, $w['hr2T'], 'POST', '/api/v1/leave-requests', ['employee_id' => $w['eEmp']->id, 'leave_type_id' => LeaveRequest::findOrFail($id)->leave_type_id, 'start_date' => $this->date, 'end_date' => $this->date, 'reason' => 'on behalf'])->assertCreated();
});

test('review leave submission cannot omit or forge project membership', function () {
    [$w, $project] = rt_permission_world($this);
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'project_manager', 'conditions' => ['has_project']],
    ])->assertOk();
    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');
    $other = rt_project($w['c'], $w['eHr2']);
    rt_leave($this, ['project_id' => $other->id])->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'project_not_assigned');
});

test('review project deputy covers an unavailable main manager', function () {
    [$w, $project] = rt_permission_world($this);
    app(TenantContext::class)->set($w['c']);
    $row = ProjectAssignment::where('project_id', $project->id)->where('role_class', 'main_manager')->firstOrFail();
    $copy = $row->replicate(['uuid']);
    $copy->employee_id = $w['eSa']->id;
    $copy->role_class = 'deputy_manager';
    $copy->project_role_id = DB::table('project_roles')->where('company_id', $w['c']->id)->where('functional_class', 'deputy_manager')->value('id');
    $copy->save();
    $w['hr2']->update(['is_active' => false]);
    $id = rt_permission($this, ['project_id' => $project->id])->assertCreated()->json('data.id');
    expect(PermissionRequest::findOrFail($id)->workflow->steps[1]->approver_employee_id)->toBe($w['eSa']->id);
});

test('review project membership uses the requested date and tenant local default', function () {
    [$w, $project] = rt_permission_world($this);
    app(TenantContext::class)->set($w['c']);
    $w['c']->forceFill(['timezone' => 'Africa/Cairo'])->save();
    $row = ProjectAssignment::where('project_id', $project->id)->where('employee_id', $w['eEmp']->id)->firstOrFail();
    $row->starts_on = '2031-01-02';
    $row->ends_on = '2031-01-03';
    $row->save();
    $routing = app(ProjectRouting::class);
    expect($routing->issueFor($w['eEmp'], $project->id, '2031-01-01'))->toBe('project_not_assigned')
        ->and($routing->issueFor($w['eEmp'], $project->id, '2031-01-02'))->toBeNull()
        ->and($routing->issueFor($w['eEmp'], $project->id, '2031-01-04'))->toBe('project_not_assigned');
    $this->travelTo(Carbon::parse('2031-01-01 23:00:00', 'UTC'));
    expect($routing->issueFor($w['eEmp'], $project->id))->toBeNull();
});

test('F1 a generic approval permission alone never authorizes a requester-selected managerial alternative', function () {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $managerPosition = OrgPosition::where('code', 'MGR')->firstOrFail();
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => true],
    ])->assertOk();
    // hr2 holds requests.approve_assigned but has no relationship to the manager position: refused.
    rt_leave($this, ['alternative_approvers' => [['step_order' => 2, 'employee_id' => $w['eHr2']->id]]])
        ->assertStatus(422)->assertJsonPath('codes.alternative_approvers.0', 'alternative_ineligible');
    // No permission and no relationship: refused.
    rt_leave($this, ['alternative_approvers' => [['step_order' => 2, 'employee_id' => $w['eNone']->id]]])->assertStatus(422);
    // The mandatory substitute step never accepts an alternative.
    rt_leave($this, ['alternative_approvers' => [['step_order' => 1, 'employee_id' => $w['eHr2']->id]]])->assertStatus(422);
    // The same ineligible nominee forged onto the same step twice is still refused.
    rt_leave($this, ['alternative_approvers' => [
        ['step_order' => 2, 'employee_id' => $w['eHr2']->id], ['step_order' => 2, 'employee_id' => $w['eHr2']->id],
    ]])->assertStatus(422);
    // An explicit assignment on the manager position (deputy) makes the same person valid.
    rt_assign($w['c'], $managerPosition, $w['eHr2'], 'deputy', false);
    rt_leave($this, ['alternative_approvers' => [['step_order' => 2, 'employee_id' => $w['eHr2']->id]]])->assertCreated();
});

test('F2 a leave route without the mandatory substitute is refused on save and on submission', function () {
    $w = rt_manager_world($this);
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['__no_sub' => true])
        ->assertStatus(422)->assertJsonPath('codes.steps.0', 'route_substitute_required');
    // A route stored before the rule (bypassing the save API) is refused at submission, not silently skipped.
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]])->assertOk();
    $route = ApprovalRoute::where('request_type', 'leave')->firstOrFail();
    DB::table('approval_route_steps')->where('approval_route_id', $route->id)->where('source', 'substitute')->delete();
    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.route.0', 'route_substitute_required');
});

test('F3 a stored route without the direct manager is refused at submission and an unconfigured tenant gets the default route', function () {
    $w = rt_manager_world($this);
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]])->assertOk();
    $route = ApprovalRoute::where('request_type', 'leave')->firstOrFail();
    DB::table('approval_route_steps')->where('approval_route_id', $route->id)->where('source', 'direct_manager')->delete();
    DB::table('approval_route_steps')->where('approval_route_id', $route->id)->insert([
        'uuid' => (string) Str::uuid(), 'approval_route_id' => $route->id, 'company_id' => $w['c']->id, 'step_order' => 5, 'source' => 'designated_approver',
        'conditions' => json_encode(['always']), 'employee_id' => $w['eHr2']->id, 'allow_alternative' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.route.0', 'route_direct_manager_required');

    // No saved route: the approved default (substitute, direct manager, project manager when mandatory) applies.
    $route->delete();
    $project = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $project, $w['eEmp']);
    rt_leave($this)->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');
    $flow = LeaveRequest::findOrFail(rt_leave($this, ['project_id' => $project->id])->assertCreated()->json('data.id'))->workflow;
    expect($flow->steps->pluck('role_type')->all())->toBe(['substitute', 'direct_manager', 'project_manager']);
});

test('F4 a department head is routed past the non-head steps and the preview agrees with submission', function (string $type, bool $hasProject) {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $ceoPosition = OrgPosition::where('code', 'CEO')->firstOrFail();
    rt_assign($w['c'], $ceoPosition, $w['eSa']);
    $w['eEmp']->update(['is_hod' => true]);
    $project = $hasProject ? rt_project($w['c'], $w['eHr2']) : null;
    if ($project) {
        rt_member($w['c'], $project, $w['eEmp']);
    }
    rt_route($this, $w['saT'], $type, [
        ['source' => 'direct_manager', 'conditions' => ['requester_not_department_manager']],
        ['source' => 'project_manager', 'conditions' => ['has_project', 'requester_not_department_manager']],
        ['source' => 'executive_position', 'position_id' => $ceoPosition->id, 'conditions' => ['requester_is_department_manager']],
    ], ['classification' => 'project_based'])->assertOk();
    foreach (array_unique([null, $project?->id], SORT_REGULAR) as $projectId) {
        $input = ['project_id' => $projectId, 'substitute_employee_id' => $w['eHr2']->id];
        $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?'.http_build_query($input + ['request_type' => $type, 'date' => $this->date]))->assertOk()->json();
        $response = $type === 'leave' ? rt_leave($this, $input) : rt_permission($this, ['project_id' => $projectId]);
        $model = $type === 'leave' ? LeaveRequest::class : PermissionRequest::class;
        $flow = $model::findOrFail($response->assertCreated()->json('data.id'))->workflow;
        $expected = $type === 'leave' ? ['substitute', 'executive_position'] : ['executive_position'];
        expect($flow->steps->pluck('role_type')->all())->toBe($expected)
            ->and(collect($preview['steps'])->pluck('source')->all())->toBe($expected)
            ->and(collect($preview['steps'])->pluck('approver_employee_id')->all())->toBe($flow->steps->pluck('approver_employee_id')->all())
            ->and($preview['project_required'])->toBeFalse()
            ->and($preview['issues'])->toBe([]);
    }
})->with(['leave', 'permission'])->with([false, true]);

test('F7 a disabled manager account is unavailable and only authorized resolution repairs the persisted step', function (string $type) {
    $w = rt_manager_world($this);
    $w['hr']->update(['is_active' => false]);
    rt_route($this, $w['saT'], $type, [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'administrative'])->assertOk();
    $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type='.$type.'&date='.$this->date);
    $index = $type === 'leave' ? 1 : 0;
    expect($preview->json("steps.$index.issue"))->toBe('approver_unavailable')->and($preview->json("steps.$index.status"))->toBe('unresolved');
    $response = $type === 'leave' ? rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id]) : rt_permission($this);
    $id = $response->assertCreated()->json('data.id');
    $model = $type === 'leave' ? LeaveRequest::class : PermissionRequest::class;
    $flow = $model::findOrFail($id)->workflow;
    $url = '/api/v1/'.($type === 'leave' ? 'leave-requests' : 'permission-requests')."/$id";
    if ($type === 'leave') {
        lc_call($this, $w['hr2T'], 'POST', "$url/approve", ['step_id' => $flow->steps[0]->id])->assertOk();
    }
    $step = $flow->steps[$index];
    expect($step->approver_employee_id)->toBe($w['eHr']->id)->and($step->status)->toBe('pending');
    lc_call($this, $w['saT'], 'GET', $url)->assertOk()->assertJsonPath('meta.approval_requires_resolution', true);
    lc_call($this, $w['hrT'], 'POST', "$url/approve", ['step_id' => $step->id])->assertForbidden();
    $repair = ['step_id' => $step->id, 'approver_employee_id' => $w['eSa']->id];
    app(TenantContext::class)->set($w['c']);
    rt_assign($w['c'], OrgPosition::where('code', 'MGR')->firstOrFail(), $w['eSa'], 'deputy', false);
    expect(PermissionResolver::has($w['emp'], 'requests.resolve'))->toBeFalse()
        ->and(PermissionResolver::has($w['hr2'], 'requests.resolve'))->toBeTrue();
    lc_call($this, $w['empT'], 'POST', "$url/reassign", $repair)->assertForbidden();
    lc_call($this, $w['hr2T'], 'POST', "$url/reassign", $repair)->assertOk();
    lc_call($this, $w['saT'], 'GET', $url)->assertOk()->assertJsonPath('meta.approval_requires_resolution', false);
    expect($step->fresh()->approver_employee_id)->toBe($w['eSa']->id);
})->with(['leave', 'permission']);

test('a department head default retains an unresolved executive destination rather than ordinary project approval', function (string $type, bool $hasProject) {
    $w = rt_manager_world($this);
    $w['eEmp']->update(['is_hod' => true]);
    if ($hasProject) {
        $project = rt_project($w['c'], $w['eHr2']);
        rt_member($w['c'], $project, $w['eEmp']);
    }
    $input = ['request_type' => $type, 'date' => $this->date, 'substitute_employee_id' => $w['eHr2']->id];
    $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?'.http_build_query($input))->assertOk()->json();
    $response = $type === 'leave' ? rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id]) : rt_permission($this);
    $model = $type === 'leave' ? LeaveRequest::class : PermissionRequest::class;
    $request = $model::findOrFail($response->assertCreated()->json('data.id'));
    $flow = $request->workflow;
    $expected = $type === 'leave' ? ['substitute', 'executive_position'] : ['executive_position'];
    expect($flow->steps->pluck('role_type')->all())->toBe($expected)
        ->and(collect($preview['steps'])->pluck('source')->all())->toBe($expected)
        ->and(collect($preview['steps'])->pluck('approver_employee_id')->all())->toBe($flow->steps->pluck('approver_employee_id')->all())
        ->and($preview['configured'])->toBeFalse()
        ->and($preview['project_required'])->toBeFalse()
        ->and(collect($preview['steps'])->last()['issue'])->toBe('missing_executive_position')
        ->and($flow->steps->last()->approver_employee_id)->toBeNull();
    if ($type === 'leave') {
        lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$request->id/approve", ['step_id' => $flow->steps[0]->id])->assertOk();
    }
    expect($request->fresh()->status)->toBe('pending')
        ->and($flow->steps->last()->fresh()->status)->toBe('pending')
        ->and(ApprovalRoute::withoutGlobalScopes()->where('company_id', $w['c']->id)->count())->toBe(0);
    $url = '/api/v1/'.($type === 'leave' ? 'leave-requests' : 'permission-requests')."/$request->id";
    $executive = $flow->steps->last();
    app(TenantContext::class)->set($w['c']);
    rt_assign($w['c'], OrgPosition::where('code', 'CEO')->firstOrFail(), $w['eSa'], 'primary', false);
    lc_call($this, $w['hr2T'], 'POST', "$url/reassign", ['step_id' => $executive->id, 'approver_employee_id' => $w['eSa']->id])->assertOk();
    expect($executive->fresh()->role_type)->toBe('executive_position');
    lc_call($this, $w['saT'], 'POST', "$url/approve", ['step_id' => $executive->id])->assertOk();
    expect($request->fresh()->status)->toBe('approved');
})->with(['leave', 'permission'])->with([false, true]);

test('a department head conditional waiver cannot leave a substitute-only or empty approval route', function (string $type, bool $hasProject) {
    $w = rt_manager_world($this);
    $w['eEmp']->update(['is_hod' => true]);
    if ($hasProject) {
        $project = rt_project($w['c'], $w['eHr2']);
        rt_member($w['c'], $project, $w['eEmp']);
    }
    rt_route($this, $w['saT'], $type, [
        ['source' => 'direct_manager', 'conditions' => ['requester_not_department_manager']],
    ], ['classification' => 'administrative'])->assertOk();
    $before = DB::table('approval_route_steps')->orderBy('id')->get()->toJson();
    $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type='.$type.'&date='.$this->date)->assertOk()->json();
    expect($preview['issues'])->toContain('route_executive_required');
    $response = $type === 'leave' ? rt_leave($this) : rt_permission($this);
    $response->assertUnprocessable()->assertJsonPath('codes.route.0', 'route_executive_required');
    expect(ApprovalWorkflow::withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('approval_route_steps')->orderBy('id')->get()->toJson())->toBe($before);
})->with(['leave', 'permission'])->with([false, true]);

test('a department head executive destination cannot disappear through conditions self approval or deduplication', function (string $removal) {
    $w = rt_manager_world($this);
    $w['eEmp']->update(['is_hod' => true]);
    app(TenantContext::class)->set($w['c']);
    $position = OrgPosition::where('code', 'CEO')->firstOrFail();
    rt_assign($w['c'], $position, $removal === 'self' ? $w['eEmp'] : $w['eHr2'], 'primary', false);
    rt_route($this, $w['saT'], 'leave', [
        ['source' => 'direct_manager', 'conditions' => ['requester_not_department_manager']],
        ['source' => 'executive_position', 'position_id' => $position->id, 'conditions' => [$removal === 'condition' ? 'has_project' : 'always']],
    ], ['classification' => 'administrative'])->assertOk();
    rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id])->assertUnprocessable()->assertJsonPath('codes.route.0', 'route_executive_required');
})->with(['condition', 'self', 'duplicate']);

test('supplementary reminders use the route of the request department, not just the request type', function () {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $home = DB::table('departments')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'Home', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(TenantContext::class)->clear();
    $w['eEmp']->update(['department_id' => $home]);
    $w['eHr']->update(['department_id' => $home]);

    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['reminder_after_hours' => 1, 'reminder_repeat_hours' => 24])->assertOk();
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['department_id' => $home, 'reminder_after_hours' => 100, 'reminder_repeat_hours' => 24])->assertOk();

    rt_leave($this, ['substitute_employee_id' => $w['eHr']->id])->assertCreated();
    $this->travel(2)->hours();
    $this->artisan('approvals:send-reminders')->assertSuccessful();
    // The tenant default would remind after 1 hour; the department override (100 hours) applies to this employee.
    expect(Notification::where('type', 'approval_reminder')->count())->toBe(0);
    $this->travel(100)->hours();
    $this->artisan('approvals:send-reminders')->assertSuccessful();
    expect(Notification::where('type', 'approval_reminder')->count())->toBe(1);
});

test('supplementary rolling back the department migration is refused while overrides exist', function () {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $home = DB::table('departments')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'Home', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(TenantContext::class)->clear();
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['department_id' => $home])->assertOk();

    $migration = require base_path('database/migrations/2026_12_14_100000_add_department_scope_and_classification_to_approval_routes.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'department route override');
    expect(ApprovalRoute::withoutGlobalScopes()->whereNotNull('department_id')->count())->toBe(1);
});

test('UAT411 HR and tenant super users retrospectively cancel approved permissions once with a reason and original history', function (string $actor, bool $past) {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $date = $past ? now()->subMonth()->toDateString() : $this->date;
    $day = Carbon::parse($date);
    $balance = PermissionMonthlyBalance::create(['employee_id' => $w['eEmp']->id, 'year' => $day->year, 'month' => $day->month, 'normal_used_hours' => 2]);
    $request = PermissionRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'date' => $date, 'type' => 'normal', 'duration_hours' => 1,
        'balance_postings' => [['model' => PermissionMonthlyBalance::class, 'id' => $balance->id, 'leave_type_id' => null, 'year' => $day->year, 'month' => $day->month, 'changes' => ['normal_used_hours' => 100]]]]);
    $flow = ApprovalWorkflow::create(['company_id' => $w['c']->id, 'submitted_by_user_id' => $w['emp']->id, 'approvable_type' => PermissionRequest::class, 'approvable_id' => $request->id, 'status' => 'approved', 'current_step_order' => 2, 'total_steps' => 1]);
    $step = $flow->steps()->create(['company_id' => $w['c']->id, 'step_order' => 1, 'role_type' => 'direct_manager', 'approver_employee_id' => $w['eHr2']->id, 'actioned_by_user_id' => $w['hr2']->id, 'status' => 'approved', 'actioned_at' => now()]);
    $history = $step->fresh()->getAttributes();
    $url = "/api/v1/permission-requests/$request->id/cancel";
    lc_call($this, $w['empT'], 'POST', $url, ['reason' => 'Employee attempts approved cancellation'])->assertForbidden();
    lc_call($this, $w[$actor], 'POST', $url)->assertUnprocessable()->assertJsonPath('codes.reason.0', 'cancellation_reason_required');
    lc_call($this, $w[$actor], 'POST', $url, ['reason' => 'Permission was not taken; verified attendance record'])->assertOk();
    lc_call($this, $w[$actor], 'POST', $url, ['reason' => 'Retry same correction'])->assertConflict();
    expect((float) $balance->fresh()->normal_used_hours)->toBe(1.0)
        ->and($step->fresh()->getAttributes())->toBe($history)
        ->and($flow->fresh()->status)->toBe('cancelled');
    expect(AuditLog::where('action', 'workflow.request.retrospectively_corrected')->count())->toBe($past ? 1 : 0);
    expect(Notification::where('type', 'request_cancelled')->pluck('user_id')->sort()->values()->all())->toBe(collect([$w['emp']->id, $w['hr2']->id])->sort()->values()->all());
    $notification = lc_call($this, $w['empT'], 'GET', '/api/v1/notifications')->assertOk()->json('data.0');
    expect($notification['target'])->toContain('/my-requests?', 'request_type=permission', 'request_id='.$request->id);
})->with(['hrT', 'saT'])->with([false, true]);

test('UAT411 employees withdraw pending only and HR and tenant super users can correct approved leave', function (string $actor, bool $past) {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => 'SPECIAL-UAT', 'name' => 'Special']);
    $date = $past ? now()->subDay()->toDateString() : $this->date;
    $request = LeaveRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id, 'start_date' => $date, 'end_date' => $date, 'balance_postings' => []]);
    $url = "/api/v1/leave-requests/$request->id";
    lc_call($this, $w['empT'], 'GET', $url)->assertJsonPath('data.actions.can_cancel', false);
    lc_call($this, $w['empT'], 'POST', "$url/cancel", ['reason' => 'Not permitted'])->assertForbidden();
    if ($past) {
        lc_call($this, $w['hrT'], 'GET', $url)->assertJsonPath('data.actions.can_cancel', true);
        lc_call($this, $w['hrT'], 'POST', "$url/cancel")->assertUnprocessable()->assertJsonPath('codes.reason.0', 'cancellation_reason_required');
    }
    lc_call($this, $w[$actor], 'POST', "$url/cancel", ['reason' => 'Authorized leave correction'])->assertOk();
    app(TenantContext::class)->set($w['c']);
    $pending = PermissionRequest::factory()->create(['company_id' => $w['c']->id, 'employee_id' => $w['eEmp']->id, 'type' => 'deduction', 'balance_postings' => []]);
    lc_call($this, $w['empT'], 'POST', "/api/v1/permission-requests/$pending->id/cancel")->assertOk();
})->with(['hrT', 'saT'])->with([false, true]);

test('UAT411 cancellation permissions are active tenant scoped and do not confuse platform administrators', function () {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $request = PermissionRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'type' => 'deduction', 'balance_postings' => []]);
    [, $foreign] = lc_user(Company::factory()->create(), 'sysadmin');
    [, $platform] = lc_user($w['c'], 'super');
    lc_call($this, $foreign, 'POST', "/api/v1/permission-requests/$request->id/cancel", ['reason' => 'Foreign attempt'])->assertNotFound();
    lc_call($this, $platform, 'POST', "/api/v1/permission-requests/$request->id/cancel", ['reason' => 'Platform is not tenant super user'])->assertForbidden();
    $w['hr']->update(['is_active' => false]);
    lc_call($this, $w['hrT'], 'POST', "/api/v1/permission-requests/$request->id/cancel", ['reason' => 'Disabled actor'])->assertForbidden();
    expect($request->fresh()->status)->toBe('approved');
});

test('UAT411 administrative resolution is step specific and works without an administrator employee profile', function () {
    $w = rt_manager_world($this);
    $w['hr']->update(['is_active' => false]);
    rt_route($this, $w['saT'], 'permission', [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'administrative'])->assertOk();
    $id = rt_permission($this)->assertCreated()->json('data.id');
    $step = PermissionRequest::findOrFail($id)->workflow->steps->first();
    $w['eSa']->delete();
    app(TenantContext::class)->set($w['c']);
    $position = OrgPosition::where('code', 'MGR')->firstOrFail();
    rt_assign($w['c'], $position, $w['eHr2'], 'deputy', false);
    [$generic] = lc_user($w['c']);
    $genericEmployee = lc_emp($w['c'], ['user_id' => $generic->id]);
    lc_role($w['c'], ['requests.approve_assigned'], $generic);
    $candidates = lc_call($this, $w['saT'], 'GET', "/api/v1/approver-candidates?step_id=$step->id")->assertOk()->json('approvers');
    expect(array_column($candidates, 'id'))->toContain($w['eHr2']->id)->not->toContain($genericEmployee->id);
    lc_call($this, $w['empT'], 'GET', "/api/v1/approver-candidates?step_id=$step->id")->assertForbidden();
    lc_call($this, $w['saT'], 'POST', "/api/v1/permission-requests/$id/reassign", ['step_id' => $step->id, 'approver_employee_id' => $genericEmployee->id])->assertUnprocessable();
    lc_call($this, $w['saT'], 'POST', "/api/v1/permission-requests/$id/reassign", ['step_id' => $step->id, 'approver_employee_id' => $w['eHr2']->id, 'reason' => 'Authorized deputy covers the manager'])->assertOk();
    expect($step->fresh()->approver_employee_id)->toBe($w['eHr2']->id);
    lc_call($this, $w['hr2T'], 'GET', "/api/v1/permission-requests/$id")->assertJsonPath('data.workflow.can_reassign', false);
});

test('UAT411 cross department substitution requires explicit tenant RBAC authorization and grants no managerial authority', function () {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $department = Department::create(['name' => 'Other department', 'is_active' => true]);
    $w['eHr2']->update(['department_id' => $department->id]);
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'administrative'])->assertOk();
    rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id])->assertUnprocessable()->assertJsonPath('codes.substitute_employee_id.0', 'substitute_department_ineligible');
    lc_role($w['c'], ['requests.substitute_cross_department'], $w['hr2']);
    $people = lc_call($this, $w['empT'], 'GET', '/api/v1/approver-candidates?date='.$this->date)->assertOk()->json('colleagues');
    expect(array_column($people, 'id'))->toContain($w['eHr2']->id);
    $id = rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id])->assertCreated()->json('data.id');
    expect(LeaveRequest::findOrFail($id)->workflow->steps->pluck('role_type')->all())->toBe(['substitute', 'direct_manager']);
    rt_leave($this, ['substitute_employee_id' => $w['eHr2']->id, 'alternative_approvers' => [['step_order' => 2, 'employee_id' => $w['eHr2']->id]]])->assertUnprocessable();
});

test('UAT411 future leave absence has effective dates acting coverage and cancellation restores availability without rewriting workflows', function () {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => 'SPECIAL-UAT', 'name' => 'Special']);
    $absence = LeaveRequest::factory()->approved()->create(['employee_id' => $w['eHr']->id, 'leave_type_id' => $type->id, 'start_date' => $this->date, 'end_date' => $this->date, 'balance_postings' => []]);
    expect($w['eHr']->isAbsentOn(now()->toDateString()))->toBeFalse()->and($w['eHr']->isAbsentOn($this->date))->toBeTrue();
    rt_route($this, $w['saT'], 'permission', [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'administrative'])->assertOk();
    $id = rt_permission($this)->assertCreated()->json('data.id');
    $step = PermissionRequest::findOrFail($id)->workflow->steps->first();
    expect($step->approver_employee_id)->toBe($w['eHr']->id)->and($step->status)->toBe('pending');
    app(TenantContext::class)->set($w['c']);
    rt_assign($w['c'], OrgPosition::where('code', 'MGR')->firstOrFail(), $w['eHr2'], 'deputy', false);
    lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=permission&date='.$this->date)->assertJsonPath('steps.0.approver_employee_id', $w['eHr2']->id);
    lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$absence->id/cancel", ['reason' => 'Future absence withdrawn by HR'])->assertOk();
    lc_call($this, $w['empT'], 'GET', '/api/v1/routing-preview?request_type=permission&date='.$this->date)->assertJsonPath('steps.0.approver_employee_id', $w['eHr']->id);
    expect($step->fresh()->approver_employee_id)->toBe($w['eHr']->id)->and($step->fresh()->status)->toBe('pending');
});

test('UAT411 explicitly classified numeric leave codes retain canonical accounting without renaming records', function () {
    $w = rt_manager_world($this);
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => '2', 'name' => 'Legacy annual']);
    expect($type->accountingCode())->toBe('2');
    lc_call($this, $w['empT'], 'PUT', "/api/v1/leave-types/$type->id", ['accounting_category' => 'ANNUAL'])->assertForbidden();
    lc_call($this, $w['saT'], 'PUT', "/api/v1/leave-types/$type->id", ['accounting_category' => 'ANNUAL'])->assertOk()->assertJsonPath('data.code', '2');
    app(TenantContext::class)->set($w['c']);
    $balance = LeaveAllocation::create(['company_id' => $w['c']->id, 'employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id, 'year' => (int) substr($this->date, 0, 4), 'allocated_days' => 10]);
    rt_route($this, $w['saT'], 'leave', [['source' => 'direct_manager', 'conditions' => ['always']]], ['classification' => 'administrative'])->assertOk();
    $id = rt_leave($this, ['leave_type_id' => $type->id])->assertCreated()->json('data.id');
    foreach (LeaveRequest::findOrFail($id)->workflow->steps as $step) {
        lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    expect((float) $balance->fresh()->used_days)->toBe(1.0);
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$id/cancel", ['reason' => 'Future annual leave not taken'])->assertOk();
    expect((float) $balance->fresh()->used_days)->toBe(0.0)->and($type->fresh()->code)->toBe('2');
    foreach (['1' => 'CASUAL', '3' => 'SICK'] as $code => $category) {
        app(TenantContext::class)->set($w['c']);
        $legacy = LeaveType::create(['company_id' => $w['c']->id, 'code' => (string) $code, 'name' => $category, 'accounting_category' => $category]);
        expect($legacy->accountingCode())->toBe($category);
    }
});

test('UAT411 two projects remain eligible for leave and permission while inactive future and deleted projects are excluded', function (string $type) {
    $w = rt_manager_world($this);
    $first = rt_project($w['c'], $w['eHr2']);
    $second = rt_project($w['c'], $w['eHr2']);
    rt_member($w['c'], $first, $w['eEmp']);
    rt_member($w['c'], $second, $w['eEmp']);
    rt_route($this, $w['saT'], $type, [
        ['source' => 'direct_manager', 'conditions' => ['always']],
        ['source' => 'project_manager', 'conditions' => ['has_project']],
    ], ['classification' => 'project_based'])->assertOk();
    $preview = lc_call($this, $w['empT'], 'GET', "/api/v1/routing-preview?request_type=$type&date=".$this->date)->assertOk()->json();
    expect(array_column($preview['projects'], 'id'))->toContain($first->id, $second->id)->and($preview['project_approval_mandatory'])->toBeTrue();
    ($type === 'leave' ? rt_leave($this) : rt_permission($this))->assertUnprocessable()->assertJsonPath('codes.project_id.0', 'missing_project');
    ($type === 'leave' ? rt_leave($this, ['project_id' => $first->id]) : rt_permission($this, ['project_id' => $first->id]))->assertCreated();
    $second->update(['is_active' => false]);
    ($type === 'leave' ? rt_leave($this, ['project_id' => $second->id]) : rt_permission($this, ['project_id' => $second->id]))->assertUnprocessable()->assertJsonValidationErrors('project_id');
    $second->update(['is_active' => true, 'status' => 'on_hold']);
    expect(app(ProjectRouting::class)->eligibleProjects($w['eEmp'], $this->date))->toHaveCount(1);
    $second->update(['status' => 'active']);
    DB::table('project_assignments')->where('project_id', $second->id)->where('employee_id', $w['eEmp']->id)->update(['starts_on' => Carbon::parse($this->date)->addDay()->toDateString()]);
    expect(app(ProjectRouting::class)->eligibleProjects($w['eEmp'], $this->date))->toHaveCount(1);
    DB::table('project_assignments')->where('project_id', $second->id)->where('employee_id', $w['eEmp']->id)->update(['starts_on' => now()->subMonth()->toDateString()]);
    $second->delete();
    expect(app(ProjectRouting::class)->eligibleProjects($w['eEmp'], $this->date))->toHaveCount(1);
})->with(['leave', 'permission']);

test('UAT411 classified numeric leave types use the unchanged canonical day calculations', function (string $code, string $category) {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $numeric = LeaveType::create(['code' => $code, 'name' => 'Numeric '.$category, 'accounting_category' => $category]);
    $canonical = LeaveType::create(['code' => $category, 'name' => $category]);
    $calculator = app(LeaveDayCalculator::class);
    $start = Carbon::parse($this->date);
    $end = $start->copy()->addDays(8);
    expect($calculator->calculateDeductedDays($numeric, $start, $end, $w['c']))
        ->toBe($calculator->calculateDeductedDays($canonical, $start, $end, $w['c']))
        ->and($numeric->fresh()->code)->toBe($code);
})->with([['2', 'ANNUAL'], ['1', 'CASUAL'], ['3', 'SICK']]);

test('UAT411 permission time order rejects reversed equal and malformed times before creating a workflow', function () {
    rt_manager_world($this);
    foreach (['09:00', '10:00:00', 'invalid'] as $end) {
        rt_permission($this, ['end_time' => $end])->assertUnprocessable()->assertJsonValidationErrors('end_time');
    }
    rt_permission($this, ['date' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('date');
    expect(PermissionRequest::withoutGlobalScopes()->count())->toBe(0)
        ->and(ApprovalWorkflow::withoutGlobalScopes()->count())->toBe(0);
    rt_permission($this, ['start_time' => '10:00', 'end_time' => '11:00:00'])->assertCreated();
});
