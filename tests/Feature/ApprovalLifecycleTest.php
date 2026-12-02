<?php

use App\Models\AuditLog;
use App\Models\CasualLeaveTracker;
use App\Models\Company;
use App\Models\CompensatoryBalance;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OrgPosition;
use App\Models\OrgPositionAssignment;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\SickLeaveTracker;
use App\Services\Audit\AuditLogger;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->world = lc_world();
    $this->date = now()->next('Monday')->toDateString();
});

function lifecyclePermission($test, array $extra = [], ?string $token = null)
{
    return lc_call($test, $token ?? $test->world['empT'], 'POST', '/api/v1/permission-requests', $extra + [
        'date' => $test->date, 'start_time' => '10:00', 'end_time' => '11:00:00', 'type' => 'deduction', 'duration_hours' => 1,
    ]);
}

// Phase 4.1 governance: an unconfigured tenant no longer falls back to the hardcoded legacy chain, so tests that need a
// two step permission workflow save an explicit, compliant route first (direct manager, then a designated approver).
function lifecycleRoute($test, bool $vacantSecond = false): void
{
    $w = $test->world;
    app(TenantContext::class)->set($w['c']);
    $mk = fn (string $code, $parent = null) => OrgPosition::create(['code' => $code, 'title' => $code, 'kind' => 'position', 'status' => 'active', 'parent_id' => $parent?->id]);
    $top = $mk('LC-TOP');
    $mgr = $mk('LC-MGR', $top);
    $own = $mk('LC-EMP', $mgr);
    foreach ([[$mgr, $w['eHr']], [$own, $w['eEmp']]] as [$position, $employee]) {
        OrgPositionAssignment::create(['position_id' => $position->id, 'employee_id' => $employee->id, 'type' => 'primary', 'starts_on' => now()->subYear()->toDateString(), 'status' => 'active', 'is_primary_placement' => true]);
    }
    app(TenantContext::class)->clear();
    lc_call($test, $w['saT'], 'PUT', '/api/v1/approval-routes/permission', [
        'confirm' => true, 'reminders_enabled' => true, 'reminder_after_hours' => 24, 'reminder_repeat_hours' => 24,
        'steps' => [
            ['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => false],
            $vacantSecond
                ? ['source' => 'executive_position', 'conditions' => ['always'], 'position_id' => $top->id]
                : ['source' => 'designated_approver', 'conditions' => ['always'], 'employee_id' => $w['eSa']->id],
        ],
    ])->assertOk();
}

test('cancelling an approved normal permission restores the posted usage', function () {
    $w = $this->world;
    $id = lifecyclePermission($this, ['type' => 'normal'])->assertCreated()->json('data.id');
    $request = PermissionRequest::findOrFail($id);
    $url = "/api/v1/permission-requests/$id";
    $flow = $request->workflow;
    foreach ($flow->steps as $step) {
        lc_call($this, $w['saT'], 'POST', "$url/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    $balance = PermissionMonthlyBalance::where('employee_id', $w['eEmp']->id)->sole();
    expect((float) $balance->normal_used_hours)->toBe(1.0);
    lc_call($this, $w['saT'], 'POST', "$url/cancel", ['reason' => 'Documented owner UAT correction'])->assertOk();
    lc_call($this, $w['empT'], 'POST', "$url/cancel")->assertConflict();
    expect((float) $balance->fresh()->normal_used_hours)->toBe(0.0)
        ->and($request->fresh()->status)->toBe('cancelled');
});

test('approved leave with unverified balance consumption requires resolution', function (string $code) {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => $code, 'name' => $code]);
    $request = LeaveRequest::factory()->approved()->create([
        'employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id,
        'start_date' => $this->date, 'end_date' => $this->date,
    ]);
    lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Documented owner UAT correction'])->assertConflict();
    expect($request->fresh()->status)->toBe('approved')
        ->and(AuditLog::where('action', 'workflow.request.cancelled')->count())->toBe(0);
})->with(['ANNUAL', 'CASUAL', 'SICK']);

test('approved compensatory permission with unverified usage requires resolution', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $request = PermissionRequest::factory()->approved()->create([
        'employee_id' => $w['eEmp']->id, 'type' => 'compensatory', 'date' => $this->date,
    ]);
    lc_call($this, $w['saT'], 'POST', "/api/v1/permission-requests/$request->id/cancel", ['reason' => 'Documented owner UAT correction'])->assertConflict();
    expect($request->fresh()->status)->toBe('approved');
});

