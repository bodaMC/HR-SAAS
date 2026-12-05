<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\CasualLeaveTracker;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Models\SickLeaveTracker;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Workflow\ApprovalWorkflowTransitionService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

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
    $this->acc = app(BalanceAccountingService::class);
    $this->acc->grantDue($this->w['eEmp'], '2026-12-31');
    $this->acc->grantDue($this->w['eEmp'], '2027-01-02');
    $this->alloc = function (int $year) {
        app(TenantContext::class)->set($this->w['c']);

        return LeaveAllocation::where('employee_id', $this->w['eEmp']->id)->where('year', $year)->sole()->fresh();
    };
    $this->submit = function (LeaveType $type, string $from, string $to, array $extra = []) {
        $body = ['leave_type_id' => $type->id, 'start_date' => $from, 'end_date' => $to, 'substitute_employee_id' => $this->w['eNone']->id, 'reason' => 'Synthetic cross-year request'] + $extra;

        return lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', $body);
    };
    $this->approve = function (LeaveRequest $request) {
        foreach ($request->workflow->steps as $step) {
            lc_call($this, $this->w['saT'], 'POST', "/api/v1/leave-requests/$request->id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
        }
        app(TenantContext::class)->set($this->w['c']);
    };
});

test('D12 annual leave across New Year is charged 3 + 4 days, reserved and consumed per year, and released exactly once', function () {
    $query = http_build_query(['leave_type_id' => $this->annual->id, 'start_date' => '2026-12-29', 'end_date' => '2027-01-05']);
    $preview = lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances/leave-preview?'.$query)->assertOk()->json('data');
    expect($preview['by_year'])->toBe(['2026' => '3', '2027' => '4'])->and($preview['deducted_days'])->toEqual(7);
    $before = [($this->alloc)(2026)->allocated_days, ($this->alloc)(2027)->allocated_days];

    $created = ($this->submit)($this->annual, '2026-12-29', '2027-01-05')->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    expect($request->deducted_days_by_year)->toBe(['2026' => '3', '2027' => '4'])->and(count($request->balance_postings))->toBe(2)
        ->and(($this->alloc)(2026)->pending_days)->toBe('3.000000000000')->and(($this->alloc)(2027)->pending_days)->toBe('4.000000000000');

    ($this->approve)($request);
    expect(($this->alloc)(2026)->used_days)->toBe('3.000000000000')->and(($this->alloc)(2027)->used_days)->toBe('4.000000000000')
        ->and(($this->alloc)(2026)->pending_days)->toBe('0.000000000000')->and(($this->alloc)(2027)->pending_days)->toBe('0.000000000000');

    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed original posting reversal'])->assertOk();
    expect(($this->alloc)(2026)->used_days)->toBe('0.000000000000')->and(($this->alloc)(2027)->used_days)->toBe('0.000000000000')
        ->and([($this->alloc)(2026)->allocated_days, ($this->alloc)(2027)->allocated_days])->toBe($before);
});

test('D12 rejecting a pending cross-year request releases both years once and warnings are per year', function () {
    ($this->alloc)(2027)->forceFill(['allocated_days' => '1', 'carried_over_days' => '0'])->save();
    $query = http_build_query(['leave_type_id' => $this->annual->id, 'start_date' => '2026-12-29', 'end_date' => '2027-01-05']);
    $preview = lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances/leave-preview?'.$query)->assertOk()->json('data');
    expect(collect($preview['warnings'])->where('code', 'insufficient_annual')->pluck('year')->all())->toBe([2027]);
    $created = ($this->submit)($this->annual, '2026-12-29', '2027-01-05')->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    $step = $request->workflow->steps->first();
    lc_call($this, $this->w['saT'], 'POST', "/api/v1/leave-requests/$request->id/reject", ['exceptional' => true, 'step_id' => $step->id, 'reason' => 'Synthetic rejection'])->assertOk();
    expect(($this->alloc)(2026)->pending_days)->toBe('0.000000000000')->and(($this->alloc)(2027)->pending_days)->toBe('0.000000000000')
        ->and(LeaveRequest::findOrFail($request->id)->status)->toBe('rejected');
});

