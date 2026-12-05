<?php

use App\Models\AuditLog;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

/*
 * These fixtures are anchored to one calendar day: the policy is ended on 2026-12-04 and the following period starts
 * on 2026-12-05. They passed on the day they were written and started failing once the clock moved past them, while
 * the behaviour under test had not changed. Pinning the clock keeps the file stating its own day instead of depending
 * on the day the suite happens to run; no assertion is changed.
 */
beforeEach(function () {
    \Illuminate\Support\Carbon::setTestNow('2026-12-04 09:00:00');
});
afterEach(function () {
    \Illuminate\Support\Carbon::setTestNow();
});

// R03: the diagnostic fixture granted a full 21-day advance, ended the policy on 3 December and, on 4 December,
// found an unapplied -1.580645161290 days while the end operation had reported no reconciliation required and
// raised no item. Ending a version must quantify advances that now reach past its end and compensate them exactly
// once (or block).

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $base = config('balance_presets.templates.misrconsult.rules');
    $this->preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $base]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => '2026-01-01', 'rules' => $base]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    app(BalanceAccountingService::class)->grantDue($this->w['eEmp'], '2026-12-31');
    app(TenantContext::class)->set($this->w['c']);
    $this->allocation = fn () => LeaveAllocation::where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eEmp']->id)->where('year', 2026)->sole()->fresh();
});

test('V7 an imported-history review requires its exact allocation and posts its own adjustment once', function () {
    [$owner, $ownerToken] = lc_user($this->w['c']);
    $emp = lc_emp($this->w['c'], ['hire_date' => '2020-01-01', 'user_id' => $owner->id]);
    $opening = v504_opening_only($this, $emp);
    r03_end($this, '2026-12-04', true)->assertOk();
    app(TenantContext::class)->set($this->w['c']);
    $item = BalanceReviewItem::where('kind', 'policy_end_opening_history_review')->sole();
    $otherType = LeaveType::create(['code' => 'OTHER', 'name' => 'Other']);
    $other = LeaveAllocation::create(['employee_id' => $emp->id, 'leave_type_id' => $otherType->id, 'year' => 2026, 'allocated_days' => '3']);
    $resolve = fn (array $body) => lc_call($this, $this->w['hrT'], 'POST', "/api/v1/balances/review-items/{$item->id}/resolve", $body);
    $period = ['affected_from' => '2026-12-05', 'affected_to' => '2026-12-31', 'review_occurrence' => $item->occurrences];

    $resolve(['outcome' => 'verified_unaffected', 'allocation_id' => $other->id, 'verified_allocation_days' => '3', 'evidence' => 'HR file ok'] + $period)->assertStatus(422);
    $body = ['outcome' => 'adjusted', 'allocation_id' => $opening->leave_allocation_id, 'adjustment_amount' => '-0.125', 'evidence' => 'Reviewed signed entitlement correction'] + $period;
    $resolve(['affected_to' => '2026-12-28'] + $body)->assertStatus(422);
    $resolve($body)->assertOk()->assertJsonPath('data.status', 'resolved');
    $resolve($body)->assertConflict();

    app(TenantContext::class)->set($this->w['c']);
    $adjustment = BalanceMovement::where('employee_id', $emp->id)->where('kind', 'manual_adjustment')->sole();
    expect($adjustment->metadata['review_item_id'])->toBe($item->id)
        ->and($adjustment->leave_allocation_id)->toBe($opening->leave_allocation_id)
        ->and($adjustment->amount)->toBe('-0.125000000000')
        ->and($adjustment->covered_from->toDateString())->toBe('2026-12-05')
        ->and($adjustment->covered_to->toDateString())->toBe('2026-12-31')
        ->and($opening->fresh()->amount)->toBe('21.000000000000')
        ->and(app(BalanceAccountingService::class)->allocation($emp, 2026)->allocated_days)->toBe('20.875000000000');
    $audit = AuditLog::where('action', 'balance.review_item_resolved')->where('auditable_id', $item->id)->sole();
    expect($audit->new_values['correction_movement_id'])->toBe($adjustment->id)
        ->and($audit->new_values['adjustment_amount'])->toBe('-0.125000000000')
        ->and($audit->new_values['evidence'])->toBe($body['evidence']);
    lc_call($this, $ownerToken, 'GET', '/api/v1/balances?year=2026')->assertOk()->assertDontSee($body['evidence']);
});

