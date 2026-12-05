<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CasualLeaveTracker;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Models\SickLeaveTracker;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\SickLeaveService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

// R06: exact decimal counters. The diagnostic fixture was used_days=123.123456789123 plus one approved
// day becoming 124.123456789120 with a 0.999999999997 journal amount. Storage is decimal(24,12); the
// counters must stay exact end to end and the journal must explain the exact delta.

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $this->w['eNone']->update(['department_id' => $this->w['eEmp']->department_id]);
    $this->annual = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $this->casual = LeaveType::create(['code' => 'CASUAL', 'name' => 'Casual', 'deducts_from_annual_balance' => false]);
    $this->sick = LeaveType::create(['code' => 'SICK', 'name' => 'Sick']);
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => config('balance_presets.templates.misrconsult.rules')]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $preset->rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    app(BalanceAccountingService::class)->grantDue($this->w['eEmp'], '2026-12-31');
    $this->alloc = fn () => LeaveAllocation::where('employee_id', $this->w['eEmp']->id)->where('year', 2026)->sole()->fresh();
});

test('R06 approving one day onto a fractional annual counter keeps every stored digit and journals the exact delta', function () {
    $allocation = ($this->alloc)();
    $allocation->used_days = '123.123456789123';
    $allocation->save();
    $opening = $allocation->fresh()->used_days;
    expect($opening)->toBe('123.123456789123');

    $created = lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', [
        'leave_type_id' => $this->annual->id, 'start_date' => '2026-03-02', 'end_date' => '2026-03-02',
        'substitute_employee_id' => $this->w['eNone']->id, 'reason' => 'Synthetic exact decimal approval',
    ])->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));

    foreach ($request->workflow->steps as $step) {
        lc_call($this, $this->w['saT'], 'POST', "/api/v1/leave-requests/$request->id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    app(TenantContext::class)->set($this->w['c']);

    expect(($this->alloc)()->used_days)->toBe('124.123456789123');

    $movement = BalanceMovement::where('company_id', $this->w['c']->id)
        ->where('leave_allocation_id', $allocation->id)
        ->where('kind', 'request_approved')
        ->where('unit', 'days')
        ->sole();
    expect($movement->amount)->toBe('-1.000000000000');
    // The journal total must agree with the counter exactly, not approximately.
    expect(bcsub(($this->alloc)()->used_days, $opening, 12))->toBe('1.000000000000');

    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed exact decimal reversal'])->assertOk();
    expect(($this->alloc)()->used_days)->toBe($opening);
});

test('R06 a fractional casual counter consumes and reverses exactly', function () {
    $tracker = CasualLeaveTracker::firstOrCreate(
        ['company_id' => $this->w['c']->id, 'employee_id' => $this->w['eEmp']->id, 'year' => 2026],
        ['max_quota_days' => '7', 'used_quota_days' => '0', 'pending_quota_days' => '0']);
    $tracker->update(['used_quota_days' => '123.123456789123', 'pending_quota_days' => '0']);

    $created = lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', [
        'leave_type_id' => $this->casual->id, 'start_date' => '2026-03-03', 'end_date' => '2026-03-03',
        'substitute_employee_id' => $this->w['eNone']->id, 'reason' => 'Synthetic exact casual counter',
    ])->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    expect($tracker->fresh()->pending_quota_days)->toBe('1.000000000000');

    foreach ($request->workflow->steps as $step) {
        lc_call($this, $this->w['saT'], 'POST', "/api/v1/leave-requests/$request->id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    app(TenantContext::class)->set($this->w['c']);
    expect($tracker->fresh()->used_quota_days)->toBe('124.123456789123')
        ->and($tracker->fresh()->pending_quota_days)->toBe('0.000000000000');

    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed exact casual reversal'])->assertOk();
    expect($tracker->fresh()->used_quota_days)->toBe('123.123456789123');
});

test('R06 a fractional sick counter stays exact through the penalty threshold', function () {
    app(TenantContext::class)->set($this->w['c']);
    $tracker = SickLeaveTracker::firstOrCreate(
        ['company_id' => $this->w['c']->id, 'employee_id' => $this->w['eEmp']->id, 'year' => 2026],
        ['policy_threshold_days' => '7', 'used_sick_days' => '0', 'excess_sick_days' => '0', 'total_penalty_deduction_days' => '0']);
    $tracker->update(['used_sick_days' => '123.123456789123', 'excess_sick_days' => '116.123456789123', 'total_penalty_deduction_days' => '29.030000000000']);

    $svc = app(SickLeaveService::class);
    $svc->recordApprovedSickDays($this->w['eEmp'], 2026, '0.250000000000');
    expect($tracker->fresh()->used_sick_days)->toBe('123.373456789123')
        ->and($tracker->fresh()->excess_sick_days)->toBe('116.373456789123');

    $svc->recordApprovedSickDays($this->w['eEmp'], 2026, '1.000000000000');
    // The quarter-day excess penalty is rounded at two decimals on the exact excess, not on a float.
    expect($tracker->fresh()->used_sick_days)->toBe('124.373456789123')
        ->and($tracker->fresh()->excess_sick_days)->toBe('117.373456789123')
        ->and($tracker->fresh()->total_penalty_deduction_days)->toBe('29.340000000000');
});
