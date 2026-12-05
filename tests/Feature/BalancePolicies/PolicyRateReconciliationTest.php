<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01']);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $this->preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->svc = app(BalanceAccountingService::class);
    $this->svc->grantDue($this->w['eEmp'], '2026-01-01');
    $this->allocation = $this->svc->allocation($this->w['eEmp'], 2026);
});
test('D31 a later rate version previews only the covered difference and posts a permanent retry-safe correction', function () {
    $this->policy->update(['effective_to' => '2026-06-30']);
    $rules = $this->policy->rules;
    $rules['annual_standard_days'] = '24';
    BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => '2026-07-01', 'rules' => $rules]);
    $preview = $this->svc->reconcileRates($this->w['eEmp'], '2026-07-01');
    expect($preview['rows'])->toHaveCount(1)->and($preview['rows'][0]['amount'])->toBe('1.500000000000')->and($this->allocation->fresh()->allocated_days)->toBe('21.000000000000');
    expect(fn () => $this->svc->grantDue($this->w['eEmp'], '2026-07-01'))->toThrow(HttpException::class);
    $this->svc->reconcileRates($this->w['eEmp'], '2026-07-01', true, $this->w['hr'], 'Reviewed effective rate difference only');
    expect($this->allocation->fresh()->allocated_days)->toBe('22.500000000000')->and($this->svc->reconcileRates($this->w['eEmp'], '2026-07-01')['rows'])->toBe([]);
    $this->svc->grantDue($this->w['eEmp'], '2026-07-01');
    expect(BalanceMovement::where('kind', 'annual_grant')->count())->toBe(1)->and(BalanceMovement::where('kind', 'policy_rate_adjustment')->count())->toBe(1);
});
test('D31 retrospective reduction keeps original usage and employee corrections are forbidden', function () {
    $this->allocation->update(['used_days' => '13']);
    $this->policy->update(['effective_to' => '2026-06-30']);
    $rules = $this->policy->rules;
    $rules['annual_standard_days'] = '18';
    BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => '2026-07-01', 'rules' => $rules]);
    expect(fn () => $this->svc->reconcileRates($this->w['eEmp'], '2026-12-01', true, $this->w['emp'], 'Unauthorized correction'))->toThrow(HttpException::class);
    $this->svc->reconcileRates($this->w['eEmp'], '2026-12-01', true, $this->w['hr'], 'Reviewed reduced entitlement from July');
    expect($this->allocation->fresh()->allocated_days)->toBe('19.500000000000')->and($this->allocation->fresh()->used_days)->toBe('13.000000000000')->and(BalanceMovement::where('kind', 'annual_grant')->sole()->amount)->toBe('21.000000000000');
});

test('D31 an ended policy requires a reviewed unearned advance reversal with no duplicate correction', function () {
    $this->policy->update(['effective_to' => '2026-06-30']);
    $result = $this->svc->reconcileRates($this->w['eEmp'], '2026-07-01');
    expect($result['rows'])->toHaveCount(1)->and($result['rows'][0]['amount'])->toBe('-10.500000000000');
    $this->svc->reconcileRates($this->w['eEmp'], '2026-07-01', true, $this->w['hr'], 'Reviewed unearned advance after policy end');
    expect($this->allocation->fresh()->allocated_days)->toBe('10.500000000000')->and($this->svc->reconcileRates($this->w['eEmp'], '2026-07-01')['rows'])->toBe([]);
});

test('D30 a known future hourly transition limits the initial advance to eligible monthly service', function () {
    $employee = lc_emp($this->w['c'], ['hire_date' => '2020-01-01']);
    app(TenantContext::class)->set($this->w['c']);
    DB::table('employee_work_settings')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'employee_id' => $employee->id, 'payment_basis' => 'hourly', 'effective_from' => '2026-07-01', 'created_by' => $this->w['hr']->id]);
    $this->svc->grantDue($employee, '2026-01-01');
    expect($this->svc->allocation($employee, 2026)->allocated_days)->toBe('10.500000000000')->and($this->svc->grantDue($employee, '2026-07-01'))->toBe([]);
});

test('D30 a later hourly transition previews and reverses only unearned monthly coverage while preserving usage', function () {
    $employee = $this->w['eEmp'];
    $this->allocation->update(['used_days' => '13']);
    DB::table('employee_work_settings')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'employee_id' => $employee->id, 'payment_basis' => 'hourly', 'effective_from' => '2026-07-01', 'created_by' => $this->w['hr']->id]);
    expect($this->svc->reconcileRates($employee, '2026-06-01')['rows'])->toBe([]);
    $preview = $this->svc->reconcileRates($employee, '2026-07-01');
    expect($preview['rows'][0]['amount'])->toBe('-10.500000000000')->and($preview['rows'][0]['payment_basis'])->toBe('hourly');
    expect(fn () => $this->svc->grantDue($employee, '2026-07-01'))->toThrow(HttpException::class);
    $this->svc->reconcileRates($employee, '2026-07-01', true, $this->w['hr'], 'Reviewed monthly-to-hourly advance correction');
    expect($this->allocation->fresh()->allocated_days)->toBe('10.500000000000')->and($this->allocation->fresh()->used_days)->toBe('13.000000000000')->and($this->svc->grantDue($employee, '2026-07-01'))->toBe([]);
});
