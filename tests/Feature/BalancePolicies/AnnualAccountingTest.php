<?php

use App\Enums\UserRole;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CasualLeaveTracker;
use App\Models\Company;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Models\PolicyPreset;
use App\Services\Audit\AuditLogger;
use App\Services\Leave\AnnualLeaveEntitlementCalculator;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceCutoverService;
use App\Services\Workflow\RequestBalancePostings;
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
    $this->w['eEmp']->update(['hire_date' => '2026-07-15', 'termination_date' => null]);
    $this->type = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $this->preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => config('balance_presets.templates.misrconsult.rules')]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => '2026-01-01', 'rules' => $this->preset->rules]);
    $this->svc = app(BalanceAccountingService::class);
});
afterEach(fn () => Carbon::setTestNow());

test('D01 A01 calendar-month grants are due separately and preserve hidden fractions', function () {
    $employee = $this->w['eEmp'];
    expect($this->svc->grantDue($employee, '2026-07-14'))->toBe([]);
    $first = $this->svc->grantDue($employee, '2026-07-15')[0];
    expect(bcround($first->amount, 2))->toBe('6.94');
    expect($this->svc->grantDue($employee, '2026-12-31'))->toBe([]);
    $second = $this->svc->grantDue($employee, '2027-01-01')[0];
    expect(bcround($second->amount, 2))->toBe('8.06')->and(bcadd($first->amount, $second->amount, 12))->toBe('15.000000000000');
    expect($this->svc->grantDue($employee, '2027-07-14'))->toBe([]);
    $third = $this->svc->grantDue($employee, '2027-07-15')[0];
    expect(bcround($third->amount, 2))->toBe('9.71');
    $fourth = $this->svc->grantDue($employee, '2028-01-01')[0];
    expect($fourth->amount)->toBe('21.000000000000')->and(BalanceMovement::count())->toBe(4);
});

test('D05 month fractions sum before posting and leap-year full rate has no drift', function () {
    $calc = app(AnnualLeaveEntitlementCalculator::class);
    expect($calc->prorate('21', '2028-01-01', '2029-01-01'))->toBe('21.000000000000')
        ->and($calc->prorate('21', '2028-02-01', '2028-03-01'))->toBe('1.750000000000')
        ->and($calc->prorate('21', '2028-02-29', '2028-03-01'))->toBe('0.060344827586');
});

test('D04 D19 carry fractions and debt once while preserving next-year usage and grants', function () {
    $employee = $this->w['eEmp'];
    $this->svc->grantDue($employee, '2026-07-15');
    $allocation = $this->svc->allocation($employee, 2026);
    $allocation->update(['used_days' => '9']);
    $next = $this->svc->allocation($employee, 2027);
    $next->update(['allocated_days' => '8.064516129032', 'used_days' => '1', 'pending_days' => '2']);
    $movement = $this->svc->carryover($employee, 2026);
    expect($movement->amount)->toBe('-2.064516129032')->and($movement->metadata['source_year'])->toBe(2026);
    $this->svc->carryover($employee, 2026);
    $next->refresh();
    expect($next->carried_over_days)->toBe('-2.064516129032')->and($next->allocated_days)->toBe('8.064516129032')
        ->and($next->used_days)->toBe('1.000000000000')->and($next->pending_days)->toBe('2.000000000000')->and($next->remainingExact())->toBe('3.000000000000');
});

