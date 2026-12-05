<?php

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OrgPosition;
use App\Models\OrgPositionAssignment;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

function u22_position($c, string $code, $parent = null): OrgPosition
{
    app(TenantContext::class)->set($c);
    $p = OrgPosition::create(['code' => $code, 'title' => $code, 'kind' => 'position', 'status' => 'active', 'parent_id' => $parent?->id]);
    app(TenantContext::class)->clear();

    return $p;
}

function u22_assign($c, OrgPosition $position, Employee $employee): void
{
    app(TenantContext::class)->set($c);
    OrgPositionAssignment::create(['position_id' => $position->id, 'employee_id' => $employee->id, 'type' => 'primary',
        'starts_on' => now()->subYear()->toDateString(), 'status' => 'active', 'is_primary_placement' => true]);
    app(TenantContext::class)->clear();
}

/** A plain manager account (no HR permission) above the requesting employee, plus an HR account for the substitute step. */
function u22_world(string $domain): array
{
    $w = lc_world($domain);
    [$mgrUser, $mgrT] = lc_user($w['c'], 'employee', ['email' => "mgr@$domain"]);
    $eMgr = lc_emp($w['c'], ['user_id' => $mgrUser->id, 'email' => "w.mgr@$domain"]);
    $top = u22_position($w['c'], 'U22-TOP');
    $mgr = u22_position($w['c'], 'U22-MGR', $top);
    $own = u22_position($w['c'], 'U22-EMP', $mgr);
    u22_assign($w['c'], $mgr, $eMgr);
    u22_assign($w['c'], $own, $w['eEmp']);
    $w['mgrT'] = $mgrT;
    $w['eMgr'] = $eMgr;
    $w['date'] = now()->next('Monday')->toDateString();
    app(TenantContext::class)->set($w['c']);
    $w['type'] = LeaveType::firstOrCreate(['code' => 'SPECIAL'], ['name' => 'Special leave', 'is_active' => true]);
    app(TenantContext::class)->clear();

    return $w;
}

function u22_request($test, array $w, string $evidence = 'MED-CERT-REF-9917'): LeaveRequest
{
    $route = lc_call($test, $w['saT'], 'PUT', '/api/v1/approval-routes/leave', [
        'confirm' => true, 'reminders_enabled' => true, 'reminder_after_hours' => 24, 'reminder_repeat_hours' => 24,
        'steps' => [
            ['source' => 'substitute', 'conditions' => ['always'], 'allow_alternative' => false],
            ['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => false],
        ],
    ]);
    expect($route->status())->toBe(200);

    $created = lc_call($test, $w['empT'], 'POST', '/api/v1/leave-requests', [
        'substitute_employee_id' => $w['eNone']->id, 'leave_type_id' => $w['type']->id,
        'start_date' => $w['date'], 'end_date' => $w['date'], 'reason' => 'UAT-22 synthetic',
    ]);
    expect($created->status())->toBe(201);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    // The synthetic world has no effective policy that would require evidence, so it is set directly to isolate the
    // exposure question exactly as the V7 reproduction did.
    $request->forceFill(['evidence_reference' => $evidence])->save();

    return $request->fresh();
}

test('UAT-22: the direct manager never receives the private evidence reference', function () {
    $w = u22_world('u22a.test');
    $request = u22_request($this, $w);
    $steps = $request->workflow->steps()->orderBy('step_order')->get();

    // Step 1 is the substitute step; hand it to the HR account so the plain manager holds step 2.
    $re = lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/{$request->id}/reassign", [
        'step_id' => $steps[0]->id, 'approver_employee_id' => $w['eHr2']->id, 'reason' => 'UAT-22 approver replacement',
    ]);
    expect($re->status())->toBe(200);
    expect(lc_call($this, $w['hr2T'], 'POST', "/api/v1/leave-requests/{$request->id}/approve", ['step_id' => $steps[0]->id])->status())->toBe(200);

    $inbox = lc_call($this, $w['mgrT'], 'GET', '/api/v1/approvals?scope=pending');
    expect($inbox->status())->toBe(200);
    $item = collect($inbox->json('data'))->first(fn ($row) => ($row['request']['id'] ?? null) === $request->id);
    expect($item)->not->toBeNull();
    expect($item['request']['evidence_reference'])->toBeNull();
    expect($item['request']['has_evidence'])->toBeTrue();

    // The manager's own view of the request is gated the same way.
    $mgr = lc_call($this, $w['mgrT'], 'GET', "/api/v1/leave-requests/{$request->id}");
    expect($mgr->status())->toBe(200);
    expect($mgr->json('data.evidence_reference'))->toBeNull();
    expect($mgr->json('data.has_evidence'))->toBeTrue();

    // The employee's own record still carries it.
    $own = lc_call($this, $w['empT'], 'GET', "/api/v1/leave-requests/{$request->id}");
    expect($own->status())->toBe(200);
    expect($own->json('data.evidence_reference'))->toBe('MED-CERT-REF-9917');

    // HR, who holds the personal-data permission, still sees it.
    $hr = lc_call($this, $w['hrT'], 'GET', "/api/v1/leave-requests/{$request->id}");
    expect($hr->status())->toBe(200);
    expect($hr->json('data.evidence_reference'))->toBe('MED-CERT-REF-9917');
});

test('UAT-15: cancelled and rejected requests stop warning in My Balances', function () {
    $w = u22_world('u22b.test');
    $request = u22_request($this, $w, 'MED-CERT-REF-0001');

    $exceptions = [['code' => 'casual_limit', 'message' => 'Casual limit reached']];
    $keep = $request->id;
    $gone = [];
    app(TenantContext::class)->set($w['c']);
    foreach (['cancelled', 'rejected'] as $status) {
        $row = LeaveRequest::findOrFail($keep);
        $copy = $row->replicate();
        $copy->uuid = (string) Illuminate\Support\Str::uuid();
        $copy->status = $status;
        $copy->policy_exceptions = $exceptions;
        $copy->save();
        $gone[] = $copy->id;
    }
    $row = LeaveRequest::findOrFail($keep);
    $row->policy_exceptions = $exceptions;
    $row->save();
    app(TenantContext::class)->clear();

    $balance = lc_call($this, $w['empT'], 'GET', '/api/v1/balances?year='.now()->year);
    expect($balance->status())->toBe(200);
    $ids = collect($balance->json('exceptions'))->pluck('id')->all();
    expect($ids)->toContain($keep);
    foreach ($gone as $id) {
        expect($ids)->not->toContain($id);
    }
});
