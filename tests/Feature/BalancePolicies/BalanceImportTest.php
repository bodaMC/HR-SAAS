<?php

use App\Models\BalanceImportBatch;
use App\Models\BalanceImportRow;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\Company;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Models\OvertimeTimeBalance;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceImportService;
use App\Services\Leave\SickLeaveService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['first_name' => 'أحمد', 'last_name' => 'علي', 'hire_date' => '2026-07-15', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['overtime_minutes_basis' => 'approved_unpaid_raw_minutes', 'sick_settlement_order' => 'before_carryover']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->svc = app(BalanceImportService::class);
});
afterEach(fn () => Carbon::setTestNow());
function bi_payload(array $extra = []): array
{
    return $extra + ['adapter' => 'normalized_opening_v1', 'as_of' => '2026-08-01', 'year' => 2026, 'covered_from' => '2026-07-15', 'covered_to' => '2026-12-31', 'mode' => 'opening', 'current_values_confirmed' => true, 'reason' => 'Reviewed synthetic opening snapshot',
        'rows' => [['source_name' => '  اَحمد،  على ', 'hire_date' => '2026-07-15', 'amounts' => ['annual_available' => '3.94', 'annual_used' => '3', 'annual_pending' => '0', 'casual_used' => '2']]]];
}
function bi_match($test, BalanceImportBatch $batch): BalanceImportRow
{
    $row = BalanceImportRow::where('batch_id', $batch->id)->sole();

    return $test->svc->match($test->w['hr'], $row->id, ['employee_uuid' => $test->w['eEmp']->uuid, 'confirm_employee_uuid' => $test->w['eEmp']->uuid, 'reason' => 'HR verified the source identity']);
}
test('D21 D26 normalized opening import requires explicit identity review preserves coverage and never invents requests or repeats credit', function () {
    $batch = $this->svc->stage($this->w['hr'], bi_payload());
    $catalog = $this->svc->catalog($this->w['hr'], $batch->id);
    expect($catalog['rows'][0]['status'])->toBe('pending')->and($catalog['rows'][0]['suggestions'])->toHaveCount(1);
    $row = bi_match($this, $batch);
    $body = ['row_ids' => [$row->id], 'reason' => 'Reviewed source amounts and covered grant interval'];
    $this->svc->apply($this->w['hr'], $batch->id, $body);
    expect(LeaveAllocation::count())->toBe(0);
    $this->svc->apply($this->w['hr'], $batch->id, $body + ['confirm' => true]);
    $allocation = app(BalanceAccountingService::class)->allocation($this->w['eEmp'], 2026);
    expect($allocation->remainingExact())->toBe('3.940000000000')->and($allocation->used_days)->toBe('3.000000000000')
        ->and(app(BalanceAccountingService::class)->grantDue($this->w['eEmp'], '2026-12-03'))->toBe([])->and(LeaveRequest::count())->toBe(0)->and(Notification::count())->toBe(0);
    expect($this->svc->stage($this->w['hr'], bi_payload())->id)->toBe($batch->id);
    $count = BalanceMovement::count();
    $this->svc->apply($this->w['hr'], $batch->id, $body + ['confirm' => true]);
    expect(BalanceMovement::count())->toBe($count)->and(BalanceImportBatch::count())->toBe(1)->and($allocation->fresh()->remainingExact())->toBe('3.940000000000');
});
test('D21 uncovered future segments begin at the end of opening coverage rather than regranting the imported interval', function () {
    $employee = $this->w['eEmp'];
    $employee->update(['hire_date' => '2020-01-01']);
    $body = bi_payload(['as_of' => '2026-06-30', 'covered_from' => '2026-01-01', 'covered_to' => '2026-06-30', 'rows' => [['source_name' => 'أحمد علي', 'hire_date' => '2020-01-01', 'amounts' => ['annual_available' => '4.5', 'annual_used' => '6', 'annual_pending' => '0']]]]);
    $batch = $this->svc->stage($this->w['hr'], $body);
    $row = bi_match($this, $batch);
    $this->svc->apply($this->w['hr'], $batch->id, ['row_ids' => [$row->id], 'confirm' => true, 'reason' => 'Adopt reviewed first-half coverage']);
    $grants = app(BalanceAccountingService::class)->grantDue($employee, '2026-07-01');
    expect($grants)->toHaveCount(1)->and($grants[0]->amount)->toBe('10.500000000000')->and($grants[0]->covered_from->toDateString())->toBe('2026-07-01');
    expect(app(BalanceAccountingService::class)->grantDue($employee, '2026-12-31'))->toBe([]);
});
test('D26 unmatched rows remain pending partial batches apply only reviewed rows and never auto-create employees', function () {
    $input = bi_payload();
    $input['rows'][] = ['source_name' => 'Unknown Synthetic Person', 'amounts' => ['annual_available' => '7', 'annual_used' => '0', 'annual_pending' => '0']];
    $employees = Employee::count();
    $batch = $this->svc->stage($this->w['hr'], $input);
    $known = BalanceImportRow::where('batch_id', $batch->id)->where('normalized_name', BalanceImportService::normalizeName('أحمد علي'))->firstOrFail();
    $this->svc->match($this->w['hr'], $known->id, ['employee_uuid' => $this->w['eEmp']->uuid, 'confirm_employee_uuid' => $this->w['eEmp']->uuid, 'reason' => 'Verified known row only']);
    $this->svc->apply($this->w['hr'], $batch->id, ['row_ids' => [$known->id], 'confirm' => true, 'reason' => 'Apply reviewed subset atomically']);
    expect($batch->fresh()->status)->toBe('partially_applied')->and(BalanceImportRow::where('batch_id', $batch->id)->where('status', 'pending')->count())->toBe(1)->and(Employee::count())->toBe($employees);
});
test('D26 saved matching is reused only while the current employee identity remains unambiguous', function () {
    $batch = $this->svc->stage($this->w['hr'], bi_payload());
    bi_match($this, $batch);
    $next = $this->svc->stage($this->w['hr'], bi_payload(['as_of' => '2026-09-01']));
    expect(BalanceImportRow::where('batch_id', $next->id)->sole()->status)->toBe('matched');
    lc_emp($this->w['c'], ['first_name' => 'احمد', 'last_name' => 'على', 'hire_date' => '2026-07-15']);
    app(TenantContext::class)->set($this->w['c']);
    $duplicate = $this->svc->stage($this->w['hr'], bi_payload(['as_of' => '2026-10-01']));
    expect(BalanceImportRow::where('batch_id', $duplicate->id)->sole()->status)->toBe('pending');
});
test('D26 opening sick usage distinguishes already-settled liability instead of collecting it again', function () {
    $input = bi_payload();
    $input['rows'][0]['amounts'] += ['sick_allowance' => '7', 'sick_used' => '15', 'sick_settled_days' => '2', 'compensatory_minutes' => '240', 'overtime_minutes' => '60', 'regular_used_minutes' => '60'];
    $input['overtime_unpaid_confirmed'] = true;
    $batch = $this->svc->stage($this->w['hr'], $input);
    $row = bi_match($this, $batch);
    $this->svc->apply($this->w['hr'], $batch->id, ['row_ids' => [$row->id], 'confirm' => true, 'reason' => 'Verified current balances and settled sick liability']);
    Carbon::setTestNow('2027-01-02');
    app(SickLeaveService::class)->settleYear($this->w['eEmp'], 2026);
    expect(app(BalanceAccountingService::class)->allocation($this->w['eEmp'], 2026)->used_days)->toBe('3.000000000000')
        ->and(CompensatoryBalance::sole()->total_earned_hours)->toBe('4.000000000000')->and(OvertimeTimeBalance::sole()->earned_minutes)->toBe(60)
        ->and(BalanceMovement::where('kind', 'sick_payroll_obligation')->sole()->amount)->toBe('0.000000000000');
});
test('D26 identical legacy rows stay separately pending and never auto-attach or collapse', function () {
    $input = bi_payload();
    $input['rows'][] = $input['rows'][0];
    $batch = $this->svc->stage($this->w['hr'], $input);
    $rows = BalanceImportRow::where('batch_id', $batch->id)->get();
    expect($rows)->toHaveCount(2)->and($rows->pluck('status')->all())->toBe(['pending', 'pending'])
        ->and($rows->pluck('row_hash')->unique())->toHaveCount(2)
        ->and($this->svc->stage($this->w['hr'], $input)->id)->toBe($batch->id);
    foreach ($rows as $row) {
        $this->svc->match($this->w['hr'], $row->id, ['employee_uuid' => $this->w['eEmp']->uuid, 'confirm_employee_uuid' => $this->w['eEmp']->uuid, 'reason' => 'Review each identical row explicitly']);
    }
    expect(fn () => $this->svc->apply($this->w['hr'], $batch->id, ['row_ids' => $rows->pluck('id')->all(), 'confirm' => true, 'reason' => 'Two rows cannot replace the same employee']))->toThrow(HttpException::class);
    expect(LeaveAllocation::count())->toBe(0);
});