test('V7 a blocked dependent carryover rolls back the review adjustment and both audits', function () {
    $emp = lc_emp($this->w['c'], ['hire_date' => '2020-01-01']);
    app(TenantContext::class)->set($this->w['c']);
    $this->policy->update(['effective_from' => '2025-01-01']);
    $accounting = app(BalanceAccountingService::class);
    $opening = $accounting->postAnnual($emp, 2025, 'allocated_days', '21', 'v7-closed-opening', 'opening_balance', '2025-01-01', $this->policy,
        from: '2025-01-01', to: '2025-12-31');
    $accounting->carryover($emp, 2025, notify: false);
    $accounting->postAnnual($emp, 2025, 'pending_days', '1', 'v7-closed-reservation', 'opening_adjustment', '2025-12-01', $this->policy);
    $record = lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/status-intervals', ['employee_id' => $emp->id, 'status' => 'on_leave',
        'effective_from' => '2025-12-01', 'effective_to' => '2025-12-31', 'reason' => 'Reviewed historical status interval', 'confirm' => true])->assertOk();
    app(TenantContext::class)->set($this->w['c']);
    $id = $record->json('data.review_item_ids.0');
    $item = BalanceReviewItem::findOrFail($id);
    $auditCount = AuditLog::count();
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/balances/review-items/$id/resolve", ['outcome' => 'adjusted',
        'allocation_id' => $opening->leave_allocation_id, 'adjustment_amount' => '0.5', 'evidence' => 'Authorized historical entitlement correction',
        'review_occurrence' => $item->occurrences, 'affected_from' => '2025-12-01', 'affected_to' => '2025-12-31'])->assertConflict();
    app(TenantContext::class)->set($this->w['c']);
    expect($item->fresh()->status)->toBe('open')
        ->and($accounting->allocation($emp, 2025)->allocated_days)->toBe('21.000000000000')
        ->and(BalanceMovement::where('employee_id', $emp->id)->where('kind', 'manual_adjustment')->count())->toBe(0)
        ->and(AuditLog::count())->toBe($auditCount);
});

function r03_end($test, string $effectiveTo, bool $confirm)
{
    return lc_call($test, $test->w['hrT'], 'POST', "/api/v1/work-policies/balance/versions/{$test->policy->id}/end",
        ['effective_to' => $effectiveTo, 'reason' => 'Synthetic reviewed policy end', 'confirm' => $confirm, 'acknowledge_coverage_gap' => true]);
}

test('R03 ending a policy quantifies the advance that reaches past the end and compensates it exactly once', function () {
    expect(($this->allocation)()->allocated_days)->toBe('21.000000000000');

    $preview = r03_end($this, '2026-12-04', false)->assertOk()->json('data');
    expect($preview['preview'])->toBeTrue()
        ->and($preview['advance_reconciliation']['employee_years'])->toBe(1)
        ->and($preview['advance_reconciliation']['adjustments'])->toBe(1)
        ->and($preview['balance_reconciliation_required'])->toBeTrue();
    // The preview writes nothing.
    app(TenantContext::class)->set($this->w['c']);
    expect($this->policy->fresh()->effective_to)->toBeNull()
        ->and(($this->allocation)()->allocated_days)->toBe('21.000000000000')
        ->and(BalanceMovement::where('employee_id', $this->w['eEmp']->id)->where('kind', 'policy_rate_adjustment')->count())->toBe(0);

    $result = r03_end($this, '2026-12-04', true)->assertOk()->json('data');
    expect($result['balance_reconciliation_required'])->toBeTrue()
        ->and($result['advance_reconciliation']['adjustments'])->toBe(1);

    app(TenantContext::class)->set($this->w['c']);
    $adjustment = BalanceMovement::where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eEmp']->id)
        ->where('kind', 'policy_rate_adjustment')->sole();
    // The 21-day advance is reduced by exactly the uncovered remainder of the year.
    expect($adjustment->amount)->toBe('-1.524193548387')
        ->and($adjustment->covered_from->toDateString())->toBe('2026-12-05')
        ->and($adjustment->covered_to->toDateString())->toBe('2026-12-31')
        ->and(($this->allocation)()->allocated_days)->toBe('19.475806451613');

    // A later reconciliation finds nothing outstanding and posts nothing more.
    $again = app(BalanceAccountingService::class)->reconcileRates($this->w['eEmp'], '2026-12-04');
    expect($again['rows'])->toBe([])->and($again['blocked'])->toBe([]);
    expect(BalanceMovement::where('employee_id', $this->w['eEmp']->id)->where('kind', 'policy_rate_adjustment')->count())->toBe(1);
});

