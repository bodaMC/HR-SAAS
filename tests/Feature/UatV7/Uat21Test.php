<?php

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OrgPosition;
use App\Models\OrgPositionAssignment;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

function u21_position($c, string $code, $parent = null): OrgPosition
{
    app(TenantContext::class)->set($c);
    $p = OrgPosition::create(['code' => $code, 'title' => $code, 'kind' => 'position', 'status' => 'active', 'parent_id' => $parent?->id]);
    app(TenantContext::class)->clear();

    return $p;
}

function u21_assign($c, OrgPosition $position, $employee): void
{
    app(TenantContext::class)->set($c);
    OrgPositionAssignment::create([
        'position_id' => $position->id, 'employee_id' => $employee->id, 'type' => 'primary',
        'starts_on' => now()->subYear()->toDateString(), 'status' => 'active', 'is_primary_placement' => true,
    ]);
    app(TenantContext::class)->clear();
}

/** UAT-21: the same employee holding two consecutive steps must be able to decide both. */
function u21_world(string $domain): array
{
    $w = lc_world($domain);
    $top = u21_position($w['c'], 'U21-TOP');
    $mgr = u21_position($w['c'], 'U21-MGR', $top);
    $own = u21_position($w['c'], 'U21-EMP', $mgr);
    u21_assign($w['c'], $mgr, $w['eHr2']);
    u21_assign($w['c'], $own, $w['eEmp']);
    $w['date'] = now()->next('Monday')->toDateString();

    return $w;
}

function u21_route($test, array $w): void
{
    $route = lc_call($test, $w['saT'], 'PUT', '/api/v1/approval-routes/leave', [
        'confirm' => true, 'reminders_enabled' => true, 'reminder_after_hours' => 24, 'reminder_repeat_hours' => 24,
        'steps' => [
            ['source' => 'substitute', 'conditions' => ['always'], 'allow_alternative' => false],
            ['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => false],
        ],
    ]);
    expect($route->status())->toBe(200);
}

function u21_request($test, array $w): int
{
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::firstOrCreate(['code' => 'SPECIAL'], ['name' => 'Special leave', 'is_active' => true]);
    app(TenantContext::class)->clear();
    $created = lc_call($test, $w['empT'], 'POST', '/api/v1/leave-requests', [
        'substitute_employee_id' => $w['eNone']->id, 'leave_type_id' => $type->id,
        'start_date' => $w['date'], 'end_date' => $w['date'], 'reason' => 'UAT-21 synthetic',
    ]);
    expect($created->status())->toBe(201);

    return $created->json('data.id');
}

test('UAT-21: an approver holding two consecutive steps can complete both when each decision names its step', function () {
    $w = u21_world('u21a.test');
    u21_route($this, $w);
    $id = u21_request($this, $w);
    $flow = LeaveRequest::findOrFail($id)->workflow;
    $steps = $flow->steps()->orderBy('step_order')->get();

    $re = lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$id/reassign", [
        'step_id' => $steps[0]->id, 'approver_employee_id' => $w['eHr2']->id, 'reason' => 'UAT-21 approver replacement',
    ]);
    expect($re->status())->toBe(200);

    // The manager now holds step 1 and step 2. First decision, exactly as the Approval Center sends it.
    $a1 = lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $steps[0]->id, 'comments' => null]);
    expect($a1->status())->toBe(200);

    // Second decision: the deadlock case. Naming the current step must succeed.
    $current = $flow->fresh()->currentStep();
    expect($current->id)->toBe($steps[1]->id);
    $a2 = lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $current->id, 'comments' => null]);
    expect($a2->status())->toBe(200);
    expect(LeaveRequest::findOrFail($id)->status)->toBe('approved');
});

test('UAT-21: the two refusals now carry a stable code the UI can explain', function () {
    $w = u21_world('u21b.test');
    u21_route($this, $w);
    $id = u21_request($this, $w);
    $flow = LeaveRequest::findOrFail($id)->workflow;
    $steps = $flow->steps()->orderBy('step_order')->get();
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$id/reassign", [
        'step_id' => $steps[0]->id, 'approver_employee_id' => $w['eHr2']->id, 'reason' => 'UAT-21 approver replacement',
    ]);
    expect(lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $steps[0]->id])->status())->toBe(200);

    // Step-less decision after the caller has already decided: previously a bare 409 the UI rendered as
    // "The request changed. Reload and try again." It now names the reason.
    $bare = lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['comments' => null]);
    expect($bare->status())->toBe(409);
    expect($bare->json('code'))->toBe('step_selection_required');

    // A decision naming a step that has already moved on is a different refusal.
    $stale = lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/$id/approve", ['step_id' => $steps[0]->id, 'comments' => null]);
    expect($stale->status())->toBe(409);
    expect($stale->json('code'))->toBe('step_not_current');
});
