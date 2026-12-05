<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\EmployeeStatusInterval;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\EmployeeStatusIntervalService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->year = (int) now()->year;
    $this->w['eEmp']->update(['hire_date' => '2020-01-01']);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = ['entitlement_non_earning_statuses' => ['on_leave']] + config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => $this->year.'-01-01', 'rules' => $rules]);
    $this->acc = app(BalanceAccountingService::class);
    $this->svc = app(EmployeeStatusIntervalService::class);
    $this->allocated = fn () => app(TenantContext::class)->set($this->w['c']) ?? $this->acc->allocation($this->w['eEmp'], $this->year)->allocated_days;
});

test('D04 current status alone never reduces entitlement, and grants for a recorded interval are skipped or reconciled exactly', function () {
    // A current non-earning status without any effective-dated interval changes nothing.
    $this->w['eEmp']->forceFill(['employment_status' => 'on_leave'])->save();
    $this->acc->grantDue($this->w['eEmp'], now()->toDateString());
    expect(($this->allocated)())->toBe('21.000000000000');

    $from = $this->year.'-03-01';
    $to = $this->year.'-04-30';
    $preview = $this->svc->record($this->w['hr'], $this->w['eEmp'], 'on_leave', $from, $to, 'Approved unpaid leave period', false);
    expect($preview['preview'])->toBeTrue()->and($preview['can_apply'])->toBeTrue()->and($preview['reconciliation'])->not->toBeEmpty();
    expect(EmployeeStatusInterval::count())->toBe(0)->and(($this->allocated)())->toBe('21.000000000000');

    $done = $this->svc->record($this->w['hr'], $this->w['eEmp'], 'on_leave', $from, $to, 'Approved unpaid leave period', true);
    expect(($this->allocated)())->toBe('17.500000000000')
        ->and(BalanceMovement::where('kind', 'annual_grant')->count())->toBe(1)
        ->and(BalanceMovement::where('kind', 'policy_rate_adjustment')->exists())->toBeTrue();
    // Overlap is refused; a retry of reconciliation is a no-op.
    expect(fn () => $this->svc->record($this->w['hr'], $this->w['eEmp'], 'suspended', $this->year.'-04-15', null, 'Overlapping record attempt', true))->toThrow(HttpException::class);
    $this->acc->reconcileRates($this->w['eEmp'], now()->toDateString(), true, $this->w['hr'], 'Repeat reconciliation check');
    expect(($this->allocated)())->toBe('17.500000000000');

    // Ending the interval earlier resumes entitlement for April through a compensating entry.
    $id = $done['interval']['id'];
    $this->svc->change($this->w['hr'], $id, $this->year.'-03-31', false, 'Returned to work on April 1', true);
    expect(($this->allocated)())->toBe('19.250000000000');
    // Voiding a wrong record restores the rest. The row is kept.
    $this->svc->change($this->w['hr'], $id, null, true, 'Recorded in error', true);
    expect(($this->allocated)())->toBe('21.000000000000')->and(EmployeeStatusInterval::whereNotNull('voided_at')->count())->toBe(1);
});

test('D04 an interval is not non-earning unless the tenant rule lists its status, and only HR may record one', function () {
    $this->acc->grantDue($this->w['eEmp'], now()->toDateString());
    $this->svc->record($this->w['hr'], $this->w['eEmp'], 'suspended', $this->year.'-03-01', $this->year.'-03-31', 'Suspension period recorded', true);
    expect(($this->allocated)())->toBe('21.000000000000');
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/status-intervals', ['employee_id' => $this->w['eEmp']->id, 'status' => 'on_leave', 'effective_from' => $this->year.'-05-01', 'reason' => 'Unauthorized attempt', 'confirm' => true])->assertForbidden();
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/status-intervals', ['employee_id' => $this->w['eEmp']->id, 'status' => 'on_leave', 'effective_from' => $this->year.'-05-01', 'effective_to' => $this->year.'-05-31', 'reason' => 'Authorized HR record', 'confirm' => true])->assertOk();
    expect(($this->allocated)())->toBe('19.250000000000');
});

test('account summary carries the status intervals and the verified qualification with role-gated detail', function () {
    $from = $this->year.'-03-01';
    $done = $this->svc->record($this->w['hr'], $this->w['eEmp'], 'on_leave', $from, $this->year.'-04-30', 'Approved unpaid leave period', true);

    app(BalanceAccountingService::class)->qualify($this->w['eEmp'], $this->w['hr'], ['effective_date' => $this->year.'-01-01', 'kind' => 'insurance', 'verified_years' => 15, 'evidence' => 'Social insurance printout 2020', 'reason' => 'Verified insurance record', 'source_key' => (string) str()->uuid()]);

    $hr = lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances?employee_id='.$this->w['eEmp']->id.'&year='.$this->year)->assertOk();
    $hr->assertJsonPath('status_intervals.0.id', $done['interval']['id'])
        ->assertJsonPath('status_intervals.0.status', 'on_leave')
        ->assertJsonPath('status_intervals.0.effective_from', $from)
        ->assertJsonPath('status_intervals.0.effective_to', $this->year.'-04-30')
        ->assertJsonPath('status_intervals.0.can_change', true)
        ->assertJsonPath('status_intervals.0.reason', 'Approved unpaid leave period')
        ->assertJsonPath('qualification.kind', 'insurance')
        ->assertJsonPath('qualification.effective_date', $this->year.'-01-01')
        ->assertJsonPath('qualification.verified_years', 15)
        ->assertJsonPath('qualification.evidence', 'Social insurance printout 2020');

    $own = lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances?year='.$this->year)->assertOk();
    $own->assertJsonPath('qualification.kind', 'insurance')
        ->assertJsonPath('qualification.evidence', null)
        ->assertJsonPath('status_intervals.0.can_change', false)
        ->assertJsonPath('status_intervals.0.reason', null);
});
