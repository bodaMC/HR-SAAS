<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

test('D09 special paid grant requires proof remains separate from annual and preserves an approved reversible event snapshot', function () {
    $w = lc_world();
    app(TenantContext::class)->set($w['c']);
    $w['eEmp']->update(['hire_date' => '2020-01-01']);
    $w['eNone']->update(['department_id' => $w['eEmp']->department_id]);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['special_day_basis' => 'calendar']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $type = LeaveType::create(['code' => 'SPECIAL', 'name' => 'Special paid grant', 'special_event_key' => 'marriage', 'deducts_from_annual_balance' => true]);
    $birth = LeaveType::create(['code' => 'BIRTH', 'name' => 'Child birth', 'special_event_key' => 'child_birth']);
    $invalidBirth = ['leave_type_id' => $birth->id, 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'special_event_date' => '2026-11-28', 'evidence_reference' => 'Private synthetic birth evidence', 'substitute_employee_id' => $w['eNone']->id];
    lc_call($this, $w['empT'], 'GET', '/api/v1/balances/leave-preview?'.http_build_query($invalidBirth))->assertOk()->assertJsonPath('data.blocked.0.code', 'birth_event_date_invalid');
    lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', $invalidBirth)->assertUnprocessable();
    $validBirth = array_replace($invalidBirth, ['special_event_date' => '2026-11-29']);
    lc_call($this, $w['empT'], 'GET', '/api/v1/balances/leave-preview?'.http_build_query($validBirth))->assertOk()->assertJsonPath('data.blocked', []);
    $body = ['leave_type_id' => $type->id, 'start_date' => '2026-11-30', 'end_date' => '2026-12-01', 'special_event_date' => '2026-11-30', 'substitute_employee_id' => $w['eNone']->id];
    lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', $body)->assertUnprocessable();
    $created = lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', $body + ['evidence_reference' => 'HR-private-event-register-QA-001'])->assertCreated();
    $request = LeaveRequest::withoutGlobalScopes()->findOrFail($created->json('data.id'));
    foreach ($request->workflow->steps as $step) {
        lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$request->id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    expect(LeaveAllocation::withoutGlobalScopes()->count())->toBe(0)->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'special_leave_grant')->sole()->amount)->toBe('2.000000000000');
    $duplicate = array_replace($body, ['start_date' => '2026-12-02', 'end_date' => '2026-12-03', 'evidence_reference' => 'HR-private-event-register-QA-001']);
    lc_call($this, $w['empT'], 'GET', '/api/v1/balances/leave-preview?'.http_build_query($duplicate))->assertOk()->assertJsonPath('data.blocked.0.code', 'special_event_already_claimed');
    lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', $duplicate)->assertUnprocessable();
    app(TenantContext::class)->set($w['c']);
    // R11: evidence is stored in its normalized form, so the database backstop guards that stored form against a direct insert.
    expect(fn () => DB::transaction(fn () => LeaveRequest::factory()->create(['employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id, 'start_date' => '2026-12-02', 'end_date' => '2026-12-03', 'special_event_date' => '2026-11-30', 'status' => 'pending', 'evidence_reference' => 'hr private event register qa 001'])))->toThrow(QueryException::class);
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed event correction'])->assertOk();
    expect(BalanceMovement::withoutGlobalScopes()->where('bucket', 'special')->sum('amount'))->toEqual(0)->and($request->fresh()->status)->toBe('cancelled');
});
