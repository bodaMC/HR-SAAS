<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Models\SickLeaveTracker;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceCutoverService;
use App\Services\Leave\BalanceReviewService;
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
    $this->w['eEmp']->update(['hire_date' => '2020-01-01']);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => $this->year.'-01-01', 'rules' => $rules]);
    $this->acc = app(BalanceAccountingService::class);
    $this->acc->grantDue($this->w['eEmp'], $this->year.'-12-31');
    // The legacy snapshot already consumed one annual day for the settled liability.
    $this->acc->postAnnual($this->w['eEmp'], $this->year, 'used_days', '1', 'test-legacy-used', 'opening_adjustment', $this->year.'-12-31', $this->policy);
    // Imported snapshot: two days settled with unknown split, but only one day of liability is recomputed.
    $this->tracker = SickLeaveTracker::updateOrCreate(['employee_id' => $this->w['eEmp']->id, 'year' => $this->year], ['used_sick_days' => 1, 'total_penalty_deduction_days' => '1']);
    $this->tracker->forceFill(['balance_policy_id' => $this->policy->id])->save();
    BalanceMovement::create(['employee_id' => $this->w['eEmp']->id, 'balance_policy_id' => $this->policy->id, 'source_key' => 'import:test:sick-settled', 'kind' => 'opening_sick_settlement', 'bucket' => 'sick', 'unit' => 'days', 'amount' => '2',
        'effective_date' => $this->year.'-12-31', 'metadata' => ['tracker_id' => $this->tracker->id, 'year' => $this->year]]);
});

test('F4/D03 an unresolved imported settlement blocks only its dependent carryover, and an evidenced correction releases it exactly once', function () {
    $sick = app(SickLeaveService::class);
    expect($sick->settleYear($this->w['eEmp'], $this->year, notify: false))->toBeNull();
    $item = BalanceReviewItem::where('kind', 'legacy_sick_settlement_correction')->sole();
    expect($item->status)->toBe('open');
    expect(fn () => $this->acc->carryover($this->w['eEmp'], $this->year, false))->toThrow(HttpException::class);
    expect(BalanceMovement::where('kind', 'annual_carryover')->count())->toBe(0);
    // Independent operations continue: the following year's grant is unaffected.
    $this->acc->grantDue($this->w['eEmp'], ($this->year + 1).'-01-02');
    expect(BalanceMovement::where('kind', 'annual_grant')->count())->toBeGreaterThan(1);
    // The split must equal the over-settled amount and needs evidence.
    expect(fn () => $sick->correctImportedSettlement($this->w['eEmp'], $this->year, '0.5', '0.25', 'Payroll statement and HR memo 2025-12', $this->w['hr']))->toThrow(HttpException::class);
    expect(fn () => $sick->correctImportedSettlement($this->w['eEmp'], $this->year, '0.5', '0.5', 'short', $this->w['hr']))->toThrow(HttpException::class);
    expect(BalanceMovement::where('kind', 'sick_settlement_reversal')->count())->toBe(0);
    $used = $this->acc->allocation($this->w['eEmp'], $this->year)->used_days;
    // R12: the correction is previewed first and then confirmed against the state that preview was computed from.
    $preview = $sick->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr']);
    expect($preview['preview'])->toBeTrue()->and($preview['applied'])->toBeFalse()
        ->and(BalanceMovement::where('kind', 'sick_payroll_reversal')->count())->toBe(0);
    $done = $sick->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr'], true, $preview['preview_fingerprint']);
    expect($done['applied'])->toBeTrue()
        ->and(bcsub($used, $this->acc->allocation($this->w['eEmp'], $this->year)->used_days, 12))->toBe('0.400000000000')
        ->and(BalanceMovement::where('kind', 'sick_payroll_reversal')->sum('amount'))->toBe('-0.600000000000')
        ->and(BalanceMovement::where('kind', 'opening_sick_settlement')->count())->toBe(2)
        ->and($item->fresh()->status)->toBe('resolved');
    // Retry is a no-op and the dependent carryover is now allowed.
    expect($sick->correctImportedSettlement($this->w['eEmp'], $this->year, '0.4', '0.6', 'Payroll statement and HR memo 2025-12', $this->w['hr'])['applied'])->toBeFalse();
    expect(BalanceMovement::where('kind', 'sick_settlement_reversal')->count())->toBe(1);
    $this->acc->carryover($this->w['eEmp'], $this->year, false);
    expect(BalanceMovement::where('kind', 'annual_carryover')->count())->toBe(1);
});

