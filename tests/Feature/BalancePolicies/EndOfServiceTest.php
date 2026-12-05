<?php

use App\Enums\EmploymentStatus;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceExitService;
use App\Services\Leave\SickLeaveService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->accounting = app(BalanceAccountingService::class);
    $this->accounting->grantDue($this->w['eEmp'], '2026-01-01');
    $this->allocation = $this->accounting->allocation($this->w['eEmp'], 2026);
    $this->allocation->update(['used_days' => '13']);
    CompensatoryBalance::create(['employee_id' => $this->w['eEmp']->id, 'total_earned_hours' => '8']);
    $this->w['eEmp']->update(['employment_status' => EmploymentStatus::Terminated, 'termination_date' => '2026-06-30']);
    $this->svc = app(BalanceExitService::class);
    $this->body = ['last_day' => '2026-06-30', 'reason' => 'Reviewed synthetic final service accounting', 'source_key' => (string) Str::uuid()];
});
test('D29 final service uses actual month fractions separates day debt from compensatory payable and retries safely', function () {
    lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances?employee_id='.$this->w['eEmp']->id.'&year=2026')->assertOk()->assertJsonPath('regular_current.allocated_minutes', '0');
    app(TenantContext::class)->set($this->w['c']);
    $preview = $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body);
    expect($preview['known_actual_entitlement_days'])->toBe('10.500000000000')->and($preview['annual_deduction_days'])->toBe('2.500000000000')->and($preview['compensatory_payable_minutes'])->toBe('480.000000000000')
        ->and($this->allocation->fresh()->allocated_days)->toBe('21.000000000000');
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    $count = BalanceMovement::count();
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], array_replace($this->body, ['source_key' => (string) Str::uuid(), 'confirm' => true]));
    expect(BalanceMovement::count())->toBe($count)->and($this->allocation->fresh()->allocated_days)->toBe('10.500000000000')->and($this->allocation->fresh()->used_days)->toBe('13.000000000000')
        ->and(BalanceMovement::where('kind', 'end_service_obligation')->where('bucket', 'deduction')->sole()->amount)->toBe('2.500000000000');
});
test('D29 corrected confirmed final day compensates earlier time obligations without duplicating payable minutes', function () {
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    $this->w['eEmp']->update(['termination_date' => '2026-07-31']);
    $body = array_replace($this->body, ['last_day' => '2026-07-31', 'source_key' => (string) Str::uuid(), 'confirm' => true]);
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $body);
    expect($this->allocation->fresh()->allocated_days)->toBe('12.250000000000')->and(BalanceMovement::where('bucket', 'deduction')->sum('amount'))->toEqual(0.75)
        ->and(BalanceMovement::where('bucket', 'compensatory_payable')->sum('amount'))->toEqual(480)->and(BalanceMovement::where('kind', 'end_service_marker')->count())->toBe(2);
});
test('D29 unauthorized accounting and unresolved pending reservations cannot create final dues', function () {
    expect(fn () => $this->svc->settle($this->w['eEmp'], $this->w['emp'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    $this->allocation->update(['pending_days' => '1']);
    expect($this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body)['blocked'])->toContain('pending_leave_reservations');
    expect(fn () => $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    expect(BalanceMovement::where('kind', 'end_service_marker')->count())->toBe(0);
});

test('D29 preview and confirmation both require the same separately confirmed termination date', function () {
    $this->w['eEmp']->update(['employment_status' => EmploymentStatus::Active, 'termination_date' => null]);
    expect($this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body)['blocked'])->toContain('termination_not_confirmed');
    expect(fn () => $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    expect(BalanceMovement::where('kind', 'end_service_marker')->count())->toBe(0);
});

test('D29 retroactive termination cannot silently pay while later annual periods remain unreconciled', function () {
    LeaveAllocation::create(['employee_id' => $this->w['eEmp']->id, 'leave_type_id' => $this->allocation->leave_type_id, 'year' => 2027, 'allocated_days' => '1']);
    expect($this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body)['blocked'])->toContain('post_termination_periods_require_review');
    expect(fn () => $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    expect(BalanceMovement::where('kind', 'end_service_marker')->count())->toBe(0);
});

test('D29 a later correction flags final dues for review and a new reviewed contract compensates the old one', function () {
    $employee = $this->w['eEmp'];
    $this->svc->settle($employee, $this->w['hr'], $this->body + ['confirm' => true]);
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/adjustments', ['employee_id' => $employee->id, 'year' => 2026, 'amount' => '1', 'effective_date' => '2026-06-30', 'reason' => 'Reviewed final-year entitlement correction', 'source_key' => (string) Str::uuid(), 'confirm' => true])->assertOk();
    lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances?employee_id='.$employee->id.'&year=2026')->assertOk()->assertJsonPath('final_dues_review_required', true);
    app(TenantContext::class)->set($this->w['c']);
    $this->svc->settle($employee, $this->w['hr'], array_replace($this->body, ['source_key' => (string) Str::uuid(), 'confirm' => true]));
    lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances?employee_id='.$employee->id.'&year=2026')->assertOk()->assertJsonPath('final_dues_review_required', false);
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceMovement::where('bucket', 'deduction')->sum('amount'))->toEqual(1.5)->and(BalanceMovement::where('bucket', 'compensatory_payable')->sum('amount'))->toEqual(480);
});
test('D15 final service recomputes sick entitlement through the last day and funds the excess from annual first', function () {
    LeaveType::create(['code' => 'SICK', 'name' => 'Sick']);
    BalancePolicy::first()->update(['rules' => array_replace(BalancePolicy::first()->rules, ['sick_settlement_order' => 'before_carryover'])]);
    $this->allocation->update(['used_days' => '5']);
    app(SickLeaveService::class)->recordApprovedSickDays($this->w['eEmp'], 2026, 7, BalancePolicy::first());
    $preview = $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body);
    expect($preview['sick_earned_days'])->toBe('3.500000000000')->and($preview['sick_liability_days'])->toBe('0.875000000000')
        ->and($preview['annual_payable_days'])->toBe('4.625000000000')->and($preview['sick_payroll_deduction_days'])->toBe('0.000000000000')
        ->and($preview['excluded'])->not->toContain('sick_termination_policy_unconfirmed');
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    $count = BalanceMovement::count();
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    expect(BalanceMovement::count())->toBe($count)->and(BalanceMovement::where('kind', 'sick_annual_settlement')->sole()->amount)->toBe('-0.875000000000');
});
