<?php

use App\Models\AuditLog;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Models\PolicyPreset;
use App\Models\SickLeaveTracker;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceAdjustmentService;
use App\Services\Leave\SickLeaveService;
use App\Services\Workflow\RequestBalancePostings;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $this->annual = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $this->sick = LeaveType::create(['code' => 'SICK', 'name' => 'Sick']);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['sick_settlement_order' => 'before_carryover']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->svc = app(SickLeaveService::class);
    $this->accounting = app(BalanceAccountingService::class);
    $this->allocation = $this->accounting->allocation($this->w['eEmp'], 2026);
    $this->allocation->update(['allocated_days' => '1.5']);
});
afterEach(fn () => Carbon::setTestNow());

test('D06 A08 sick approval accrues liability without immediate annual debit and year end splits positive balance from time-unit payroll', function () {
    $this->svc->recordApprovedSickDays($this->w['eEmp'], 2026, 15, $this->policy);
    $tracker = SickLeaveTracker::where('employee_id', $this->w['eEmp']->id)->sole();
    expect($tracker->excess_sick_days)->toBe('8.000000000000')->and($tracker->total_penalty_deduction_days)->toBe('2.000000000000')->and($this->allocation->fresh()->used_days)->toBe('0.000000000000');
    Carbon::setTestNow('2027-01-02');
    $this->svc->settleYear($this->w['eEmp'], 2026);
    $this->svc->settleYear($this->w['eEmp'], 2026);
    expect($this->allocation->fresh()->used_days)->toBe('1.500000000000')->and($this->allocation->fresh()->remainingExact())->toBe('0.000000000000')
        ->and(BalanceMovement::where('kind', 'sick_payroll_obligation')->sole()->amount)->toBe('0.500000000000')
        ->and(BalanceMovement::where('kind', 'sick_year_end_settlement')->count())->toBe(1);
});

test('D06 D31 out-of-order sick cancellation recomputes liability and compensates a closed settlement and carryover once', function () {
    $employee = $this->w['eEmp'];
    $first = $this->svc->recordApprovedSickDays($employee, 2026, 7, $this->policy);
    $second = $this->svc->recordApprovedSickDays($employee, 2026, 8, $this->policy);
    $request = LeaveRequest::factory()->approved()->create(['employee_id' => $employee->id, 'leave_type_id' => $this->sick->id, 'start_date' => '2026-06-01', 'end_date' => '2026-06-07']);
    $request->balance_policy_id = $this->policy->id;
    $request->balance_postings = $first;
    $request->save();
    Carbon::setTestNow('2027-01-02');
    $this->svc->settleYear($employee, 2026);
    $this->accounting->carryover($employee, 2026);
    RequestBalancePostings::reverse($request);
    expect($this->allocation->fresh()->used_days)->toBe('0.250000000000')->and($this->accounting->allocation($employee, 2027)->carried_over_days)->toBe('1.250000000000');
    $request->balance_postings = $second;
    RequestBalancePostings::reverse($request);
    expect($this->allocation->fresh()->used_days)->toBe('0.000000000000')->and(SickLeaveTracker::where('employee_id', $employee->id)->sole()->total_penalty_deduction_days)->toBe('0.000000000000')
        ->and($this->accounting->allocation($employee, 2027)->carried_over_days)->toBe('1.500000000000');
    $net = '0';
    foreach (BalanceMovement::where('bucket', 'deduction')->get() as $m) {
        $net = bcadd($net, $m->amount, 12);
    }
    expect($net)->toBe('0.000000000000');
});

test('D06 new-hire sick proration waits for explicit timing while legacy immediate charges remain unchanged', function () {
    $e = $this->w['eEmp'];
    $e->update(['hire_date' => '2026-07-15']);
    // R01: the reference template now carries the approved sick timing, so the guard is exercised on a policy that
    // genuinely leaves it unset (a tenant policy predating the approved rules) before the approved value is applied.
    $rules = $this->policy->rules;
    $rules['sick_grant_timing'] = null;
    $this->policy->update(['rules' => $rules]);
    expect(fn () => $this->svc->recordApprovedSickDays($e, 2026, 1, $this->policy->fresh()))->toThrow(HttpException::class);
    expect(SickLeaveTracker::count())->toBe(0);
    $rules['sick_grant_timing'] = 'annual_prorated';
    $this->policy->update(['rules' => $rules]);
    $this->svc->recordApprovedSickDays($e, 2026, 4, $this->policy);
    expect(SickLeaveTracker::where('employee_id', $e->id)->sole()->policy_threshold_days)->toBe('3.236559139785')
        ->and($this->allocation->fresh()->used_days)->toBe('0.000000000000');
});

test('D18 D28 a manual closed-year correction previews sick payroll refunds and carryover without persisting or notifying', function () {
    $employee = $this->w['eEmp'];
    $this->svc->recordApprovedSickDays($employee, 2026, 15, $this->policy);
    Carbon::setTestNow('2027-01-02');
    $this->svc->settleYear($employee, 2026);
    $this->accounting->carryover($employee, 2026);
    $notices = Notification::count();
    $movements = BalanceMovement::count();
    $audits = AuditLog::count();
    $svc = app(BalanceAdjustmentService::class);
    $body = ['bucket' => 'annual', 'field' => 'allocated_days', 'delta' => '1', 'year' => 2026, 'effective_date' => '2026-12-31', 'reason' => 'Reviewed historical entitlement correction with settlement consequences', 'source_key' => (string) Str::uuid()];
    $preview = $svc->adjust($employee, $this->w['hr'], $body);
    $next = collect($preview['effects']['years'])->firstWhere('year', 2027);
    expect($preview['effects']['sick_payroll_days'])->toBe('0.000000000000')->and($next['carried'])->toBe('0.500000000000')
        ->and($this->allocation->fresh()->allocated_days)->toBe('1.500000000000')->and(BalanceMovement::count())->toBe($movements)->and(AuditLog::count())->toBe($audits)->and(Notification::count())->toBe($notices);
    $svc->adjust($employee, $this->w['hr'], $body + ['confirm' => true]);
    $svc->adjust($employee, $this->w['hr'], $body + ['confirm' => true]);
    expect($this->allocation->fresh()->used_days)->toBe('2.000000000000')->and($this->accounting->allocation($employee, 2027)->carried_over_days)->toBe('0.500000000000')
        ->and(BalanceMovement::where('bucket', 'deduction')->sum('amount'))->toEqual(0)->and(Notification::count())->toBe($notices);
    $body = array_replace($body, ['delta' => '-1', 'source_key' => (string) Str::uuid()]);
    $svc->adjust($employee, $this->w['hr'], $body + ['confirm' => true]);
    expect($this->allocation->fresh()->used_days)->toBe('1.500000000000')->and($this->accounting->allocation($employee, 2027)->carried_over_days)->toBe('0.000000000000')
        ->and(BalanceMovement::where('bucket', 'deduction')->sum('amount'))->toEqual(0.5)->and(Notification::count())->toBe($notices);
});
