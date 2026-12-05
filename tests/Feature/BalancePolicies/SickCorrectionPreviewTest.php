<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Models\SickLeaveTracker;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\SickLeaveService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->year = (int) now()->year - 1;
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => $this->year.'-01-01', 'rules' => $rules]);
    $accounting = app(BalanceAccountingService::class);
    $accounting->grantDue($this->w['eEmp'], $this->year.'-12-31');
    $accounting->postAnnual($this->w['eEmp'], $this->year, 'used_days', '1', 'r12-legacy-used', 'opening_adjustment', $this->year.'-12-31', $this->policy);
    $this->tracker = SickLeaveTracker::updateOrCreate(['employee_id' => $this->w['eEmp']->id, 'year' => $this->year], ['used_sick_days' => 1, 'total_penalty_deduction_days' => '1']);
    $this->tracker->forceFill(['balance_policy_id' => $this->policy->id])->save();
    BalanceMovement::create(['employee_id' => $this->w['eEmp']->id, 'balance_policy_id' => $this->policy->id, 'source_key' => 'import:r12:sick-settled', 'kind' => 'opening_sick_settlement', 'bucket' => 'sick', 'unit' => 'days', 'amount' => '2',
        'effective_date' => $this->year.'-12-31', 'metadata' => ['tracker_id' => $this->tracker->id, 'year' => $this->year]]);
    $this->svc = app(SickLeaveService::class);
    $this->body = ['year' => $this->year, 'annual_restore_days' => '0.4', 'payroll_reverse_days' => '0.6', 'evidence' => 'Payroll statement and HR memo 2025-12'];
});

test('V7 sick preview covers chained carryover and rejects a changed destination policy cap', function () {
    $employee = lc_emp($this->w['c'], ['hire_date' => '2020-01-01', 'termination_date' => null]);
    app(TenantContext::class)->set($this->w['c']);
    $year = $this->year - 2;
    $this->policy->update(['effective_from' => "$year-01-01"]);
    $accounting = app(BalanceAccountingService::class);
    $accounting->grantDue($employee, "$year-12-31");
    $accounting->postAnnual($employee, $year, 'used_days', '1', 'v7-chain-usage', 'opening_adjustment', "$year-12-31", $this->policy);
    $accounting->carryover($employee, $year, notify: false);
    $accounting->grantDue($employee, ($year + 1).'-12-31');
    $accounting->carryover($employee, $year + 1, notify: false);
    $tracker = SickLeaveTracker::updateOrCreate(['employee_id' => $employee->id, 'year' => $year], ['used_sick_days' => 1, 'total_penalty_deduction_days' => '1']);
    $tracker->forceFill(['balance_policy_id' => $this->policy->id])->save();
    BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $this->policy->id, 'source_key' => 'v7-chain-opening',
        'kind' => 'opening_sick_settlement', 'bucket' => 'sick', 'unit' => 'days', 'amount' => '2', 'effective_date' => "$year-12-31",
        'metadata' => ['tracker_id' => $tracker->id, 'year' => $year]]);

    $body = ['employee_id' => $employee->id, 'year' => $year] + $this->body;
    $correct = fn (array $data) => lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/sick-settlement-corrections', $data);
    $preview = $correct($body)->assertOk()->json('data');
    app(TenantContext::class)->set($this->w['c']);
    $rules = $this->policy->rules;
    $rules['annual_carry_limit_days'] = 10;
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/work-policies/balance/presets/{$preset->id}/apply",
        ['effective_from' => $this->year.'-01-01', 'reason' => 'Reviewed destination cap', 'retrospective' => true, 'confirm' => true])->assertOk();
    $correct($body + ['confirm' => true, 'preview_fingerprint' => $preview['preview_fingerprint']])->assertConflict();

    app(TenantContext::class)->set($this->w['c']);
    expect($accounting->allocation($employee, $year + 2)->carried_over_days)->toBe('41.000000000000')
        ->and($preview['affected_years'][1]['annual']['after']['carried_over_days'])->toBe('20.400000000000')
        ->and($preview['affected_years'][2]['annual']['after']['carried_over_days'])->toBe('41.400000000000');
    $fresh = $correct($body)->assertOk()->json('data');
    expect($fresh['affected_years'][2]['annual']['after']['carried_over_days'])->toBe('10.000000000000');
    $correct($body + ['confirm' => true, 'preview_fingerprint' => $fresh['preview_fingerprint']])->assertOk()->assertJsonPath('data.applied', true);
    app(TenantContext::class)->set($this->w['c']);
    expect($accounting->allocation($employee, $year + 2)->carried_over_days)->toBe('10.000000000000');
});