test('R03 ending at the advance boundary has nothing to reconcile', function () {
    $result = r03_end($this, '2026-12-31', false)->assertOk()->json('data');
    expect($result['preview'])->toBeTrue()
        ->and($result['advance_reconciliation']['adjustments'])->toBe(0)
        ->and($result['balance_reconciliation_required'])->toBeFalse();
    app(TenantContext::class)->set($this->w['c']);
    expect(($this->allocation)()->allocated_days)->toBe('21.000000000000');
});

// V6 (V5-04): imported opening history carries no evidenced rate. The end must not guess one, must not report the
// year as reconciled, and must still be available to HR: the unquantified impact becomes a persistent review item.

function v504_opening_only($test, $employee, string $days = '21.000000000000', bool $setAllocation = true): BalanceMovement
{
    app(TenantContext::class)->set($test->w['c']);
    $allocation = app(BalanceAccountingService::class)->allocation($employee, 2026);
    if ($setAllocation) {
        $allocation->update(['allocated_days' => $days]);
    }

    return BalanceMovement::create(['company_id' => $test->w['c']->id, 'employee_id' => $employee->id, 'leave_allocation_id' => $allocation->id,
        'balance_policy_id' => $test->policy->id, 'source_key' => 'opening:'.$employee->id.':2026', 'kind' => 'opening_balance',
        'bucket' => 'annual', 'unit' => 'days', 'amount' => $days, 'effective_date' => '2026-01-01',
        'covered_from' => '2026-01-01', 'covered_to' => '2026-12-31', 'metadata' => ['year' => 2026]]);
}

test('V5-04 ending a version over opening-only imported history raises a persistent review item, invents no rate and still ends', function () {
    $emp = lc_emp($this->w['c'], ['hire_date' => '2020-01-01']);
    $opening = v504_opening_only($this, $emp);

    $preview = r03_end($this, '2026-12-04', false)->assertOk()->json('data');
    expect($preview['preview'])->toBeTrue()
        ->and($preview['advance_reconciliation']['employee_years'])->toBe(2)
        ->and($preview['advance_reconciliation']['adjustments'])->toBe(1)
        ->and(collect($preview['review_required'])->pluck('employee_id')->all())->toBe([$emp->id])
        ->and($preview['review_required'][0]['year'])->toBe(2026)
        ->and($preview['review_required'][0]['reason'])->toBe('opening_only_history')
        ->and($preview['review_required'][0]['affected_from'])->toBe('2026-12-05')
        ->and($preview['review_required'][0]['opening_movement_ids'])->toBe([$opening->id])
        ->and($preview['balance_reconciliation_required'])->toBeTrue();
    // The preview writes nothing: no adjustment for the imported days, no item, no policy change.
    app(TenantContext::class)->set($this->w['c']);
    expect($this->policy->fresh()->effective_to)->toBeNull()
        ->and(BalanceMovement::where('employee_id', $emp->id)->where('kind', 'policy_rate_adjustment')->count())->toBe(0)
        ->and(BalanceReviewItem::where('kind', 'policy_end_opening_history_review')->count())->toBe(0);

    $result = r03_end($this, '2026-12-04', true)->assertOk()->json('data');
    expect($result['balance_reconciliation_required'])->toBeTrue()
        ->and($result['review_item_ids'])->toHaveCount(1);

    app(TenantContext::class)->set($this->w['c']);
    // HR may still end the version, and the imported days are untouched.
    expect($this->policy->fresh()->effective_to->toDateString())->toBe('2026-12-04')
        ->and(BalanceMovement::where('employee_id', $emp->id)->where('kind', 'policy_rate_adjustment')->count())->toBe(0)
        ->and(app(BalanceAccountingService::class)->allocation($emp, 2026)->fresh()->allocated_days)->toBe('21.000000000000');
    $item = BalanceReviewItem::where('kind', 'policy_end_opening_history_review')->sole();
    expect($item->status)->toBe('open')
        ->and($item->employee_id)->toBe($emp->id)
        ->and($item->year)->toBe(2026)
        ->and($item->detail['reason'])->toBe('opening_only_history')
        ->and($item->detail['affected_to'])->toBe('2026-12-31');

    // A repeated end does not multiply the item: one subject key, one actionable item.
    r03_end($this, '2026-12-04', true)->assertOk();
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceReviewItem::where('kind', 'policy_end_opening_history_review')->count())->toBe(1);
});