test('D12 sick leave counts calendar days per year and casual leave uses each year tracker', function () {
    $created = ($this->submit)($this->sick, '2026-12-30', '2027-01-02', ['evidence_reference' => 'private-evidence-ref'])->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    expect($request->deducted_days_by_year)->toBe(['2026' => '2', '2027' => '2']);
    ($this->approve)($request);
    expect(SickLeaveTracker::where('employee_id', $this->w['eEmp']->id)->where('year', 2026)->sole()->used_sick_days)->toBe('2.000000000000')
        ->and(SickLeaveTracker::where('employee_id', $this->w['eEmp']->id)->where('year', 2027)->sole()->used_sick_days)->toBe('2.000000000000');
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed original posting reversal'])->assertOk();
    expect(SickLeaveTracker::where('employee_id', $this->w['eEmp']->id)->where('year', 2026)->sole()->used_sick_days)->toBe('0.000000000000')
        ->and(SickLeaveTracker::where('employee_id', $this->w['eEmp']->id)->where('year', 2027)->sole()->used_sick_days)->toBe('0.000000000000');

    $casual = ($this->submit)($this->casual, '2026-12-31', '2027-01-03')->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    expect(CasualLeaveTracker::where('employee_id', $this->w['eEmp']->id)->where('year', 2026)->sole()->pending_quota_days)->toBe('1.000000000000')
        ->and(CasualLeaveTracker::where('employee_id', $this->w['eEmp']->id)->where('year', 2027)->sole()->pending_quota_days)->toBe('1.000000000000');
});

test('D12 debt is attributed to the calendar year whose allocation went negative', function () {
    ($this->alloc)(2026)->forceFill(['allocated_days' => '1'])->save();
    $created = ($this->submit)($this->annual, '2026-12-29', '2027-01-05')->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    ($this->approve)($request);
    expect(($this->alloc)(2026)->remainingExact())->toBe('-2.000000000000');
    $body = ['employee_id' => $this->w['eEmp']->id, 'request_id' => $request->id, 'year' => 2026, 'amount' => '2', 'effective_date' => '2026-12-31', 'payroll_period' => '2026-12', 'reason' => 'HR collects the 2026 overdraw', 'source_key' => (string) Str::uuid(), 'confirm' => true];
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/debt', $body)->assertOk();
    expect(BalanceMovement::where('kind', 'annual_debt_settlement')->sole()->metadata['year'])->toBe(2026);
    // A year with no annual consumption in this request cannot be settled.
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/debt', ['year' => 2028, 'source_key' => (string) Str::uuid()] + $body)->assertStatus(422);
    // Cancelling the request refunds the linked collection through the original reversal.
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed original posting reversal'])->assertOk();
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceMovement::where('kind', 'annual_debt_refund')->count())->toBe(1)->and(($this->alloc)(2026)->used_days)->toBe('0.000000000000');
});

test('D12 a closed year is reconciled when its share of a cross-year request is approved or released, and pending reservations block carryover', function () {
    $created = ($this->submit)($this->annual, '2026-12-29', '2027-01-05')->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    Carbon::setTestNow('2027-02-10 10:00:00');
    expect(fn () => $this->acc->carryover($this->w['eEmp'], 2026, false))->toThrow(HttpException::class);
    $transitions = app(ApprovalWorkflowTransitionService::class);
    $transitions->finalizeRequestApproval($request->fresh(), $this->w['sa']);
    $request->workflow->update(['status' => 'approved']);
    $this->acc->carryover($this->w['eEmp'], 2026, false);
    $allocated = ($this->alloc)(2026)->allocated_days;
    $carried = fn () => bcadd((string) BalanceMovement::where('employee_id', $this->w['eEmp']->id)->whereIn('kind', ['annual_carryover', 'annual_carryover_adjustment'])->where('metadata->source_year', 2026)->sum('amount'), '0', 12);
    expect($carried())->toBe(bcsub($allocated, '3', 12));
    $transitions->cancel($request->fresh(), $this->w['hr'], 'Reviewed original posting reversal');
    expect($carried())->toBe($allocated)->and(BalanceReviewItem::where('kind', 'closed_year_reconciliation_pending')->count())->toBe(0);
    Carbon::setTestNow();
});