test('sequential decisions bind the current step and preserve history after cancellation', function () {
    $w = $this->world;
    $w['eEmp']->update(['manager_id' => $w['eHr']->id]);
    $w['c']->forceFill(['ceo_employee_id' => $w['eSa']->id])->save();
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    lifecycleRoute($this);
    $id = lifecyclePermission($this)->assertCreated()->json('data.id');
    $request = PermissionRequest::findOrFail($id);
    $url = "/api/v1/permission-requests/$id";
    [$first, $last] = $request->workflow->steps;
    lc_call($this, $w['saT'], 'POST', "$url/approve", ['step_id' => $last->id])->assertForbidden();
    lc_call($this, $w['empT'], 'POST', "$url/approve")->assertForbidden();
    lc_call($this, $w['hrT'], 'POST', "$url/approve", ['step_id' => $first->id])->assertOk();
    expect($request->fresh()->status)->toBe('pending')->and($first->fresh()->actioned_by_user_id)->toBe($w['hr']->id);
    lc_call($this, $w['hrT'], 'POST', "$url/approve", ['step_id' => $first->id])->assertForbidden();
    lc_call($this, $w['saT'], 'POST', "$url/approve", ['step_id' => $last->id])->assertOk();
    lc_call($this, $w['saT'], 'POST', "$url/reject", ['exceptional' => true, 'step_id' => $last->id])->assertConflict();
    lc_call($this, $w['saT'], 'POST', "$url/cancel", ['reason' => 'Documented owner UAT correction'])->assertOk();
    lc_call($this, $w['empT'], 'POST', "$url/cancel")->assertConflict();
    expect($request->fresh()->status)->toBe('cancelled')->and($last->fresh()->status)->toBe('approved')
        ->and($last->fresh()->actioned_by_user_id)->toBe($w['sa']->id)
        ->and(DB::table('notifications')->where('type', 'request_cancelled')->count())->toBe(3)
        ->and(AuditLog::where('action', 'workflow.step.approved')->count())->toBe(2);
});

test('required vacancies and absent approvers wait for separately authorized resolution and rerouting', function () {
    $w = $this->world;
    $w['eEmp']->update(['manager_id' => $w['eHr']->id]);
    lc_role($w['c'], ['requests.approve_assigned'], $w['hr']);
    lc_role($w['c'], ['requests.resolve'], $w['hr2']);
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => 'SPECIAL', 'name' => 'Special leave']);
    LeaveRequest::factory()->approved()->create(['employee_id' => $w['eHr']->id, 'leave_type_id' => $type->id, 'start_date' => $this->date, 'end_date' => $this->date]);
    lifecycleRoute($this, true);
    $id = lifecyclePermission($this)->assertCreated()->json('data.id');
    $url = "/api/v1/permission-requests/$id";
    $flow = PermissionRequest::findOrFail($id)->workflow;
    $first = $flow->currentStep();
    expect($first->status)->toBe('pending')->and($first->approver_employee_id)->toBe($w['eHr']->id);
    lc_call($this, $w['saT'], 'GET', $url)->assertOk()->assertJsonPath('meta.approval_requires_resolution', true);
    lc_call($this, $w['hrT'], 'POST', "$url/approve")->assertForbidden();
    $replace = ['step_id' => $first->id, 'approver_employee_id' => $w['eSa']->id];
    app(TenantContext::class)->set($w['c']);
    $managerPosition = OrgPosition::where('code', 'LC-MGR')->firstOrFail();
    OrgPositionAssignment::create(['position_id' => $managerPosition->id, 'employee_id' => $w['eSa']->id, 'type' => 'deputy', 'starts_on' => now()->subYear()->toDateString(), 'status' => 'active', 'is_primary_placement' => false]);
    lc_call($this, $w['empT'], 'POST', "$url/reassign", $replace)->assertForbidden();
    lc_call($this, $w['hr2T'], 'POST', "$url/reassign", $replace)->assertOk();
    lc_call($this, $w['saT'], 'GET', $url)->assertOk()->assertJsonPath('meta.approval_requires_resolution', false);
    $audit = AuditLog::where('action', 'workflow.step.reassigned')->sole();
    expect($audit->old_values['approver_employee_id'])->toBe($w['eHr']->id)->and($audit->new_values['approver_employee_id'])->toBe($w['eSa']->id);
    lc_call($this, $w['hr2T'], 'POST', "$url/reassign", $replace)->assertForbidden();
    lc_role($w['c'], ['requests.reroute'], $w['hr2']);
    lc_call($this, $w['hr2T'], 'POST', "$url/reassign", ['approver_employee_id' => $w['eEmp']->id] + $replace)->assertUnprocessable();
    [$alternate] = lc_user($w['c']);
    $alternateEmployee = lc_emp($w['c'], ['user_id' => $alternate->id]);
    lc_role($w['c'], ['requests.approve_assigned'], $alternate);
    app(TenantContext::class)->set($w['c']);
    OrgPositionAssignment::create(['position_id' => $managerPosition->id, 'employee_id' => $alternateEmployee->id, 'type' => 'deputy', 'starts_on' => now()->subYear()->toDateString(), 'status' => 'active', 'is_primary_placement' => false]);
    $foreign = lc_emp(Company::factory()->create());
    lc_call($this, $w['hr2T'], 'POST', "$url/reassign", ['approver_employee_id' => $foreign->id] + $replace)->assertNotFound();
    lc_call($this, $w['hr2T'], 'POST', "$url/reassign", ['approver_employee_id' => $alternateEmployee->id] + $replace)->assertOk();
    lc_call($this, $w['saT'], 'POST', "$url/approve", ['step_id' => $first->id])->assertForbidden();
    lc_call($this, $alternate->createToken('test')->plainTextToken, 'POST', "$url/approve", ['step_id' => $first->id])->assertOk();
    $step = $flow->fresh()->currentStep();
    expect($step->status)->toBe('pending')->and($step->approver_employee_id)->toBeNull();
    lc_call($this, $w['hr2T'], 'POST', "$url/reject", ['exceptional' => true, 'step_id' => $step->id])->assertForbidden();
    lc_call($this, $w['saT'], 'POST', "$url/reject", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    expect($step->fresh()->actioned_by_user_id)->toBe($w['sa']->id)->and($step->fresh()->comments)->toBeNull()
        ->and($first->fresh()->status)->toBe('approved')->and($flow->fresh()->status)->toBe('rejected');
});