test('V5-04 mixed imported and evidenced history reconciles the known grant exactly and keeps the imported days under review', function () {
    app(TenantContext::class)->set($this->w['c']);
    v504_opening_only($this, $this->w['eEmp'], '5.000000000000', false);

    $preview = r03_end($this, '2026-12-04', false)->assertOk()->json('data');
    expect($preview['advance_reconciliation']['adjustments'])->toBe(1)
        ->and($preview['review_required'])->toHaveCount(1)
        ->and($preview['review_required'][0]['reason'])->toBe('imported_opening_days_unquantified')
        ->and($preview['review_required'][0]['imported_days'])->toBe('5.000000000000');

    r03_end($this, '2026-12-04', true)->assertOk();
    app(TenantContext::class)->set($this->w['c']);
    // The evidenced 21-day advance is still compensated exactly, exactly once.
    $adjustment = BalanceMovement::where('employee_id', $this->w['eEmp']->id)->where('kind', 'policy_rate_adjustment')->sole();
    expect($adjustment->amount)->toBe('-1.524193548387')
        ->and($adjustment->covered_from->toDateString())->toBe('2026-12-05');
    // The imported days are neither adjusted nor declared reconciled.
    expect(BalanceReviewItem::where('kind', 'policy_end_opening_history_review')->where('status', 'open')->count())->toBe(1);
});

test('V5-04 the review item closes only through a structured outcome that addresses this employee, year and period', function () {
    $emp = lc_emp($this->w['c'], ['hire_date' => '2020-01-01']);
    v504_opening_only($this, $emp);
    r03_end($this, '2026-12-04', true)->assertOk();
    app(TenantContext::class)->set($this->w['c']);
    $item = BalanceReviewItem::where('kind', 'policy_end_opening_history_review')->sole();

    $resolve = fn (array $body) => lc_call($this, $this->w['hrT'], 'POST', "/api/v1/balances/review-items/{$item->id}/resolve", $body);
    // A free-text note cannot dismiss it.
    $resolve(['evidence' => 'Reviewed with the HR file and confirmed nothing is outstanding'])->assertStatus(422);
    // An adjustment that predates the review, or belongs to another employee, cannot close it.
    app(TenantContext::class)->set($this->w['c']);
    $unrelated = BalanceMovement::create(['company_id' => $this->w['c']->id, 'employee_id' => $this->w['eEmp']->id, 'balance_policy_id' => $this->policy->id,
        'source_key' => 'unrelated:1', 'kind' => 'manual_adjustment', 'bucket' => 'annual', 'unit' => 'days', 'amount' => '1',
        'effective_date' => '2026-06-01', 'covered_from' => '2026-06-01', 'covered_to' => '2026-06-30', 'metadata' => ['year' => 2026]]);
    $resolve(['outcome' => 'adjusted', 'correction_movement_id' => $unrelated->id])->assertStatus(422);
    // An adjustment of the right employee and year but outside the affected period cannot close it either.
    app(TenantContext::class)->set($this->w['c']);
    $outside = BalanceMovement::create(['company_id' => $this->w['c']->id, 'employee_id' => $emp->id, 'balance_policy_id' => $this->policy->id,
        'source_key' => 'outside:1', 'kind' => 'manual_adjustment', 'bucket' => 'annual', 'unit' => 'days', 'amount' => '1',
        'effective_date' => '2026-03-01', 'covered_from' => '2026-03-01', 'covered_to' => '2026-03-31', 'metadata' => ['year' => 2026]]);
    $resolve(['outcome' => 'adjusted', 'correction_movement_id' => $outside->id])->assertStatus(422);
    // verified_unaffected needs the exact allocation, the restated period and a substantive note.
    app(TenantContext::class)->set($this->w['c']);
    $allocation = app(BalanceAccountingService::class)->allocation($emp, 2026);
    $resolve(['outcome' => 'verified_unaffected', 'allocation_id' => $allocation->id, 'verified_allocation_days' => '20.000000000000',
        'affected_from' => '2026-12-05', 'affected_to' => '2026-12-31', 'evidence' => 'Payroll memo 2026 confirms the imported days already cover December'])->assertStatus(422);
    $resolve(['outcome' => 'verified_unaffected', 'allocation_id' => $allocation->id, 'verified_allocation_days' => '21.000000000000',
        'affected_from' => '2026-12-05', 'affected_to' => '2026-12-30', 'evidence' => 'Payroll memo 2026 confirms the imported days already cover December'])->assertStatus(422);
    $resolve(['outcome' => 'verified_unaffected', 'allocation_id' => $allocation->id, 'verified_allocation_days' => '21.000000000000',
        'affected_from' => '2026-12-05', 'affected_to' => '2026-12-31', 'evidence' => 'Confirmed'])->assertStatus(422);

    // A later but unlinked adjustment cannot close this review, even when the period matches exactly.
    app(TenantContext::class)->set($this->w['c']);
    $valid = BalanceMovement::create(['company_id' => $this->w['c']->id, 'employee_id' => $emp->id, 'balance_policy_id' => $this->policy->id,
        'source_key' => 'post-end:1', 'kind' => 'manual_adjustment', 'bucket' => 'annual', 'unit' => 'days', 'amount' => '-21',
        'effective_date' => '2026-12-05', 'covered_from' => '2026-12-05', 'covered_to' => '2026-12-31', 'metadata' => ['year' => 2026]]);
    $resolve(['outcome' => 'adjusted', 'correction_movement_id' => $valid->id])->assertStatus(422);
    app(TenantContext::class)->set($this->w['c']);
    expect($item->fresh()->status)->toBe('open');
});