test('D04 unresolved pending source reservations block carryover without modifying either year', function () {
    $a = $this->svc->allocation($this->w['eEmp'], 2026);
    $a->update(['allocated_days' => '5', 'pending_days' => '1']);
    try {
        $this->svc->carryover($this->w['eEmp'], 2026);
        $this->fail('Expected a reconciliation guard.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }
    expect(BalanceMovement::count())->toBe(0)->and(LeaveAllocation::where('year', 2027)->count())->toBe(0);
});

test('D21 unknown existing allocation coverage cannot receive duplicate automatic entitlement', function () {
    $this->svc->allocation($this->w['eEmp'], 2026)->update(['allocated_days' => '15']);
    expect(fn () => $this->svc->grantDue($this->w['eEmp'], '2026-07-15'))->toThrow(HttpException::class);
    expect(BalanceMovement::count())->toBe(0)->and($this->svc->allocation($this->w['eEmp'], 2026)->allocated_days)->toBe('15.000000000000');
});

test('D30 monthly grants exclude an effectively hourly employee and preserve existing records', function () {
    DB::table('employee_work_settings')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'employee_id' => $this->w['eEmp']->id, 'payment_basis' => 'hourly', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    expect($this->svc->grantDue($this->w['eEmp'], '2026-07-15'))->toBe([])->and(LeaveAllocation::count())->toBe(0);
});

test('D31 precise postings reverse original fractions and still accept legacy hundredths', function () {
    $row = $this->svc->allocation($this->w['eEmp'], 2026);
    $row->used_days = '0.060344827586';
    $posting = RequestBalancePostings::save($row);
    expect($posting['version'])->toBe(2)->and($posting['changes']['used_days'])->toBe('0.060344827586');
    $request = LeaveRequest::factory()->create(['employee_id' => $this->w['eEmp']->id, 'leave_type_id' => $this->type->id, 'start_date' => '2026-07-15']);
    $request->balance_postings = [$posting];
    RequestBalancePostings::reverse($request);
    expect($row->fresh()->used_days)->toBe('0.000000000000');
    $row->update(['used_days' => '1.310344827586']);
    unset($posting['version']);
    $posting['changes'] = ['used_days' => 125];
    $request->balance_postings = [$posting];
    RequestBalancePostings::reverse($request);
    expect($row->fresh()->used_days)->toBe('0.060344827586');
});

test('D02 evidenced insurance qualification credits only the unearned higher-rate difference once', function () {
    $e = $this->w['eEmp'];
    $e->update(['hire_date' => '2020-01-01', 'insurance_years' => '0']);
    $this->svc->grantDue($e, '2026-01-01');
    expect($this->svc->allocation($e, 2026)->allocated_days)->toBe('21.000000000000');
    $input = ['effective_date' => '2026-07-01', 'kind' => 'insurance', 'verified_years' => '10', 'evidence' => 'Verified aggregate service certificate reference QA-01', 'reason' => 'Reviewed qualification date', 'source_key' => (string) Str::uuid()];
    $this->svc->qualify($e, $this->w['hr'], $input);
    $this->svc->qualify($e, $this->w['hr'], $input);
    $this->svc->grantDue($e, '2026-07-01');
    $this->svc->grantDue($e, '2026-12-31');
    expect($this->svc->allocation($e, 2026)->allocated_days)->toBe('25.500000000000')
        ->and(BalanceMovement::where('kind', 'qualification_adjustment')->sole()->amount)->toBe('4.500000000000');
});

test('D07 effective schedule uses working-day Saturday threshold for annual and casual', function (string $code, string $end, float $expected) {
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic Sun Thu', 'kind' => 'standard', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $type = $code === 'ANNUAL' ? $this->type : LeaveType::create(['code' => $code, 'name' => $code]);
    $preview = $this->svc->leavePreview($this->w['eEmp'], $type, '2026-07-15', $end);
    expect($preview['deducted_days'])->toBe($expected)->and(array_column($preview['warnings'], 'code'))->toContain('insufficient_annual');
})->with([['ANNUAL', '2026-07-20', 4.0], ['ANNUAL', '2026-07-21', 6.0], ['CASUAL', '2026-07-20', 4.0], ['CASUAL', '2026-07-21', 6.0]]);

test('D02 a future evidenced higher rate preserves the normal advance and forecasts only its remaining difference', function () {
    $employee = $this->w['eEmp'];
    $employee->update(['hire_date' => '2020-01-01']);
    $this->svc->qualify($employee, $this->w['hr'], ['effective_date' => '2026-07-01', 'kind' => 'insurance', 'verified_years' => '10', 'evidence' => 'Verified future service qualification evidence', 'reason' => 'Record a reviewed future entitlement date', 'source_key' => (string) Str::uuid()]);
    $this->svc->grantDue($employee, '2026-01-01');
    expect($this->svc->allocation($employee, 2026)->allocated_days)->toBe('21.000000000000');
    $preview = $this->svc->futureGrants($employee, 2026, '2026-01-01');
    expect($preview)->toHaveCount(1)->and($preview[0]['amount'])->toBe('4.500000000000');
    $this->policy->update(['cancelled_at' => now()]);
    $rules = $this->policy->rules;
    $rules['annual_standard_days'] = '24';
    BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->svc->reconcileRates($employee, '2026-01-01', true, $this->w['hr'], 'Reviewed replacement base rate before future qualification');
    expect($this->svc->allocation($employee, 2026)->allocated_days)->toBe('24.000000000000')->and($this->svc->futureGrants($employee, 2026, '2026-01-01')[0]['amount'])->toBe('3.000000000000');
    $this->svc->grantDue($employee, '2026-07-01');
    expect($this->svc->allocation($employee, 2026)->allocated_days)->toBe('27.000000000000');
});

test('D20 HR exception frequency counts requests once and employees cannot read other employees reports', function () {
    $request = LeaveRequest::factory()->create(['employee_id' => $this->w['eEmp']->id, 'leave_type_id' => $this->type->id, 'start_date' => '2026-08-02', 'status' => 'approved']);
    $request->forceFill(['balance_policy_id' => $this->policy->id, 'policy_exceptions' => [['code' => 'casual_limit'], ['code' => 'insufficient_annual']]])->save();
    lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances/exceptions?year=2026')->assertOk()->assertJsonPath('department_basis', 'current_department')->assertJsonPath('data.0.approved_requests', 1)->assertJsonPath('data.0.casual_exceptions', 1)->assertJsonMissingPath('salary');
    lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances/exceptions?year=2026')->assertForbidden();
});

test('D05 leap-day hires reach their first anniversary on 28 February in a non-leap year and 29 February in a leap year', function () {
    $employee = $this->w['eEmp'];
    $employee->update(['hire_date' => '2024-02-29']);
    $segments = app(AnnualLeaveEntitlementCalculator::class)->segments($employee, 2025, $this->policy->rules, '2024-01-01');
    expect(collect($segments)->pluck('from')->all())->toContain('2025-01-01', '2025-02-28')
        ->and(app(AnnualLeaveEntitlementCalculator::class)->segments($employee, 2028, $this->policy->rules, '2024-01-01'))->not->toBeEmpty();
    expect(app(AnnualLeaveEntitlementCalculator::class)->segments($employee, 2026, $this->policy->rules, '2024-01-01')[0]['rate'])->toBe('21');
});

test('D18 old absolute allocation and accrual routes cannot bypass audited correction by selecting a pre-cutover year', function () {
    $employee = $this->w['eEmp'];
    $employee->update(['hire_date' => '2020-01-01']);
    $this->w['sa']->update(['role' => UserRole::Owner]);
    lc_call($this, $this->w['saT'], 'POST', '/api/v1/leave-allocations', ['employee_id' => $employee->id, 'leave_type_id' => $this->type->id, 'year' => 2025, 'total_allocated_days' => 21])->assertConflict();
    lc_call($this, $this->w['saT'], 'POST', '/api/v1/leave-allocations/calculate-statutory', ['employee_id' => $employee->id, 'year' => 2025, 'persist' => true])->assertConflict();
    lc_call($this, $this->w['saT'], 'POST', '/api/v1/compensatory-time/accrue', ['employee_id' => $employee->id, 'hours' => 4, 'overtime_date' => '2025-12-02', 'source_reference' => 'SYNTHETIC-PRE-CUTOVER-WORK', 'evidence' => 'Reviewed original historical unpaid work source', 'confirmed_unpaid' => true, 'reason' => 'A bounded reviewed historical policy is required'])->assertConflict();
    expect(LeaveAllocation::withoutGlobalScopes()->count())->toBe(0)->and(BalanceMovement::withoutGlobalScopes()->count())->toBe(0);
});

test('D18 D27 adjustment preview is read only and tenant employee isolation hides proof and financial fields', function () {
    $body = ['employee_id' => $this->w['eEmp']->id, 'year' => 2026, 'amount' => '-0.125', 'effective_date' => '2026-12-02', 'reason' => 'Reviewed correction with preserved precision', 'source_key' => (string) Str::uuid()];
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/adjustments', $body)->assertOk()->assertJsonPath('data.after', '-0.125000000000');
    expect(BalanceMovement::withoutGlobalScopes()->count())->toBe(0)->and(LeaveAllocation::withoutGlobalScopes()->count())->toBe(0);
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/adjustments', $body + ['confirm' => true])->assertForbidden();
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/adjustments', $body + ['confirm' => true])->assertOk();
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/adjustments', $body + ['confirm' => true])->assertOk();
    lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances?year=2026')->assertOk()->assertJsonPath('allocations.0.remaining', '-0.125000000000')->assertJsonMissingPath('movements.0.explanation.evidence_reference')->assertJsonMissingPath('salary');
    lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances?employee_id='.$this->w['eHr']->id)->assertForbidden();
    [, $other] = lc_user(Company::factory()->create(), 'sysadmin');
    lc_call($this, $other, 'GET', '/api/v1/balances?employee_id='.$this->w['eEmp']->id)->assertNotFound();
    expect(BalanceMovement::withoutGlobalScopes()->count())->toBe(1)->and(Notification::withoutGlobalScopes()->count())->toBe(0);
});

test('D03 D19 D20 warning preview equals submission and full casual reservation permits negative annual balance', function () {
    $w = $this->w;
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $w['hr']->id]);
    $casual = LeaveType::create(['code' => 'CASUAL', 'name' => 'Casual', 'deducts_from_annual_balance' => false]);
    CasualLeaveTracker::create(['employee_id' => $w['eEmp']->id, 'year' => 2026, 'max_quota_days' => '7', 'used_quota_days' => '7']);
    $w['eNone']->update(['department_id' => $w['eEmp']->department_id]);
    $body = ['leave_type_id' => $casual->id, 'start_date' => '2026-12-07', 'end_date' => '2026-12-07', 'substitute_employee_id' => $w['eNone']->id, 'reason' => 'Synthetic approved exception'];
    $preview = lc_call($this, $w['empT'], 'GET', '/api/v1/balances/leave-preview?'.http_build_query($body))->assertOk()->json('data');
    $created = lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', $body)->assertCreated();
    expect($created->json('data.policy_exceptions'))->toBe($preview['warnings']);
    app(TenantContext::class)->set($w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    expect($this->svc->allocation($w['eEmp'], 2026)->remainingExact())->toBe('-1.000000000000');
    foreach ($request->workflow->steps as $step) {
        lc_call($this, $w['saT'], 'POST', "/api/v1/leave-requests/$request->id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    app(TenantContext::class)->set($w['c']);
    $allocation = $this->svc->allocation($w['eEmp'], 2026);
    expect($allocation->used_days)->toBe('1.000000000000')->and($allocation->pending_days)->toBe('0.000000000000')
        ->and(CasualLeaveTracker::where('employee_id', $w['eEmp']->id)->sole()->used_quota_days)->toBe('8.000000000000');
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed original posting reversal'])->assertOk();
    expect($allocation->fresh()->used_days)->toBe('0.000000000000');
});

test('D28 automatic grants notify once while manual adjustments are silent and audit failure rolls back every counter', function () {
    $e = $this->w['eEmp'];
    $this->svc->grantDue($e, '2026-07-15');
    $this->svc->grantDue($e, '2026-12-31');
    expect(Notification::where('type', 'balance_updated')->count())->toBe(1);
    $notice = lc_call($this, $this->w['empT'], 'GET', '/api/v1/notifications')->assertOk();
    $notice->assertJsonPath('data.0.target', '/my-balances?year=2026');
    app(TenantContext::class)->set($this->w['c']);
    $this->mock(AuditLogger::class)->shouldReceive('log')->once()->andThrow(new RuntimeException('Synthetic audit storage failure'));
    $svc = app(BalanceAccountingService::class);
    expect(fn () => $svc->postAnnual($e, 2026, 'allocated_days', '1', 'failed-audit', 'manual_adjustment', '2026-12-02', $this->policy))->toThrow(RuntimeException::class);
    expect($this->svc->allocation($e, 2026)->allocated_days)->toBe('6.935483870968')->and(BalanceMovement::where('source_key', 'failed-audit')->count())->toBe(0);
});

test('D01 D04 D28 catch-up job previews without writes and retries do not regrant or erase a new year counter', function () {
    Carbon::setTestNow('2027-01-02');
    app(BalanceCutoverService::class)->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Synthetic reviewed cutover', 'confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id], '--dry-run' => true])->assertSuccessful();
    expect(BalanceMovement::count())->toBe(0);
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]])->assertSuccessful();
    $allocation = $this->svc->allocation($this->w['eEmp'], 2027);
    expect(bcadd($allocation->allocated_days, $allocation->carried_over_days, 12))->toBe('15.000000000000');
    CasualLeaveTracker::where('employee_id', $this->w['eEmp']->id)->where('year', 2027)->update(['used_quota_days' => '1']);
    $count = BalanceMovement::count();
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]])->assertSuccessful();
    expect(BalanceMovement::count())->toBe($count)->and(CasualLeaveTracker::where('employee_id', $this->w['eEmp']->id)->where('year', 2027)->sole()->used_quota_days)->toBe('1.000000000000');
});

test('D01 F1 interior Saturdays are charged without a cap once five working days are counted and boundary Saturdays never are', function (string $from, string $to, float $expected) {
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic Sun Thu', 'kind' => 'standard', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    expect($this->svc->leavePreview($this->w['eEmp'], $this->type, $from, $to)['deducted_days'])->toBe($expected);
})->with([
    'Wed to Mon' => ['2026-07-15', '2026-07-20', 4.0],
    'Wed to Tue' => ['2026-07-15', '2026-07-21', 6.0],
    'Sun to Sat' => ['2026-07-19', '2026-07-25', 5.0],
    'Sat to Thu' => ['2026-07-18', '2026-07-23', 5.0],
    'two interior Saturdays' => ['2026-12-06', '2026-12-24', 17.0],
]);