test('exceptional approval is explicit, tenant bound and cannot approve ones own request', function () {
    $w = $this->world;
    lc_role($w['c'], ['requests.intervene'], $w['emp']);
    lifecycleRoute($this);
    $id = lifecyclePermission($this)->assertCreated()->json('data.id');
    $url = "/api/v1/permission-requests/$id";
    $flow = PermissionRequest::findOrFail($id)->workflow;
    $body = ['exceptional' => true, 'step_id' => $flow->currentStep()->id, 'comments' => 'Reviewed original submission'];
    lc_call($this, $w['empT'], 'POST', "$url/approve", $body)->assertForbidden();
    lc_call($this, $w['saT'], 'POST', "$url/approve", ['exceptional' => true])->assertUnprocessable();
    [$foreign, $token] = lc_user(Company::factory()->create(), 'sysadmin');
    lc_call($this, $token, 'POST', "$url/approve", $body)->assertNotFound();
    lc_call($this, $token, 'POST', "$url/cancel")->assertNotFound();
    lc_call($this, $w['saT'], 'POST', "$url/approve", $body)->assertOk();
    lc_call($this, $w['saT'], 'POST', "$url/approve", $body)->assertConflict();
    expect($flow->fresh()->current_step_order)->toBe(2)->and(AuditLog::where('action', 'workflow.step.exceptional_approved')->sole()->reason)->toBe($body['comments']);
    lc_call($this, $w['saT'], 'POST', "$url/cancel", ['reason' => 'Documented owner UAT correction'])->assertOk();
    expect($flow->fresh()->steps->pluck('status')->all())->toBe(['approved', 'cancelled']);
});

test('failed audit rolls back decision, state and notification', function () {
    $w = $this->world;
    $id = lifecyclePermission($this)->assertCreated()->json('data.id');
    $request = PermissionRequest::findOrFail($id);
    $step = $request->workflow->currentStep();
    $prior = DB::table('notifications')->count();
    $this->mock(AuditLogger::class)->shouldReceive('record')->once()->andThrow(new RuntimeException('Synthetic audit failure'));
    $this->withoutExceptionHandling();
    expect(fn () => lc_call($this, $w['saT'], 'POST', "/api/v1/permission-requests/$id/reject", ['step_id' => $step->id, 'exceptional' => true]))->toThrow(RuntimeException::class, 'Synthetic audit failure');
    expect($step->fresh()->status)->toBe('pending')->and($request->fresh()->status)->toBe('pending')
        ->and(DB::table('notifications')->count())->toBe($prior);
});