test('V5-04 resolution is authorized and tenant isolated, and a closed item cannot be closed twice', function () {
    $emp = lc_emp($this->w['c'], ['hire_date' => '2020-01-01']);
    v504_opening_only($this, $emp);
    r03_end($this, '2026-12-04', true)->assertOk();
    app(TenantContext::class)->set($this->w['c']);
    $item = BalanceReviewItem::where('kind', 'policy_end_opening_history_review')->sole();
    $allocation = app(BalanceAccountingService::class)->allocation($emp, 2026);
    $body = ['outcome' => 'verified_unaffected', 'allocation_id' => $allocation->id, 'verified_allocation_days' => '21.000000000000',
        'affected_from' => '2026-12-05', 'affected_to' => '2026-12-31', 'evidence' => '  HR file ok  '];
    $url = "/api/v1/balances/review-items/{$item->id}/resolve";

    // Evidence is at least 10 characters after trimming: nine is refused, and the wording is not otherwise judged.
    lc_call($this, $this->w['hrT'], 'POST', $url, ['evidence' => '  HR file o  '] + $body)->assertStatus(422);
    // An ordinary employee cannot resolve it.
    lc_call($this, $this->w['empT'], 'POST', $url, $body)->assertForbidden();
    // HR of another tenant cannot see or resolve it.
    $other = lc_world('b.test');
    lc_call($this, $other['hrT'], 'POST', $url, $body)->assertNotFound();
    app(TenantContext::class)->set($this->w['c']);
    expect($item->fresh()->status)->toBe('open');

    // The authorized HR closes it once; a repeat is refused and the audit trail keeps the structured outcome.
    lc_call($this, $this->w['hrT'], 'POST', $url, $body)->assertOk()->assertJsonPath('data.status', 'resolved');
    lc_call($this, $this->w['hrT'], 'POST', $url, $body)->assertStatus(409);
    app(TenantContext::class)->set($this->w['c']);
    expect($item->fresh()->resolution_note)->toContain('verified unaffected');
    // The original imported record is untouched.
    expect(BalanceMovement::where('employee_id', $emp->id)->where('kind', 'opening_balance')->sole()->amount)->toBe('21.000000000000');
});