test('R12 the correction previews the exact consequences and writes nothing, then confirms once against that state', function () {
    $before = BalanceMovement::withoutGlobalScopes()->count();
    $preview = $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr']);
    expect($preview['preview'])->toBeTrue()->and($preview['applied'])->toBeFalse()
        ->and($preview['settled_days'])->toBe('2.000000000000')->and($preview['excess_days'])->toBe('1.000000000000')
        ->and($preview['annual_restore_days'])->toBe('0.4')->and($preview['payroll_reverse_days'])->toBe('0.6')
        ->and($preview['carryover_year'])->toBe($this->year + 1)
        ->and(strlen($preview['preview_fingerprint']))->toBe(32)
        ->and(BalanceMovement::withoutGlobalScopes()->count())->toBe($before)
        ->and(BalanceReviewItem::withoutGlobalScopes()->where('kind', 'legacy_sick_settlement_correction')->count())->toBe(0);

    // A stale or missing fingerprint cannot post anything.
    expect(fn () => $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr'], true, '00000000000000000000000000000000'))->toThrow(HttpException::class);
    expect(BalanceMovement::withoutGlobalScopes()->where('kind', 'sick_settlement_reversal')->count())->toBe(0);

    $done = $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr'], true, $preview['preview_fingerprint']);
    expect($done['applied'])->toBeTrue()->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'sick_payroll_reversal')->count())->toBe(1);
    // A repeat confirmation cannot collect twice: the over-settled amount is gone.
    $again = $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr'], true, $preview['preview_fingerprint']);
    expect($again['applied'])->toBeFalse()->and($again['reason'])->toBe('nothing_to_correct')
        ->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'sick_payroll_reversal')->count())->toBe(1);
});

test('R12 the API preview never posts and a direct confirm without the preview state is refused', function () {
    $before = BalanceMovement::withoutGlobalScopes()->count();
    $preview = lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/sick-settlement-corrections', $this->body + ['employee_id' => $this->w['eEmp']->id])->assertOk()->json('data');
    expect($preview['preview'])->toBeTrue()->and($preview['applied'])->toBeFalse()
        ->and(BalanceMovement::withoutGlobalScopes()->count())->toBe($before);

    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/sick-settlement-corrections', $this->body + ['employee_id' => $this->w['eEmp']->id, 'confirm' => true])->assertStatus(409);
    expect(BalanceMovement::withoutGlobalScopes()->count())->toBe($before);

    $applied = lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/sick-settlement-corrections', $this->body + ['employee_id' => $this->w['eEmp']->id, 'confirm' => true, 'preview_fingerprint' => $preview['preview_fingerprint']])->assertOk()->json('data');
    expect($applied['applied'])->toBeTrue()->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'sick_payroll_reversal')->count())->toBe(1);
});

// V6 (V5-06): the preview must state the exact before/after annual balance, payroll time, settlement and carryover
// consequences, and the confirmation must be bound to every value those amounts depend on.

test('V5-06 the correction preview states the exact annual, payroll and settlement consequences without writing anything', function () {
    $before = BalanceMovement::withoutGlobalScopes()->count();
    $preview = $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr']);
    expect($preview['preview'])->toBeTrue()->and($preview['can_apply'])->toBeTrue()->and($preview['blocks'])->toBe([])
        ->and($preview['closed_year'])->toBeTrue()
        ->and($preview['annual']['before']['allocated_days'])->toBe('21.000000000000')
        ->and($preview['annual']['before']['used_days'])->toBe('1.000000000000')
        ->and($preview['annual']['before']['remaining_days'])->toBe('20.000000000000')
        ->and($preview['annual']['after']['used_days'])->toBe('0.600000000000')
        ->and($preview['annual']['after']['remaining_days'])->toBe('20.400000000000')
        ->and($preview['payroll']['period'])->toBe($this->year.'-12')
        ->and($preview['payroll']['reversed_days'])->toBe('0.6')
        ->and($preview['payroll']['settlement_obligation_days'])->toBe('0.000000000000')
        ->and($preview['settlement']['liability'])->toBe('0.000000000000')
        ->and($preview['carryover_year'])->toBe($this->year + 1);
    expect(BalanceMovement::withoutGlobalScopes()->count())->toBe($before)
        ->and(BalanceReviewItem::withoutGlobalScopes()->where('kind', 'legacy_sick_settlement_correction')->count())->toBe(0)
        ->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'sick_year_end_settlement')->count())->toBe(0);

    $done = $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr'], true, $preview['preview_fingerprint']);
    expect($done['applied'])->toBeTrue()
        ->and($done['consequences']['annual']['used_days'])->toBe($preview['annual']['after']['used_days'])
        ->and($done['consequences']['annual']['remaining_days'])->toBe($preview['annual']['after']['remaining_days'])
        ->and($done['consequences']['settlement']['liability'])->toBe('0.000000000000');
});

test('V5-06 a change to the annual balance between preview and confirmation is refused and needs a refreshed preview', function () {
    $preview = $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr']);
    app(TenantContext::class)->set($this->w['c']);
    app(BalanceAccountingService::class)->postAnnual($this->w['eEmp'], $this->year, 'allocated_days', '10', 'v506-probe', 'manual_adjustment', $this->year.'-06-01', $this->policy);
    expect(fn () => $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr'], true, $preview['preview_fingerprint']))
        ->toThrow(HttpException::class);
    expect(BalanceMovement::withoutGlobalScopes()->where('kind', 'sick_payroll_reversal')->count())->toBe(0);

    $fresh = $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr']);
    expect($fresh['preview_fingerprint'])->not->toBe($preview['preview_fingerprint'])
        ->and($fresh['annual']['before']['allocated_days'])->toBe('31.000000000000')
        ->and($fresh['annual']['before']['remaining_days'])->toBe('30.000000000000');

    $done = $this->svc->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr'], true, $fresh['preview_fingerprint']);
    expect($done['applied'])->toBeTrue()
        ->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'sick_payroll_reversal')->count())->toBe(1);
});