test('employees cannot cancel approved permissions after the tenant-local execution boundary', function () {
    $w = $this->world;
    $w['c']->forceFill(['timezone' => 'Africa/Cairo'])->save();
    $this->travelTo(Carbon::parse('2030-01-08 08:00:00', 'UTC'));
    $currentToken = $w['emp']->createToken('execution-boundary')->plainTextToken;
    app(TenantContext::class)->set($w['c']);
    $r = PermissionRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'date' => '2030-01-08', 'start_time' => '10:00:00']);
    lc_call($this, $currentToken, 'POST', "/api/v1/permission-requests/$r->id/cancel")->assertForbidden();
    expect($r->fresh()->status)->toBe('approved');
});

test('only an authorized on-behalf recording for a configured executive position auto approves leave', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => 'SPECIAL', 'name' => 'Special leave']);
    $position = OrgPosition::create(['code' => 'EXEC', 'title' => 'Executive']);
    OrgPositionAssignment::create(['employee_id' => $w['eEmp']->id, 'position_id' => $position->id, 'type' => 'primary', 'starts_on' => now()->subDay()->toDateString()]);
    $w['eEmp']->forceFill(['is_ceo' => true])->save();
    $data = ['leave_type_id' => $type->id, 'start_date' => $this->date, 'end_date' => $this->date, 'employee_id' => $w['eEmp']->id];
    $uri = '/api/v1/leave-requests';
    $config = "/api/v1/approval-workflows/executive-leave/$position->id";
    lc_call($this, $w['empT'], 'PUT', $config, ['enabled' => true])->assertForbidden();
    lc_call($this, $w['saT'], 'POST', $uri, $data)->assertCreated()->assertJsonPath('data.status', 'pending');
    lc_call($this, $w['saT'], 'POST', $uri, ['executive_leave_recording' => true] + $data)->assertUnprocessable();
    lc_call($this, $w['saT'], 'PUT', $config, ['enabled' => true])->assertOk();
    lc_call($this, $w['empT'], 'POST', $uri, $data)->assertCreated()->assertJsonPath('data.status', 'pending');
    lc_call($this, $w['hrT'], 'POST', $uri, $data)->assertForbidden();
    $recording = ['executive_leave_recording' => true] + $data;
    lc_call($this, $w['empT'], 'POST', $uri, $recording)->assertForbidden();
    lc_call($this, $w['saT'], 'POST', $uri, $data)->assertCreated()->assertJsonPath('data.status', 'pending');
    $id = lc_call($this, $w['saT'], 'POST', $uri, $recording)->assertCreated()->assertJsonPath('data.status', 'approved')->json('data.id');
    $r = LeaveRequest::findOrFail($id);
    expect($r->workflow->submitted_by_user_id)->toBe($w['sa']->id)->and($r->workflow->steps->sole()->actioned_by_user_id)->toBe($w['sa']->id);
    lifecyclePermission($this, ['employee_id' => $w['eEmp']->id], $w['saT'])->assertCreated()->assertJsonPath('data.status', 'pending');
    lc_call($this, $w['saT'], 'POST', "$uri/$id/cancel", ['reason' => 'Executive leave was not taken'])->assertOk();
    expect($r->fresh()->workflow->steps->sole()->status)->toBe('approved');
});

test('platform support on a new workflow requires an identified step and preserves the next decision', function () {
    lifecycleRoute($this);
    $id = lifecyclePermission($this)->assertCreated()->json('data.id');
    $workflow = PermissionRequest::findOrFail($id)->workflow;
    [$support, $token] = lc_user(Company::factory()->create(), 'super');
    $url = '/api/v1/super-admin/override-workflow';
    $body = ['workflow_id' => $workflow->id, 'decision' => 'approve', 'reason' => 'Approved tenant support request'];
    lc_call($this, $token, 'POST', $url, $body)->assertUnprocessable();
    $body['step_id'] = $workflow->currentStep()->id;
    lc_call($this, $token, 'POST', $url, $body)->assertOk();
    lc_call($this, $token, 'POST', $url, $body)->assertConflict();
    expect($workflow->fresh()->status)->toBe('pending')->and($workflow->fresh()->steps->pluck('status')->all())->toBe(['approved', 'pending']);
    $entry = AuditLog::where('action', 'super_admin.workflow_step_approved')->sole();
    expect($entry->company_id)->toBe($workflow->company_id)->and($entry->user_id)->toBe($support->id)->and($entry->reason)->toBe($body['reason']);
});