test('D21 D26 subsequent snapshots require explicit adjustment mode and cannot silently repeat opening adoption', function () {
    $batch = $this->svc->stage($this->w['hr'], bi_payload());
    $row = bi_match($this, $batch);
    $this->svc->apply($this->w['hr'], $batch->id, ['row_ids' => [$row->id], 'confirm' => true, 'reason' => 'Adopt the initial reviewed source']);
    $input = bi_payload(['as_of' => '2026-09-01']);
    $next = $this->svc->stage($this->w['hr'], $input);
    $row = bi_match($this, $next);
    expect(fn () => $this->svc->apply($this->w['hr'], $next->id, ['row_ids' => [$row->id], 'confirm' => true, 'replace_existing' => true, 'reason' => 'A second opening is unsafe']))->toThrow(HttpException::class);
    $input['mode'] = 'adjustment';
    $input['rows'][0]['amounts']['annual_available'] = '2.5';
    $adjustment = $this->svc->stage($this->w['hr'], $input);
    $row = bi_match($this, $adjustment);
    $this->svc->apply($this->w['hr'], $adjustment->id, ['row_ids' => [$row->id], 'confirm' => true, 'replace_existing' => true, 'reason' => 'Reviewed later aggregate correction']);
    expect(app(BalanceAccountingService::class)->allocation($this->w['eEmp'], 2026)->remainingExact())->toBe('2.500000000000');
});

