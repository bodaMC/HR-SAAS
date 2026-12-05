<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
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

// R07: the diagnostic fixture recorded a non-earning interval October-December 2025 and extended it through June
// 2026. The record changed but the 2026 grant stayed at 21 instead of 10.5, because the affected years were bounded
// by the old end. The reconciliation window must be the union of the old and new spans.

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = ['entitlement_non_earning_statuses' => ['on_leave']] + config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->acc = app(BalanceAccountingService::class);
    $this->svc = app(EmployeeStatusIntervalService::class);
    $this->allocated = function () {
        app(TenantContext::class)->set($this->w['c']);

        return $this->acc->allocation($this->w['eEmp'], 2026)->fresh()->allocated_days;
    };
});

test('R07 extending a 2025 interval into 2026 reconciles the 2026 grant exactly once', function () {
    $this->acc->grantDue($this->w['eEmp'], '2026-12-31');
    expect(($this->allocated)())->toBe('21.000000000000');

    $recorded = $this->svc->record($this->w['hr'], $this->w['eEmp'], 'on_leave', '2025-10-01', '2025-12-31', 'Approved unpaid leave', true);
    expect(($this->allocated)())->toBe('21.000000000000');

    $preview = $this->svc->change($this->w['hr'], $recorded['interval']['id'], '2026-06-30', false, 'Leave extended into the next year', false);
    expect($preview['preview'])->toBeTrue()
        ->and($preview['reconciliation'])->not->toBeEmpty()
        ->and($preview['can_apply'])->toBeTrue();
    // Preview wrote nothing.
    app(TenantContext::class)->set($this->w['c']);
    expect(($this->allocated)())->toBe('21.000000000000');

    $done = $this->svc->change($this->w['hr'], $recorded['interval']['id'], '2026-06-30', false, 'Leave extended into the next year', true);
    expect($done['preview'])->toBeFalse();
    expect(($this->allocated)())->toBe('10.500000000000');
    $adjustment = BalanceMovement::where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eEmp']->id)
        ->where('kind', 'policy_rate_adjustment')->sole();
    expect($adjustment->amount)->toBe('-10.500000000000')
        ->and($adjustment->covered_from->toDateString())->toBe('2026-01-01')
        ->and($adjustment->covered_to->toDateString())->toBe('2026-06-30');

    // A repeated reconciliation posts nothing more.
    $this->acc->reconcileRates($this->w['eEmp'], '2026-12-31', true, $this->w['hr'], 'Repeat reconciliation check');
    expect(($this->allocated)())->toBe('10.500000000000');
});

// V6 (V5-05): imported opening history makes the year affected even when no evidenced grant exists. The interval is
// recorded and the unquantified impact becomes a persistent review item; nothing is adjusted or guessed.

function v505_opening_only($test, $employee, string $days = '21.000000000000'): BalanceMovement
{
    app(TenantContext::class)->set($test->w['c']);
    $allocation = $test->acc->allocation($employee, 2026);
    $allocation->update(['allocated_days' => $days]);

    return BalanceMovement::create(['company_id' => $test->w['c']->id, 'employee_id' => $employee->id, 'leave_allocation_id' => $allocation->id,
        'balance_policy_id' => $test->policy->id,
        'source_key' => 'opening:'.$employee->id.':2026', 'kind' => 'opening_balance', 'bucket' => 'annual', 'unit' => 'days',
        'amount' => $days, 'effective_date' => '2026-01-01', 'covered_from' => '2026-01-01', 'covered_to' => '2026-12-31', 'metadata' => ['year' => 2026]]);
}

test('V5-05 a status interval over opening-only imported history records the interval and raises a persistent review item', function () {
    $emp = lc_emp($this->w['c'], ['hire_date' => '2020-01-01']);
    v505_opening_only($this, $emp);

    $preview = $this->svc->record($this->w['hr'], $emp, 'on_leave', '2026-12-01', '2026-12-31', 'Approved unpaid leave', false);
    expect($preview['preview'])->toBeTrue()
        ->and($preview['reconciliation'])->toBe([])
        ->and($preview['requires_review'])->toHaveCount(1)
        ->and($preview['requires_review'][0]['reason'])->toBe('opening_only_history')
        ->and($preview['requires_review'][0]['imported_days'])->toBe('21.000000000000')
        ->and($preview['can_apply'])->toBeTrue();
    app(TenantContext::class)->set($this->w['c']);
    expect(EmployeeStatusInterval::withoutGlobalScopes()->count())->toBe(0)
        ->and(BalanceReviewItem::where('kind', 'status_interval_opening_history_review')->count())->toBe(0);

    $done = $this->svc->record($this->w['hr'], $emp, 'on_leave', '2026-12-01', '2026-12-31', 'Approved unpaid leave', true);
    expect($done['preview'])->toBeFalse()->and($done['review_item_ids'])->toHaveCount(1);
    app(TenantContext::class)->set($this->w['c']);
    expect(EmployeeStatusInterval::withoutGlobalScopes()->count())->toBe(1);
    $item = BalanceReviewItem::where('kind', 'status_interval_opening_history_review')->sole();
    expect($item->status)->toBe('open')->and($item->employee_id)->toBe($emp->id)->and($item->year)->toBe(2026)
        ->and($item->detail['interval_id'])->toBe($done['interval']['id'])
        ->and($item->detail['affected_from'])->toBe('2026-12-01');
    expect(BalanceMovement::where('employee_id', $emp->id)->where('kind', 'policy_rate_adjustment')->count())->toBe(0)
        ->and($this->acc->allocation($emp, 2026)->fresh()->allocated_days)->toBe('21.000000000000');
});