test('platform support processes legacy workflows one identified step at a time', function () {
    lifecycleRoute($this);
    $id = lifecyclePermission($this)->assertCreated()->json('data.id');
    $workflow = PermissionRequest::findOrFail($id)->workflow;
    $workflow->update(['submitted_by_user_id' => null]);
    [$support, $token] = lc_user(Company::factory()->create(), 'super');
    $url = '/api/v1/super-admin/override-workflow';
    $body = ['workflow_id' => $workflow->id, 'decision' => 'approve', 'reason' => 'Verified legacy support request'];
    lc_call($this, $token, 'POST', $url, $body)->assertUnprocessable();
    $steps = $workflow->steps;
    lc_call($this, $token, 'POST', $url, $body + ['step_id' => $steps[1]->id])->assertConflict();
    lc_call($this, $token, 'POST', $url, $body + ['step_id' => $steps[0]->id])->assertOk();
    lc_call($this, $token, 'POST', $url, $body + ['step_id' => $steps[0]->id])->assertConflict();
    expect($workflow->fresh()->submitted_by_user_id)->toBeNull()
        ->and($workflow->fresh()->steps->pluck('status')->all())->toBe(['approved', 'pending']);
    lc_call($this, $token, 'POST', $url, $body + ['step_id' => $steps[1]->id])->assertOk();
    expect($workflow->fresh()->status)->toBe('approved')
        ->and(AuditLog::where('action', 'super_admin.workflow_step_approved')->where('user_id', $support->id)->count())->toBe(2);
});

test('distinct cancellation authority on pending leave preserves every recorded approval', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => 'SPECIAL', 'name' => 'Special leave']);
    $payload = ['leave_type_id' => $type->id, 'start_date' => $this->date, 'end_date' => $this->date];
    $id = lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', $payload)->assertCreated()->json('data.id');
    $request = LeaveRequest::findOrFail($id);
    $url = "/api/v1/leave-requests/$id";
    $step = $request->workflow->currentStep();
    lc_call($this, $w['saT'], 'POST', "$url/approve", ['step_id' => $step->id, 'exceptional' => true])->assertOk();
    lc_call($this, $w['hr2T'], 'POST', "$url/approve", ['step_id' => $step->id])->assertForbidden();
    lc_role($w['c'], ['requests.correct'], $w['hr']);
    lc_call($this, $w['hrT'], 'POST', "$url/cancel", ['reason' => 'Duplicate leave entry'])->assertOk();
    expect($step->fresh()->status)->toBe('approved')->and($step->fresh()->actioned_by_user_id)->toBe($w['sa']->id)
        ->and($request->fresh()->status)->toBe('cancelled');
    $audit = AuditLog::where('action', 'workflow.request.cancelled')->sole();
    expect($audit->user_id)->toBe($w['hr']->id)->and($audit->reason)->toBe('Duplicate leave entry');
});

test('leave cancellation restores only the original postings while another request remains approved', function (string $code) {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $annual = LeaveType::create(['name' => 'Annual', 'code' => 'ANNUAL']);
    $type = $code === 'ANNUAL' ? $annual : LeaveType::create(['name' => $code, 'code' => $code, 'deducts_from_annual_balance' => $code === 'CASUAL']);
    $year = (int) substr($this->date, 0, 4);
    $base = ['employee_id' => $w['eEmp']->id, 'leave_type_id' => $annual->id, 'allocated_days' => 25, 'used_days' => 3];
    $allocation = LeaveAllocation::create($base + ['year' => $year]);
    $other = LeaveAllocation::create($base + ['year' => $year - 1]);
    if ($code === 'SICK') {
        SickLeaveTracker::create(['employee_id' => $w['eEmp']->id, 'year' => $year, 'used_sick_days' => 7]);
    }
    foreach ([0, 1] as $offset) {
        $date = Carbon::parse($this->date)->addDay($offset)->toDateString();
        $id = lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', ['leave_type_id' => $type->id, 'start_date' => $date, 'end_date' => $date])->assertCreated()->json('data.id');
        foreach (LeaveRequest::findOrFail($id)->workflow->steps as $step) {
            lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
        }
        $ids[] = $id;
    }
    $charge = $code === 'SICK' ? 0.25 : 1.0;
    expect((float) $allocation->fresh()->used_days)->toBe(3 + 2 * $charge);
    $url = "/api/v1/leave-requests/{$ids[0]}/cancel";
    lc_call($this, $w['saT'], 'POST', $url, ['reason' => 'Documented owner UAT correction'])->assertOk();
    lc_call($this, $w['empT'], 'POST', $url)->assertConflict();
    expect((float) $allocation->fresh()->used_days)->toBe(3 + $charge)
        ->and((float) $other->fresh()->used_days)->toBe(3.0)
        ->and(LeaveRequest::findOrFail($ids[1])->status)->toBe('approved');
    if ($code === 'CASUAL') {
        expect((float) CasualLeaveTracker::sole()->used_quota_days)->toBe(1.0);
    }
    if ($code === 'SICK') {
        $tracker = SickLeaveTracker::sole();
        expect((float) $tracker->used_sick_days)->toBe(8.0)->and((float) $tracker->total_penalty_deduction_days)->toBe(0.25);
    }
})->with(['ANNUAL', 'CASUAL', 'SICK']);

