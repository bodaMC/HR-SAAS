<?php

use App\Models\BalanceImportRow;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Organization\OrgService;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceCutoverService;
use App\Services\Leave\BalanceImportService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['first_name' => 'أحمد', 'last_name' => 'علي', 'hire_date' => '2026-07-15', 'termination_date' => null]);
    $this->w['eNone']->update(['first_name' => 'سعاد', 'last_name' => 'محمد', 'hire_date' => '2025-06-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['overtime_minutes_basis' => 'approved_unpaid_raw_minutes', 'sick_settlement_order' => 'before_carryover']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->cutovers = app(BalanceCutoverService::class);
});
afterEach(fn () => Carbon::setTestNow());

test('D16 automatic accounting never runs for a tenant without a reviewed activated cutover', function () {
    Carbon::setTestNow('2027-01-02');
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]])->assertSuccessful()->expectsOutputToContain('cutover not activated');
    // D08 readiness reminders are read-only and expected; the gate blocks every balance effect.
    expect(BalanceMovement::count())->toBe(0)
        ->and(BalanceReviewItem::where('kind', '!=', 'ramadan_window_unconfirmed')->count())->toBe(0)
        ->and(app(BalanceCutoverService::class)->eligibility($this->w['c']->id, $this->w['eEmp']))->toBe('inactive');
});

test('D16 activation is previewed before commit never needs full coverage and is unique per tenant', function () {
    $preview = $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision']);
    expect($preview['preview'])->toBeTrue()->and(DB::table('balance_cutovers')->count())->toBe(0);
    expect(fn () => $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'no', 'confirm' => true]))->toThrow(ValidationException::class);
    expect(fn () => $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2025-12-31', 'reason' => 'No policy covers this date', 'confirm' => true]))->toThrow(HttpException::class);
    $done = $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision', 'confirm' => true]);
    expect($done['activated'] ?? false)->toBeTrue()->and($done['pending_opening'])->toBeGreaterThanOrEqual(1)
        ->and(DB::table('balance_cutovers')->where('company_id', $this->w['c']->id)->count())->toBe(1);
    expect(fn () => $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-02', 'reason' => 'Duplicate activation attempt', 'confirm' => true]))->toThrow(HttpException::class);
    expect(app(BalanceAccountingService::class)->allocation($this->w['eNone'], 2026)->allocated_days)->toBe('0.000000000000');
});

test('D16 uncovered adopted employees are skipped with one actionable item while post-cutover hires are granted', function () {
    $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision', 'confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    Carbon::setTestNow('2027-01-02');
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]])->assertSuccessful();
    app(TenantContext::class)->set($this->w['c']);
    $item = BalanceReviewItem::where('kind', 'cutover_opening_pending')->where('employee_id', $this->w['eNone']->id)->where('status', 'open')->sole();
    expect($item->subject_key)->toBe('cutover-pending:'.$this->w['eNone']->id);
    expect(BalanceMovement::where('employee_id', $this->w['eNone']->id)->count())->toBe(0);
    expect(BalanceMovement::where('employee_id', $this->w['eEmp']->id)->count())->toBeGreaterThan(0);
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]])->assertSuccessful();
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceReviewItem::where('kind', 'cutover_opening_pending')->where('employee_id', $this->w['eNone']->id)->count())->toBe(1);
    expect(app(BalanceCutoverService::class)->eligibility($this->w['c']->id, $this->w['eNone']))->toBe('pending')
        ->and(app(BalanceCutoverService::class)->firstAutomaticYear($this->w['c']->id, $this->w['eNone']))->toBeNull()
        ->and(app(BalanceCutoverService::class)->firstAutomaticYear($this->w['c']->id, $this->w['eEmp']))->toBe(2026);
});