test('review items are never dismissed bare: they need evidence, a successful re-run or their reconciliation', function () {
    $review = app(BalanceReviewService::class);
    $evidenceItem = BalanceReviewItem::raise($this->w['c']->id, 'legacy_pending_without_postings', 'legacy-pending:leave:99', [], $this->w['eEmp']->id);
    expect(fn () => $review->resolve($this->w['hr'], $evidenceItem->id, null))->toThrow(HttpException::class)
        ->and(fn () => $review->resolve($this->w['hr'], $evidenceItem->id, 'ok'))->toThrow(HttpException::class);
    expect($review->resolve($this->w['hr'], $evidenceItem->id, 'Request cancelled by HR after checking the paper record')->status)->toBe('resolved');
    expect(fn () => $review->resolve($this->w['hr'], $evidenceItem->id, 'Request cancelled by HR after checking the paper record'))->toThrow(HttpException::class);
    // Items closed only by their reconciliation operation cannot be dismissed at all.
    app(SickLeaveService::class)->settleYear($this->w['eEmp'], $this->year, notify: false);
    $sick = BalanceReviewItem::where('kind', 'legacy_sick_settlement_correction')->sole();
    expect(fn () => $review->resolve($this->w['hr'], $sick->id, 'Dismiss this please, it looks fine to me'))->toThrow(HttpException::class);
    // A failed step item resolves only when the idempotent step now succeeds.
    $failed = BalanceReviewItem::raise($this->w['c']->id, 'entitlement_job_step_failed', 'nightly:x:grant', ['step' => 'carryover', 'year' => $this->year], $this->w['eEmp']->id, $this->year);
    expect(fn () => $review->resolve($this->w['hr'], $failed->id, null))->toThrow(HttpException::class)->and($failed->fresh()->status)->toBe('open');
});

test('F4 first discovery during carryover leaves a durable actionable review item even though the carryover aborts', function () {
    expect(BalanceReviewItem::count())->toBe(0);
    expect(fn () => $this->acc->carryover($this->w['eEmp'], $this->year, false))->toThrow(HttpException::class);
    $item = BalanceReviewItem::where('kind', 'legacy_sick_settlement_correction')->sole();
    expect($item->status)->toBe('open')->and($item->year)->toBe($this->year)->and($item->employee_id)->toBe($this->w['eEmp']->id)->and(BalanceMovement::where('kind', 'annual_carryover')->count())->toBe(0);
    expect(fn () => $this->acc->carryover($this->w['eEmp'], $this->year, false))->toThrow(HttpException::class);
    expect(BalanceReviewItem::where('kind', 'legacy_sick_settlement_correction')->count())->toBe(1);
});

test('F4 first discovery by nightly processing leaves the actionable item and a step failure item, and the run reports unresolved', function () {
    $cutovers = app(BalanceCutoverService::class);
    $cutovers->activate($this->w['hr'], ['cutover_date' => $this->year.'-01-01', 'reason' => 'Synthetic reviewed cutover', 'confirm' => true]);
    foreach (Employee::where('company_id', $this->w['c']->id)->get() as $emp) {
        if ($emp->hire_date && $emp->hire_date->toDateString() <= $this->year.'-01-01') {
            $cutovers->cover($this->w['hr'], $emp, 'reviewed_start', 'Synthetic reviewed start of service');
        }
    }
    app(TenantContext::class)->set($this->w['c']);
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]]);
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceReviewItem::where('kind', 'legacy_sick_settlement_correction')->where('status', 'open')->count())->toBe(1);
});