test('compensatory cancellation rolls back together with its audit', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $balance = CompensatoryBalance::create(['employee_id' => $w['eEmp']->id, 'total_earned_hours' => 10, 'used_as_permission_hours' => 2]);
    $id = lifecyclePermission($this, ['type' => 'compensatory'])->assertCreated()->json('data.id');
    $url = "/api/v1/permission-requests/$id";
    foreach (PermissionRequest::findOrFail($id)->workflow->steps as $step) {
        lc_call($this, $w['saT'], 'POST', "$url/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    $audit = $this->partialMock(AuditLogger::class);
    $audit->shouldReceive('record')->once()->ordered()->andThrow(new RuntimeException('Audit unavailable'));
    $audit->shouldReceive('record')->once()->ordered()->passthru();
    $this->withoutExceptionHandling();
    expect(fn () => lc_call($this, $w['saT'], 'POST', "$url/cancel", ['reason' => 'Documented owner UAT correction']))->toThrow(RuntimeException::class, 'Audit unavailable');
    expect((float) $balance->fresh()->used_as_permission_hours)->toBe(3.0)->and(PermissionRequest::findOrFail($id)->status)->toBe('approved');
    lc_call($this, $w['saT'], 'POST', "$url/cancel", ['reason' => 'Documented owner UAT correction'])->assertOk();
    expect((float) $balance->fresh()->used_as_permission_hours)->toBe(2.0);
});

test('legacy balance resolution requires independent tenant authority and evidence', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $r = PermissionRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'type' => 'normal', 'date' => $this->date]);
    $url = "/api/v1/permission-requests/$r->id/cancel";
    $data = ['reason' => 'Documented owner UAT correction', 'balance_resolution' => 'already_settled', 'evidence' => 'Verified settlement register entry 141'];
    lc_call($this, $w['empT'], 'POST', $url, $data)->assertForbidden();
    [, $foreign] = lc_user(Company::factory()->create(), 'sysadmin');
    lc_call($this, $foreign, 'POST', $url, $data)->assertNotFound();
    lc_call($this, $w['saT'], 'POST', $url, ['reason' => 'Documented owner UAT correction', 'balance_resolution' => 'already_settled'])->assertUnprocessable();
    lc_call($this, $w['saT'], 'POST', $url, $data)->assertOk();
    expect($r->fresh()->balance_postings)->toBeNull()->and(AuditLog::where('action', 'workflow.balance_reconciled')->sole()->new_values['evidence'])->toBe($data['evidence']);
});

test('tenant resolution creates only the missing legacy step and preserves decisions', function () {
    $w = $this->world;
    lifecycleRoute($this);
    $id = lifecyclePermission($this)->assertCreated()->json('data.id');
    $flow = PermissionRequest::findOrFail($id)->workflow;
    $flow->update(['submitted_by_user_id' => null]);
    $first = $flow->currentStep();
    $url = "/api/v1/permission-requests/$id";
    lc_call($this, $w['saT'], 'POST', "$url/approve", ['exceptional' => true, 'step_id' => $first->id])->assertOk();
    $flow->fresh()->currentStep()->delete();
    $repair = "/api/v1/approval-workflows/$flow->id/resolve-legacy";
    $data = ['reason' => 'Missing final review assignment'];
    lc_call($this, $w['empT'], 'POST', $repair, $data)->assertForbidden();
    lc_call($this, $w['saT'], 'POST', $repair, $data)->assertOk();
    lc_call($this, $w['saT'], 'POST', $repair, $data)->assertConflict();
    $step = $flow->fresh()->currentStep();
    expect($step->status)->toBe('pending')->and($first->fresh()->status)->toBe('approved')->and($flow->fresh()->submitted_by_user_id)->toBeNull();
    lc_call($this, $w['saT'], 'POST', "$url/reject", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
});

test('a later allocation cannot be credited for an approval that consumed nothing', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => 'SPECIAL', 'name' => 'Special']);
    $id = lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', ['leave_type_id' => $type->id, 'start_date' => $this->date, 'end_date' => $this->date])->assertCreated()->json('data.id');
    $request = LeaveRequest::findOrFail($id);
    foreach ($request->workflow->steps as $step) {
        lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    expect($request->fresh()->balance_postings)->toBe([]);
    app(TenantContext::class)->set($w['c']);
    $type->update(['deducts_from_annual_balance' => true]);
    $annual = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $balance = LeaveAllocation::create(['employee_id' => $w['eEmp']->id, 'year' => $request->start_date->year, 'leave_type_id' => $annual->id, 'used_days' => 4]);
    lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$id/cancel", ['reason' => 'Documented cancellation'])->assertOk();
    expect((float) $balance->fresh()->used_days)->toBe(4.0);
});