test('D26 importer denies employees cross-tenant identities unknown personal fields and unconfirmed source semantics', function () {
    expect(fn () => $this->svc->stage($this->w['emp'], bi_payload()))->toThrow(HttpException::class);
    $input = bi_payload();
    $input['current_values_confirmed'] = false;
    expect(fn () => $this->svc->stage($this->w['hr'], $input))->toThrow(ValidationException::class);
    $input = bi_payload();
    $input['rows'][0]['amounts']['salary'] = '100';
    expect(fn () => $this->svc->stage($this->w['hr'], $input))->toThrow(ValidationException::class);
    $batch = $this->svc->stage($this->w['hr'], bi_payload());
    $row = BalanceImportRow::where('batch_id', $batch->id)->sole();
    $other = lc_emp(Company::factory()->create());
    app(TenantContext::class)->set($this->w['c']);
    expect(fn () => $this->svc->match($this->w['hr'], $row->id, ['employee_uuid' => $other->uuid, 'confirm_employee_uuid' => $other->uuid, 'reason' => 'Forbidden foreign identity']))->toThrow(ModelNotFoundException::class);
    expect(LeaveAllocation::count())->toBe(0);
});

test('F12 fuzzy name suggestions help review without ever auto-linking', function () {
    $input = bi_payload(['rows' => [['source_name' => 'علي أحمد', 'hire_date' => null, 'amounts' => ['annual_available' => '5', 'annual_used' => '0', 'annual_pending' => '0']]]]);
    $batch = $this->svc->stage($this->w['hr'], $input);
    app(TenantContext::class)->set($this->w['c']);
    $catalog = $this->svc->catalog($this->w['hr'], $batch->id);
    $row = $catalog['rows'][0];
    expect($row['status'])->toBe('pending')->and($row['employee_uuid'])->toBeNull();
    $exact = collect($row['suggestions'])->where('basis', 'exact_normalized');
    $fuzzy = collect($row['suggestions'])->where('basis', 'fuzzy_name_tokens');
    expect($exact)->toHaveCount(0)->and($fuzzy->pluck('uuid')->all())->toContain($this->w['eEmp']->uuid);
    $suggested = $fuzzy->firstWhere('uuid', $this->w['eEmp']->uuid);
    expect($suggested['score'])->toBeGreaterThanOrEqual(0.5)->and($suggested['hire_date_match'])->toBeNull()->and($suggested['matched_tokens'])->not->toBeEmpty();
});
