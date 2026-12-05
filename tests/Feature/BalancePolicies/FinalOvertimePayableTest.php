<?php

use App\Enums\EmploymentStatus;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveType;
use App\Models\OvertimeTimeBalance;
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

// R08/D15: the diagnostic fixture confirmed a termination with 120 available approved-unpaid overtime minutes and
// finalized with no overtime payable plus an obsolete "policy unconfirmed" exclusion. Approved unpaid and
// unconsumed overtime is a time-unit final payable that finance alone values.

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
    $this->allocation->update(['used_days' => '5']);
    $this->w['eEmp']->update(['employment_status' => EmploymentStatus::Terminated, 'termination_date' => '2026-06-30']);
    $this->svc = app(BalanceExitService::class);
    $this->body = ['last_day' => '2026-06-30', 'reason' => 'Reviewed synthetic final service accounting', 'source_key' => (string) Str::uuid()];
});

test('R08 120 approved unpaid overtime minutes become a final payable exactly once', function () {
    app(TenantContext::class)->set($this->w['c']);
    OvertimeTimeBalance::create(['employee_id' => $this->w['eEmp']->id, 'earned_minutes' => 180, 'used_minutes' => 60, 'pending_minutes' => 0]);

    $preview = $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body);
    expect($preview['overtime_payable_minutes'])->toBe('120')
        ->and($preview['excluded'])->not->toContain('overtime_termination_policy_unconfirmed')
        ->and($preview['blocked'])->toBe([]);

    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    $obligation = BalanceMovement::where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eEmp']->id)
        ->where('kind', 'end_service_obligation')->where('bucket', 'overtime_payable')->sole();
    expect($obligation->amount)->toBe('120.000000000000')->and($obligation->unit)->toBe('minutes');

    // A retry, and a new source key for the same unchanged state, never duplicate the payable.
    $count = BalanceMovement::count();
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], array_replace($this->body, ['source_key' => (string) Str::uuid(), 'confirm' => true]));
    expect(BalanceMovement::count())->toBe($count)
        ->and(BalanceMovement::where('bucket', 'overtime_payable')->sum('amount'))->toEqual(120);
});

test('R08 consumed overtime is not paid twice and a pending reservation blocks the contract', function () {
    app(TenantContext::class)->set($this->w['c']);
    $overtime = OvertimeTimeBalance::create(['employee_id' => $this->w['eEmp']->id, 'earned_minutes' => 180, 'used_minutes' => 180, 'pending_minutes' => 0]);
    expect($this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body)['overtime_payable_minutes'])->toBe('0');

    $overtime->update(['used_minutes' => 150, 'pending_minutes' => 30]);
    $blocked = $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body);
    expect($blocked['blocked'])->toContain('pending_overtime_reservations');
    expect(fn () => $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceMovement::where('kind', 'end_service_marker')->count())->toBe(0);
});

test('R08 the D15 June example keeps its annual, sick and payable figures alongside the overtime payable', function () {
    LeaveType::create(['code' => 'SICK', 'name' => 'Sick']);
    BalancePolicy::first()->update(['rules' => array_replace(BalancePolicy::first()->rules, ['sick_settlement_order' => 'before_carryover'])]);
    app(SickLeaveService::class)->recordApprovedSickDays($this->w['eEmp'], 2026, 7, BalancePolicy::first());
    OvertimeTimeBalance::create(['employee_id' => $this->w['eEmp']->id, 'earned_minutes' => 120, 'used_minutes' => 0, 'pending_minutes' => 0]);

    $preview = $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body);
    expect($preview['sick_earned_days'])->toBe('3.500000000000')
        ->and($preview['sick_liability_days'])->toBe('0.875000000000')
        ->and($preview['annual_payable_days'])->toBe('4.625000000000')
        ->and($preview['overtime_payable_minutes'])->toBe('120');
});