test('D16 a reviewed opening import marks coverage and resolves the pending item', function () {
    $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision', 'confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    $imports = app(BalanceImportService::class);
    $batch = $imports->stage($this->w['hr'], ['adapter' => 'normalized_opening_v1', 'as_of' => '2026-06-30', 'year' => 2026, 'covered_from' => '2026-01-01', 'covered_to' => '2026-06-30', 'mode' => 'opening', 'current_values_confirmed' => true, 'reason' => 'Reviewed synthetic opening snapshot',
        'rows' => [['source_name' => 'سعاد محمد', 'hire_date' => '2025-06-01', 'amounts' => ['annual_available' => '10.5', 'annual_used' => '2', 'annual_pending' => '0']]]]);
    app(TenantContext::class)->set($this->w['c']);
    $row = BalanceImportRow::where('batch_id', $batch->id)->sole();
    $imports->match($this->w['hr'], $row->id, ['employee_uuid' => $this->w['eNone']->uuid, 'confirm_employee_uuid' => $this->w['eNone']->uuid, 'reason' => 'HR verified the source identity']);
    app(TenantContext::class)->set($this->w['c']);
    BalanceReviewItem::raise($this->w['c']->id, 'cutover_opening_pending', 'cutover-pending:'.$this->w['eNone']->id, ['employee_id' => $this->w['eNone']->id], $this->w['eNone']->id);
    $imports->apply($this->w['hr'], $batch->id, ['row_ids' => [$row->id], 'reason' => 'Reviewed source amounts and covered grant interval', 'confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    expect(DB::table('balance_cutover_coverage')->where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eNone']->id)->where('source', 'opening_import')->count())->toBe(1);
    expect(BalanceReviewItem::where('kind', 'cutover_opening_pending')->where('employee_id', $this->w['eNone']->id)->sole()->status)->toBe('resolved');
    expect(app(BalanceCutoverService::class)->eligibility($this->w['c']->id, $this->w['eNone']))->toBe('covered');
});

test('D16 cutover status and reviewed-start coverage are tenant-scoped over the API', function () {
    $other = lc_world('b.test');
    app(TenantContext::class)->set($other['c']);
    BalancePolicy::factory()->create(['policy_preset_id' => PolicyPreset::factory()->create(['rules' => config('balance_presets.templates.misrconsult.rules')])->id, 'effective_from' => '2026-01-01', 'rules' => config('balance_presets.templates.misrconsult.rules')]);
    app(TenantContext::class)->set($this->w['c']);
    lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances/cutover')->assertOk()->assertJsonPath('data.active', false);
    $preview = lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/cutover/activate', ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision'])->assertOk();
    $preview->assertJsonPath('data.preview', true);
    expect(DB::table('balance_cutovers')->count())->toBe(0);
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/cutover/activate', ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision', 'confirm' => true])->assertOk();
    app(TenantContext::class)->set($this->w['c']);
    BalanceReviewItem::raise($this->w['c']->id, 'cutover_opening_pending', 'cutover-pending:'.$this->w['eNone']->id, ['employee_id' => $this->w['eNone']->id], $this->w['eNone']->id);
    $status = lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances/cutover')->assertOk();
    expect($status->json('data.counts.pending'))->toBeGreaterThanOrEqual(1)->and($status->json('data.counts.post_cutover_hire'))->toBeGreaterThanOrEqual(1);
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/cutover/employees/'.$this->w['eNone']->id.'/review', ['reason' => 'HR reviewed the paper start record'])->assertOk()->assertJsonPath('data.state', 'covered');
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceReviewItem::where('kind', 'cutover_opening_pending')->where('employee_id', $this->w['eNone']->id)->sole()->status)->toBe('resolved');
    expect(DB::table('balance_cutover_coverage')->where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eNone']->id)->where('source', 'reviewed_start')->count())->toBe(1);
    Carbon::setTestNow('2027-01-02');
    $this->artisan('balances:process-due', ['--company' => [$other['c']->id]])->assertSuccessful()->expectsOutputToContain('cutover not activated');
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceReviewItem::where('company_id', $other['c']->id)->count())->toBe(0)
        ->and(BalanceMovement::where('employee_id', $other['eNone']->id)->count())->toBe(0);
});