test('documented historical usage reverses only the verified amount in the original month', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $date = Carbon::parse($this->date);
    $r = PermissionRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'date' => $date, 'duration_hours' => 2]);
    $base = ['employee_id' => $w['eEmp']->id, 'year' => $date->year, 'normal_used_hours' => 3];
    $original = PermissionMonthlyBalance::create($base + ['month' => $date->month]);
    $other = PermissionMonthlyBalance::create($base + ['month' => $date->month % 12 + 1]);
    $url = "/api/v1/permission-requests/$r->id/cancel";
    $data = ['reason' => 'Documented owner UAT correction', 'balance_resolution' => 'verified_usage', 'evidence' => 'Original signed timesheet entry 347', 'usage' => [
        ['bucket' => 'normal', 'id' => $other->id, 'changes' => ['normal_used_hours' => 125]],
    ]];
    lc_call($this, $w['saT'], 'POST', $url, $data)->assertUnprocessable();
    $data['usage'][0]['id'] = $original->id;
    lc_call($this, $w['empT'], 'POST', $url, $data)->assertForbidden();
    lc_call($this, $w['saT'], 'POST', $url, $data)->assertOk();
    expect((float) $original->fresh()->normal_used_hours)->toBe(1.75)->and((float) $other->fresh()->normal_used_hours)->toBe(3.0)
        ->and($r->fresh()->balance_postings[0]['changes']['normal_used_hours'])->toBe(125);
});

test('sick approval preserves surviving penalty postings after out of order cancellation', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $sick = LeaveType::create(['code' => 'SICK', 'name' => 'Sick']);
    $annual = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $base = ['year' => Carbon::parse($this->date)->year, 'employee_id' => $w['eEmp']->id];
    $balance = LeaveAllocation::create($base + ['leave_type_id' => $annual->id]);
    $tracker = SickLeaveTracker::create($base + ['used_sick_days' => 6]);
    foreach ([0, 1, 2] as $offset) {
        $date = Carbon::parse($this->date)->addDays($offset)->toDateString();
        $id = lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', ['leave_type_id' => $sick->id, 'start_date' => $date, 'end_date' => $date])->assertCreated()->json('data.id');
        $urls[] = "/api/v1/leave-requests/$id";
        foreach (LeaveRequest::findOrFail($id)->workflow->steps as $step) {
            lc_call($this, $w['saT'], 'POST', "$urls[$offset]/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
        }
        if ($offset === 1) {
            lc_call($this, $w['saT'], 'POST', "$urls[0]/cancel", ['reason' => 'Documented cancellation'])->assertOk();
        }
    }
    expect((float) $balance->fresh()->used_days)->toBe(0.5);
    foreach ([1, 2] as $i) {
        lc_call($this, $w['saT'], 'POST', "$urls[$i]/cancel", ['reason' => 'Documented cancellation'])->assertOk();
    }
    expect((float) $balance->fresh()->used_days)->toBe(0.0)->and((float) $tracker->fresh()->used_sick_days)->toBe(6.0);
});