test('V5-05 mixed history still reconciles the evidenced grant exactly, keeps the imported days under review and rolls back a blocked change', function () {
    $this->acc->grantDue($this->w['eEmp'], '2026-12-31');
    app(TenantContext::class)->set($this->w['c']);
    v505_opening_only($this, $this->w['eEmp'], '5.000000000000');
    // The 2025 interval alone touches no year with imported history; extending it into 2026 does.
    $recorded = $this->svc->record($this->w['hr'], $this->w['eEmp'], 'on_leave', '2025-10-01', '2025-12-31', 'Approved unpaid leave', true);
    expect($recorded['requires_review'])->toBe([]);

    $preview = $this->svc->change($this->w['hr'], $recorded['interval']['id'], '2026-06-30', false, 'Leave extended into the next year', false);
    expect($preview['preview'])->toBeTrue()->and($preview['reconciliation'])->not->toBeEmpty()
        ->and($preview['requires_review'][0]['reason'])->toBe('imported_opening_days_unquantified')
        ->and($preview['can_apply'])->toBeTrue();
    $done = $this->svc->change($this->w['hr'], $recorded['interval']['id'], '2026-06-30', false, 'Leave extended into the next year', true);
    expect($done['preview'])->toBeFalse();
    app(TenantContext::class)->set($this->w['c']);
    $adjustment = BalanceMovement::where('employee_id', $this->w['eEmp']->id)->where('kind', 'policy_rate_adjustment')->sole();
    expect($adjustment->amount)->toBe('-10.500000000000')
        ->and(BalanceReviewItem::where('kind', 'status_interval_opening_history_review')->where('status', 'open')->count())->toBe(1);

    BalanceMovement::create(['company_id' => $this->w['c']->id, 'employee_id' => $this->w['eEmp']->id, 'source_key' => 'termination:marker',
        'kind' => 'end_service_marker', 'bucket' => 'annual', 'unit' => 'days', 'amount' => '0', 'effective_date' => '2026-12-31', 'metadata' => ['year' => 2026]]);
    $items = BalanceReviewItem::where('kind', 'status_interval_opening_history_review')->count();
    $adjustments = BalanceMovement::where('employee_id', $this->w['eEmp']->id)->where('kind', 'policy_rate_adjustment')->count();
    $before = EmployeeStatusInterval::withoutGlobalScopes()->whereKey($recorded['interval']['id'])->sole()->effective_to?->toDateString();
    expect(fn () => $this->svc->change($this->w['hr'], $recorded['interval']['id'], '2026-09-30', false, 'Leave shortened after review', true))->toThrow(HttpException::class);
    app(TenantContext::class)->set($this->w['c']);
    expect(EmployeeStatusInterval::withoutGlobalScopes()->whereKey($recorded['interval']['id'])->sole()->effective_to?->toDateString())->toBe($before)
        ->and(BalanceMovement::where('employee_id', $this->w['eEmp']->id)->where('kind', 'policy_rate_adjustment')->count())->toBe($adjustments)
        ->and(BalanceReviewItem::where('kind', 'status_interval_opening_history_review')->count())->toBe($items);
});

test('V5-05 the status-interval review item closes only through a structured outcome tied to its allocation and period', function () {
    $emp = lc_emp($this->w['c'], ['hire_date' => '2020-01-01']);
    v505_opening_only($this, $emp);
    $this->svc->record($this->w['hr'], $emp, 'on_leave', '2026-12-01', '2026-12-31', 'Approved unpaid leave', true);
    app(TenantContext::class)->set($this->w['c']);
    $item = BalanceReviewItem::where('kind', 'status_interval_opening_history_review')->sole();
    $allocation = $this->acc->allocation($emp, 2026);
    $url = "/api/v1/balances/review-items/{$item->id}/resolve";
    $body = ['outcome' => 'verified_unaffected', 'allocation_id' => $allocation->id, 'verified_allocation_days' => '21.000000000000',
        'affected_from' => '2026-12-01', 'affected_to' => '2026-12-31', 'evidence' => 'HR file ok'];

    lc_call($this, $this->w['hrT'], 'POST', $url, ['evidence' => 'Reviewed with the HR file and nothing is outstanding'])->assertStatus(422);
    lc_call($this, $this->w['hrT'], 'POST', $url, ['verified_allocation_days' => '20.000000000000'] + $body)->assertStatus(422);
    lc_call($this, $this->w['hrT'], 'POST', $url, ['affected_from' => '2026-12-02'] + $body)->assertStatus(422);
    lc_call($this, $this->w['empT'], 'POST', $url, $body)->assertForbidden();
    app(TenantContext::class)->set($this->w['c']);
    expect($item->fresh()->status)->toBe('open');
    lc_call($this, $this->w['hrT'], 'POST', $url, $body)->assertOk()->assertJsonPath('data.status', 'resolved');
    app(TenantContext::class)->set($this->w['c']);
    expect($this->acc->allocation($emp, 2026)->fresh()->allocated_days)->toBe('21.000000000000');
});