test('F10 cutover activation refuses a policy carrying unsupported expiry values', function () {
    $policy = BalancePolicy::sole();
    $policy->update(['rules' => array_replace($policy->rules, ['annual_carry_expiry_months' => 6])]);
    expect(fn () => $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision', 'confirm' => true]))->toThrow(HttpException::class);
    expect(DB::table('balance_cutovers')->count())->toBe(0);
});

test('D16 the manual engine entry points stay gated until activation and coverage', function () {
    app(TenantContext::class)->set($this->w['c']);
    $today = OrgService::today($this->w['c']->id);
    // Manual "run due grants" and "close year" are automatic-accounting entry points: gated before activation.
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/grants', ['employee_id' => $this->w['eEmp']->id, 'as_of' => $today])->assertStatus(409);
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/close-year', ['employee_id' => $this->w['eEmp']->id, 'year' => 2025])->assertStatus(409);
    expect(BalanceMovement::count())->toBe(0);
    app(TenantContext::class)->set($this->w['c']);
    $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision', 'confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    // An uncovered adopted employee stays gated after activation; a post-cutover hire runs.
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/grants', ['employee_id' => $this->w['eNone']->id, 'as_of' => $today])->assertStatus(409);
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/grants', ['employee_id' => $this->w['eEmp']->id, 'as_of' => $today])->assertOk();
    expect(BalanceMovement::where('employee_id', $this->w['eNone']->id)->count())->toBe(0)
        ->and(BalanceMovement::where('employee_id', $this->w['eEmp']->id)->count())->toBeGreaterThan(0);
    // Manual audited corrections (adjustments) are a separate, permitted path and stay ungated by the cutover.
    expect(app(BalanceCutoverService::class)->eligibility($this->w['c']->id, $this->w['eNone']))->toBe('pending');
});

test('D16 a future cutover date grants nothing before the date and stays pending-aware', function () {
    $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2027-07-01', 'reason' => 'Reviewed synthetic future cutover decision', 'confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    Carbon::setTestNow('2027-01-02');
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]])->assertSuccessful();
    app(TenantContext::class)->set($this->w['c']);
    // Every employee hired before the future cutover date is adopted, pending, never granted automatically.
    expect(BalanceMovement::count())->toBe(0)
        ->and(BalanceReviewItem::where('kind', 'cutover_opening_pending')->where('status', 'open')->where('employee_id', $this->w['eEmp']->id)->count())->toBe(1)
        ->and(BalanceReviewItem::where('kind', 'cutover_opening_pending')->where('status', 'open')->where('employee_id', $this->w['eNone']->id)->count())->toBe(1)
        ->and(app(BalanceCutoverService::class)->eligibility($this->w['c']->id, $this->w['eEmp']))->toBe('pending');
});

test('D16 mid-year activation grants only the post-opening gap and never duplicates coverage', function () {
    $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-07-01', 'reason' => 'Reviewed synthetic mid-year cutover', 'confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    // Reviewed opening coverage for the adopted employee covers the pre-cutover period.
    $imports = app(BalanceImportService::class);
    $batch = $imports->stage($this->w['hr'], ['adapter' => 'normalized_opening_v1', 'as_of' => '2026-06-30', 'year' => 2026, 'covered_from' => '2026-01-01', 'covered_to' => '2026-06-30', 'mode' => 'opening', 'current_values_confirmed' => true, 'reason' => 'Reviewed synthetic opening snapshot',
        'rows' => [['source_name' => 'سعاد محمد', 'hire_date' => '2025-06-01', 'amounts' => ['annual_available' => '10.5', 'annual_used' => '2', 'annual_pending' => '0']]]]);
    app(TenantContext::class)->set($this->w['c']);
    $row = BalanceImportRow::where('batch_id', $batch->id)->sole();
    $imports->match($this->w['hr'], $row->id, ['employee_uuid' => $this->w['eNone']->uuid, 'confirm_employee_uuid' => $this->w['eNone']->uuid, 'reason' => 'HR verified the source identity']);
    app(TenantContext::class)->set($this->w['c']);
    $imports->apply($this->w['hr'], $batch->id, ['row_ids' => [$row->id], 'reason' => 'Reviewed source amounts and covered grant interval', 'confirm' => true]);
    app(TenantContext::class)->set($this->w['c']);
    $opening = BalanceMovement::where('employee_id', $this->w['eNone']->id)->where('kind', 'opening_balance')->sole();
    Carbon::setTestNow('2026-12-15');
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]])->assertSuccessful();
    app(TenantContext::class)->set($this->w['c']);
    // Grants cover only the gap after the reviewed opening: nothing at or before its covered interval.
    $grants = BalanceMovement::where('employee_id', $this->w['eNone']->id)->where('kind', 'annual_grant')->get();
    expect($grants->count())->toBeGreaterThan(0);
    foreach ($grants as $grant) {
        expect($grant->covered_from->toDateString() > '2026-06-30')->toBeTrue()
            ->and(bccomp($grant->amount, '0', 12) > 0)->toBeTrue();
    }
    $count = BalanceMovement::where('employee_id', $this->w['eNone']->id)->count();
    // Re-running the engine duplicates nothing and never rewrites the reviewed opening.
    $this->artisan('balances:process-due', ['--company' => [$this->w['c']->id]])->assertSuccessful();
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceMovement::where('employee_id', $this->w['eNone']->id)->count())->toBe($count)
        ->and(BalanceMovement::where('employee_id', $this->w['eNone']->id)->where('kind', 'opening_balance')->sole()->amount)->toBe($opening->amount);
});