test('ending a pending request releases only its own reservation', function (string $action) {
    $w = $this->world;
    $ids = [];
    foreach ([1, 2] as $n) {
        $ids[] = lifecyclePermission($this, ['type' => 'normal'])->assertCreated()->json('data.id');
    }
    $request = PermissionRequest::findOrFail($ids[0]);
    $balance = PermissionMonthlyBalance::where('employee_id', $w['eEmp']->id)->sole();
    expect((float) $balance->normal_pending_hours)->toBe(2.0);
    $step = $request->workflow->currentStep();
    $args = $action === 'reject' ? ['exceptional' => true, 'step_id' => $step->id] : [];
    $actor = $action === 'reject' ? $w['saT'] : $w['empT'];
    lc_call($this, $actor, 'POST', "/api/v1/permission-requests/$request->id/$action", $args)->assertOk();
    expect((float) $balance->fresh()->normal_used_hours)->toBe(0.0)
        ->and((float) $balance->fresh()->normal_pending_hours)->toBe(1.0)
        ->and(PermissionRequest::findOrFail($ids[1])->status)->toBe('pending');
})->with(['cancel', 'reject']);

test('documented historical usage may state the amount and the posting maps it onto the balance', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $date = Carbon::parse($this->date);
    $r = PermissionRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'date' => $date, 'duration_hours' => 2]);
    $balance = PermissionMonthlyBalance::create([
        'employee_id' => $w['eEmp']->id, 'year' => $date->year, 'month' => $date->month, 'normal_used_hours' => 3,
    ]);

    $url = "/api/v1/permission-requests/$r->id/cancel";
    $data = ['reason' => 'Documented owner UAT correction', 'balance_resolution' => 'verified_usage', 'evidence' => 'Original signed timesheet entry 347', 'usage' => [
        ['bucket' => 'normal', 'id' => $balance->id, 'amount' => 125],
    ]];
    lc_call($this, $w['empT'], 'POST', $url, $data)->assertForbidden();
    lc_call($this, $w['saT'], 'POST', $url, $data)->assertOk();

    expect((float) $balance->fresh()->normal_used_hours)->toBe(1.75)
        ->and($r->fresh()->balance_postings[0]['changes'])->toBe(['normal_used_hours' => 125]);
});

test('the balance records a correction may charge are listed for the request', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $date = Carbon::parse($this->date);
    $r = PermissionRequest::factory()->create(['employee_id' => $w['eEmp']->id, 'date' => $date, 'duration_hours' => 2]);
    $balance = PermissionMonthlyBalance::create([
        'employee_id' => $w['eEmp']->id, 'year' => $date->year, 'month' => $date->month, 'normal_used_hours' => 1.5,
    ]);

    $url = "/api/v1/balance-reconciliation?request_type=permission&request_id=$r->id";
    $ok = lc_call($this, $w['saT'], 'GET', $url)->assertOk();
    expect($ok->json('buckets.0.bucket'))->toBe('normal')
        ->and($ok->json('buckets.0.unit'))->toBe('hours')
        ->and(collect($ok->json('buckets.0.records'))->pluck('id')->all())->toBe([$balance->id]);

    lc_call($this, $w['empT'], 'GET', $url)->assertForbidden();
});

test('review historical amount survives an empty BFF changes object', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $r = PermissionRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'type' => 'normal', 'date' => $this->date]);
    $date = Carbon::parse($this->date);
    $b = PermissionMonthlyBalance::create(['employee_id' => $w['eEmp']->id, 'year' => $date->year, 'month' => $date->month, 'normal_used_hours' => 2]);
    lc_call($this, $w['saT'], 'POST', "/api/v1/permission-requests/$r->id/cancel", [
        'reason' => 'Documented owner UAT correction', 'balance_resolution' => 'verified_usage', 'evidence' => 'Signed consumption record 341',
        'usage' => [['bucket' => 'normal', 'id' => $b->id, 'amount' => 100, 'changes' => []]],
    ])->assertOk();
    expect((float) $b->fresh()->normal_used_hours)->toBe(1.0);
});

test('F5 a historical sick amount maps only to the sick usage column and never to another bucket', function () {
    $w = $this->world;
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::create(['code' => 'SICK', 'name' => 'Sick']);
    $request = LeaveRequest::factory()->approved()->create([
        'employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id, 'start_date' => $this->date, 'end_date' => $this->date,
    ]);
    $tracker = SickLeaveTracker::create(['employee_id' => $w['eEmp']->id, 'year' => Carbon::parse($this->date)->year, 'used_sick_days' => 3]);
    lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", [
        'reason' => 'Documented owner UAT correction', 'balance_resolution' => 'verified_usage', 'evidence' => 'Signed sick leave consumption record',
        'usage' => [['bucket' => 'sick', 'id' => $tracker->id, 'amount' => 100, 'changes' => []]],
    ])->assertOk();
    expect((float) $tracker->fresh()->used_sick_days)->toBe(2.0);
});
