<?php

use App\Models\AuditLog;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceReviewService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null, 'insurance_years' => '0']);
    $this->w['eNone']->update(['department_id' => $this->w['eEmp']->department_id]);
    $this->annual = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => config('balance_presets.templates.misrconsult.rules')]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $preset->rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $this->acc = app(BalanceAccountingService::class);
    $this->acc->grantDue($this->w['eEmp'], '2026-12-31');
    $this->acc->grantDue($this->w['eEmp'], '2027-01-02');
    $this->input = fn (string $date) => ['effective_date' => $date, 'kind' => 'insurance', 'verified_years' => '10', 'evidence' => 'Verified aggregate service certificate reference QA-01', 'reason' => 'Reviewed qualification date', 'source_key' => (string) Str::uuid()];
});

/** Real producer path: an approved cross-year annual request overdraws 2026 and 2027, HR collects through the API (and can
 *  refund through the API), then a qualification date is corrected through the real service. The review item is whatever the
 *  producer wrote; nothing about it is supplied by the test. */
function qdw_world($test, bool $bothYears = true, array $refundBefore = [], ?callable $beforeCorrect = null): array
{
    $e = $test->w['eEmp'];
    foreach ([2026, 2027] as $y) {
        LeaveAllocation::where('employee_id', $e->id)->where('year', $y)->sole()->forceFill(['allocated_days' => '1'])->save();
    }
    $test->acc->qualify($e, $test->w['hr'], ($test->input)('2026-07-01'));
    $created = lc_call($test, $test->w['empT'], 'POST', '/api/v1/leave-requests', ['leave_type_id' => $test->annual->id, 'start_date' => '2026-12-29', 'end_date' => '2027-01-05', 'substitute_employee_id' => $test->w['eNone']->id, 'reason' => 'Synthetic cross-year request'])->assertCreated();
    app(TenantContext::class)->set($test->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    foreach ($request->workflow->steps as $step) {
        lc_call($test, $test->w['saT'], 'POST', "/api/v1/leave-requests/$request->id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    app(TenantContext::class)->set($test->w['c']);
    $settle = fn (int $year, string $amount) => lc_call($test, $test->w['hrT'], 'POST', '/api/v1/balances/debt', ['employee_id' => $e->id, 'request_id' => $request->id, 'year' => $year, 'amount' => $amount, 'effective_date' => "$year-12-31", 'payroll_period' => "$year-12", 'reason' => 'HR collects the overdraw', 'source_key' => (string) Str::uuid(), 'confirm' => true])->assertOk()->json('data.id');
    $ids = [2026 => $settle(2026, '2')];
    if ($bothYears) {
        $ids[2027] = $settle(2027, '3');
    }
    foreach ($refundBefore as $year) {
        qdw_refund($test, $ids[$year]);
    }
    app(TenantContext::class)->set($test->w['c']);
    if ($beforeCorrect) {
        $beforeCorrect($ids);
    }
    $test->acc->correctQualification($e, $test->w['hr'], ($test->input)('2026-10-01') + ['confirm' => true]);
    app(TenantContext::class)->set($test->w['c']);

    return [$request, BalanceReviewItem::where('kind', 'qualification_correction_debt_review')->first(), $ids];
}

function qdw_refund($test, int $settlementId): int
{
    lc_call($test, $test->w['hrT'], 'POST', "/api/v1/balances/debt/$settlementId/cancel", ['reason' => 'HR refunds the collected debt'])->assertOk();
    app(TenantContext::class)->set($test->w['c']);

    return (int) BalanceMovement::where('kind', 'annual_debt_refund')->where('metadata->original_movement_id', $settlementId)->sole()->id;
}

function qdw_resolve($test, $item, array $body, ?string $who = 'hrT')
{
    return lc_call($test, $test->w[$who], 'POST', "/api/v1/balances/review-items/$item->id/resolve", $body);
}

test('R13 the real qualification correction raises a review item that names its debts across years', function () {
    [, $item, $ids] = qdw_world($this);
    expect($item->detail['first_year'])->toBe(2026)->and($item->detail['debt_years'])->toBe([2026, 2027])->and($item->detail['settlement_ids'])->toBe(array_values($ids))
        ->and($item->year)->toBeNull();
});

test('R13 verified-valid acknowledges the whole multi-year net debt and nothing else', function () {
    [, $item] = qdw_world($this);
    $qid = $item->detail['qualification_movement_id'];
    $body = ['outcome' => 'verified_valid', 'evidence' => 'Payroll register checked, both years confirmed valid', 'source_movement_id' => $qid, 'acknowledged_amount' => '5'];
    // A free-text note alone, the wrong amount for either single year, an over-statement and a foreign source are all refused.
    qdw_resolve($this, $item, ['evidence' => 'looked at it quickly, all fine'])->assertUnprocessable();
    foreach (['2', '3', '6', '4.999999999999'] as $wrong) {
        qdw_resolve($this, $item, ['acknowledged_amount' => $wrong] + $body)->assertUnprocessable();
    }
    qdw_resolve($this, $item, ['source_movement_id' => $qid + 1] + $body)->assertUnprocessable();
    qdw_resolve($this, $item, ['evidence' => 'short'] + $body)->assertUnprocessable();
    expect($item->fresh()->status)->toBe('open');
    qdw_resolve($this, $item, $body)->assertOk();
    $audit = AuditLog::withoutGlobalScopes()->where('action', 'balance.review_item_resolved')->sole();
    expect($item->fresh()->status)->toBe('resolved')->and($audit->new_values['outcome'])->toBe('verified_valid')
        ->and($audit->new_values['outstanding_by_year'])->toBe(['2026' => '2.000000000000', '2027' => '3.000000000000'])
        // The valid debt is untouched: no refund, no waiver, same two settlements.
        ->and(BalanceMovement::where('kind', 'annual_debt_settlement')->count())->toBe(2)->and(BalanceMovement::where('kind', 'annual_debt_refund')->count())->toBe(0);
    // Retry: the second identical request is refused and writes no second audit row.
    qdw_resolve($this, $item, $body)->assertStatus(409);
    expect(AuditLog::withoutGlobalScopes()->where('action', 'balance.review_item_resolved')->count())->toBe(1);
});

test('R13 linked refunds reduce the net debt, so verified-valid must acknowledge the net amount', function () {
    [, $item, $ids] = qdw_world($this);
    $qid = $item->detail['qualification_movement_id'];
    qdw_refund($this, $ids[2027]);
    $body = ['outcome' => 'verified_valid', 'evidence' => 'Payroll register checked after the 2027 refund', 'source_movement_id' => $qid];
    // Gross 5 is now wrong: the 2027 collection of 3 was refunded.
    qdw_resolve($this, $item, ['acknowledged_amount' => '5'] + $body)->assertUnprocessable();
    qdw_resolve($this, $item, ['acknowledged_amount' => '2'] + $body)->assertOk();
    $audit = AuditLog::withoutGlobalScopes()->where('action', 'balance.review_item_resolved')->sole();
    expect($audit->new_values['outstanding_by_year'])->toBe(['2026' => '2.000000000000', '2027' => '0.000000000000']);
});

test('R13 a correction must refund a debt this review covers, after the qualification correction, and clear all of it', function () {
    [, $item, $ids] = qdw_world($this);
    $other = (int) BalanceMovement::where('kind', 'annual_grant')->value('id');
    $settlement = $ids[2026];
    $refund2027 = qdw_refund($this, $ids[2027]);
    // A settlement is the debt itself, an unrelated movement is no correction, and one refund of two debts is insufficient.
    qdw_resolve($this, $item, ['outcome' => 'corrected', 'correction_movement_id' => $settlement])->assertUnprocessable();
    qdw_resolve($this, $item, ['outcome' => 'corrected', 'correction_movement_id' => $other])->assertUnprocessable();
    qdw_resolve($this, $item, ['outcome' => 'corrected', 'correction_movement_id' => 999999])->assertUnprocessable();
    qdw_resolve($this, $item, ['outcome' => 'corrected'])->assertUnprocessable();
    qdw_resolve($this, $item, ['outcome' => 'corrected', 'correction_movement_id' => $refund2027])->assertUnprocessable();
    expect($item->fresh()->status)->toBe('open');
    $refund2026 = qdw_refund($this, $settlement);
    qdw_resolve($this, $item, ['outcome' => 'corrected', 'correction_movement_id' => $refund2026])->assertOk();
    $audit = AuditLog::withoutGlobalScopes()->where('action', 'balance.review_item_resolved')->sole();
    expect($audit->new_values['outcome'])->toBe('corrected')->and($audit->new_values['correction_movement_id'])->toBe($refund2026)
        ->and(BalanceMovement::where('kind', 'annual_debt_settlement')->count())->toBe(2);
});

test('R13 a refund that predates the qualification correction is stale and cannot correct it', function () {
    [, $item, $ids] = qdw_world($this, true, [2026]);
    $stale = (int) BalanceMovement::where('kind', 'annual_debt_refund')->sole()->id;
    expect($stale)->toBeLessThan((int) $item->detail['qualification_movement_id']);
    qdw_refund($this, $ids[2027]);
    qdw_resolve($this, $item, ['outcome' => 'corrected', 'correction_movement_id' => $stale])->assertUnprocessable();
    expect($item->fresh()->status)->toBe('open');
});

test('R13 a debt that is already fully refunded before the correction raises no review item', function () {
    [, $item] = qdw_world($this, false, [2026]);
    expect($item)->toBeNull();
});

test('R13 a single-year debt is attributed to its year', function () {
    [, $item] = qdw_world($this, false);
    expect($item->year)->toBe(2026)->and($item->detail['debt_years'])->toBe([2026]);
    qdw_resolve($this, $item, ['outcome' => 'verified_valid', 'evidence' => 'Payroll register checked, 2026 debt valid', 'source_movement_id' => $item->detail['qualification_movement_id'], 'acknowledged_amount' => '2'])->assertOk();
});

test('R13 an older review item without a year or first year still resolves from the qualification evidence', function () {
    [, $item] = qdw_world($this);
    $item->forceFill(['year' => null, 'detail' => ['qualification_movement_id' => $item->detail['qualification_movement_id'], 'debt_settlements' => 2]])->save();
    qdw_resolve($this, $item, ['outcome' => 'verified_valid', 'evidence' => 'Payroll register checked, legacy item valid', 'source_movement_id' => $item->detail['qualification_movement_id'], 'acknowledged_amount' => '5'])->assertOk();
});

test('R13 another tenant and an unauthorized actor cannot resolve, and a foreign correction reference is refused', function () {
    [, $item, $ids] = qdw_world($this);
    $qid = $item->detail['qualification_movement_id'];
    $body = ['outcome' => 'verified_valid', 'evidence' => 'Payroll register checked, both years valid', 'source_movement_id' => $qid, 'acknowledged_amount' => '5'];
    $b = lc_world('b.test');
    app(TenantContext::class)->clear();
    // Tenant B's HR cannot see tenant A's item; the employee has no balances.manage.
    lc_call($this, $b['hrT'], 'POST', "/api/v1/balances/review-items/$item->id/resolve", $body)->assertNotFound();
    qdw_resolve($this, $item, $body, 'empT')->assertForbidden();
    $this->flushHeaders();
    lc_call($this, null, 'POST', "/api/v1/balances/review-items/$item->id/resolve", $body)->assertUnauthorized();
    expect(fn () => app(BalanceReviewService::class)->resolve($b['hr'], $item->id, 'Payroll register checked', $body))->toThrow(ModelNotFoundException::class);
    // A refund that exists only in tenant B is not a correction reference.
    app(TenantContext::class)->set($b['c']);
    $foreign = BalanceMovement::withoutGlobalScopes()->create(['uuid' => (string) Str::uuid(), 'company_id' => $b['c']->id, 'employee_id' => $b['eEmp']->id, 'source_key' => 'x:'.Str::uuid(), 'kind' => 'annual_debt_refund',
        'bucket' => 'annual', 'unit' => 'days', 'amount' => '-2', 'effective_date' => '2026-12-31', 'metadata' => ['original_movement_id' => $ids[2026], 'year' => 2026], 'created_by' => $b['hr']->id]);
    app(TenantContext::class)->set($this->w['c']);
    qdw_refund($this, $ids[2027]);
    qdw_refund($this, $ids[2026]);
    qdw_resolve($this, $item, ['outcome' => 'corrected', 'correction_movement_id' => $foreign->id])->assertUnprocessable();
    expect($item->fresh()->status)->toBe('open');
});

test('R13 the qualification-debt resolution does not touch a review item of another kind or employee', function () {
    [, $item] = qdw_world($this);
    $unrelated = BalanceReviewItem::raise($this->w['c']->id, 'closed_year_reconciliation_pending', 'closed-year:other:2025', ['year' => 2025], $this->w['eNone']->id, 2025);
    qdw_resolve($this, $item, ['outcome' => 'verified_valid', 'evidence' => 'Payroll register checked, both years valid', 'source_movement_id' => $item->detail['qualification_movement_id'], 'acknowledged_amount' => '5'])->assertOk();
    expect($unrelated->fresh()->status)->toBe('open');
});

test('R13 a legacy item whose debt cannot be reconstructed reliably is blocked, and unrelated settlements stay out of a real item', function () {
    [, $item] = qdw_world($this, true, [], function (array $ids) {
        // A settlement of an earlier year (before the first affected year) is not part of this review.
        $copy = BalanceMovement::findOrFail($ids[2026])->replicate();
        $copy->forceFill(['uuid' => (string) Str::uuid(), 'source_key' => 'debt:'.Str::uuid(), 'amount' => '7', 'metadata' => array_merge($copy->metadata ?? [], ['year' => 2025])])->save();
    });
    $qid = $item->detail['qualification_movement_id'];
    expect($item->detail['settlement_ids'])->toHaveCount(2);
    $real = ['outcome' => 'verified_valid', 'evidence' => 'Payroll register checked, both years valid', 'source_movement_id' => $qid, 'acknowledged_amount' => '5'];
    qdw_resolve($this, $item, $real)->assertOk();
    // Legacy item whose recorded count disagrees with the ledger, or with no recorded count at all: blocked, never guessed.
    foreach ([['qualification_movement_id' => $qid, 'debt_settlements' => 9], ['qualification_movement_id' => $qid]] as $detail) {
        app(TenantContext::class)->set($this->w['c']);
        $legacy = BalanceReviewItem::raise($this->w['c']->id, 'qualification_correction_debt_review', 'qualification-debt:legacy:'.Str::uuid(), $detail, $this->w['eEmp']->id);
        qdw_resolve($this, $legacy, $real)->assertUnprocessable();
        expect($legacy->fresh()->status)->toBe('open');
    }
});
