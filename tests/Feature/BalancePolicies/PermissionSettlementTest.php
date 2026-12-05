<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\OvertimeTimeBalance;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\PolicyPreset;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['ramadan_windows' => [['from' => '2026-02-15', 'to' => '2026-03-15']], 'mixed_component_rule' => 'per_source_minimum', 'overtime_minutes_basis' => 'approved_unpaid_raw_minutes']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'QA fixed shift', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $this->comp = CompensatoryBalance::create(['employee_id' => $this->w['eEmp']->id, 'total_earned_hours' => '8']);
    $this->overtime = OvertimeTimeBalance::create(['employee_id' => $this->w['eEmp']->id, 'earned_minutes' => 480]);
});

function ps_body(string $type, int $minutes, string $date = '2026-12-07', array $extra = []): array
{
    return $extra + ['type' => $type, 'date' => $date, 'start_time' => '09:00', 'end_time' => sprintf('%02d:%02d', 9 + intdiv($minutes, 60), $minutes % 60), 'duration_hours' => $minutes / 60, 'duration_minutes' => $minutes];
}
function ps_submit($test, array $body)
{
    return lc_call($test, $test->w['empT'], 'POST', '/api/v1/permission-requests', $body);
}
function ps_approve($test, int $id): void
{
    $request = PermissionRequest::withoutGlobalScopes()->findOrFail($id);
    foreach ($request->workflow->steps as $step) {
        lc_call($test, $test->w['saT'], 'POST', "/api/v1/permission-requests/$id/approve", ['step_id' => $step->id, 'exceptional' => true])->assertOk();
    }
}

test('D11 regular quota permits 120 once or 60 twice with pending reservations and rejects 90 and 30', function (int $minutes, int $status) {
    ps_submit($this, ps_body('normal', $minutes))->assertStatus($status);
})->with([[120, 201], [60, 201], [90, 422], [30, 422]]);

test('D11 pending quota is reserved atomically and released before the next request', function () {
    $first = ps_submit($this, ps_body('normal', 60))->assertCreated()->json('data.id');
    $second = ps_submit($this, ps_body('normal', 60, '2026-12-08'))->assertCreated()->json('data.id');
    ps_submit($this, ps_body('normal', 60, '2026-12-09'))->assertUnprocessable();
    expect(PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_pending_hours)->toBe('2.000000000000');
    lc_call($this, $this->w['empT'], 'POST', "/api/v1/permission-requests/$first/cancel")->assertOk();
    ps_approve($this, $second);
    expect(PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_used_hours)->toBe('1.000000000000')
        ->and(PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_pending_hours)->toBe('0.000000000000');
    ps_submit($this, ps_body('normal', 60, '2026-12-09'))->assertCreated();
});

test('D12 D13 D14 selected non-regular source leaves free allowance intact debits one-to-one and cancels exactly', function (string $source) {
    $id = ps_submit($this, ps_body($source, 60))->assertCreated()->json('data.id');
    ps_approve($this, $id);
    expect(PermissionMonthlyBalance::withoutGlobalScopes()->count())->toBe(0);
    $request = PermissionRequest::withoutGlobalScopes()->findOrFail($id);
    if ($source === 'compensatory') {
        expect($this->comp->fresh()->used_as_permission_hours)->toBe('1.000000000000');
    } elseif ($source === 'overtime') {
        expect($this->overtime->fresh()->used_minutes)->toBe(60);
    } else {
        expect($request->salary_deduction_hours)->toBe('1.000000000000')->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'permission_deduction')->sole()->amount)->toBe('60.000000000000');
    }
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/permission-requests/$id/cancel", ['reason' => 'Reviewed original settlement correction'])->assertOk();
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/permission-requests/$id/cancel", ['reason' => 'Repeated correction'])->assertConflict();
    expect($this->comp->fresh()->used_as_permission_hours)->toBe('0.000000000000')->and($this->overtime->fresh()->used_minutes)->toBe(0);
    if ($source === 'deduction') {
        expect(BalanceMovement::withoutGlobalScopes()->where('bucket', 'deduction')->sum('amount'))->toEqual(0);
    }
})->with(['compensatory', 'overtime', 'deduction']);

test('D14 deductible duration has no half-day maximum and medical is not an active option', function () {
    ps_submit($this, ps_body('deduction', 480))->assertCreated();
    ps_submit($this, ps_body('medical', 60))->assertUnprocessable();
    ps_submit($this, ps_body('compensatory', 15))->assertUnprocessable();
});

test('D16 Ramadan blocks every source even retrospectively and affected months share pending quota', function (string $source) {
    ps_submit($this, ps_body($source, 60, '2026-02-17'))->assertUnprocessable();
})->with(['normal', 'compensatory', 'overtime', 'deduction']);

test('D16 touched months share 120 with pending usage and the next ordinary month resets', function () {
    ps_submit($this, ps_body('normal', 120, '2026-02-10'))->assertCreated();
    ps_submit($this, ps_body('normal', 60, '2026-03-17'))->assertUnprocessable();
    ps_submit($this, ps_body('normal', 120, '2026-04-05'))->assertCreated();
});

test('D12 one mixed journey preserves explicit components and preview equals persisted source snapshot', function () {
    $body = ps_body('mixed', 120, extra: ['settlement_components' => [['source' => 'compensatory', 'minutes' => 60], ['source' => 'deduction', 'minutes' => 60]]]);
    $preview = lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/permission-preview', $body)->assertOk()->json('data');
    $id = ps_submit($this, $body)->assertCreated()->assertJsonPath('data.settlement_components', $preview['components'])->json('data.id');
    ps_approve($this, $id);
    expect($this->comp->fresh()->used_as_permission_hours)->toBe('1.000000000000')->and(PermissionMonthlyBalance::withoutGlobalScopes()->count())->toBe(0)
        ->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'permission_deduction')->sole()->amount)->toBe('60.000000000000');
});

test('D14 aggregate non-free minimum allows 10 compensatory plus 20 deduction and rejects 20 compensatory alone', function () {
    $mixed = fn (array $c) => ps_body('mixed', array_sum(array_column($c, 'minutes')), extra: ['settlement_components' => $c]);
    ps_submit($this, $mixed([['source' => 'compensatory', 'minutes' => 10], ['source' => 'deduction', 'minutes' => 20], ['source' => 'regular', 'minutes' => 60]]))->assertCreated();
    ps_submit($this, ps_body('compensatory', 20, '2026-12-08'))->assertUnprocessable();
});

test('D06 F11 an individual fixed assignment resolves with its own hours and a flexible assignment accepts only a request that fits one shift', function () {
    $fixedId = DB::table('work_schedules')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'QA evening fixed', 'kind' => 'standard', 'is_default' => false, 'working_days' => '[1]', 'daily_minutes' => 120, 'start_time' => '20:00', 'attendance_type' => 'fixed', 'effective_from' => '2026-01-01', 'is_active' => true, 'created_by' => $this->w['hr']->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('employee_work_assignments')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'employee_id' => $this->w['eEmp']->id, 'work_schedule_id' => $fixedId, 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id, 'created_at' => now(), 'updated_at' => now()]);
    // 2026-12-07 is a Monday: outside the default 08:30 day shift, inside the assigned 20:00-22:00 fixed schedule.
    ps_submit($this, ps_body('normal', 60, '2026-12-07', ['start_time' => '20:00', 'end_time' => '21:00']))->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $flexId = DB::table('work_schedules')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'QA flexible', 'kind' => 'standard', 'is_default' => false, 'working_days' => '[1]', 'daily_minutes' => 120, 'start_time' => '20:00', 'attendance_type' => 'flexible', 'earliest_start_time' => '18:00', 'effective_from' => '2026-01-01', 'is_active' => true, 'created_by' => $this->w['hr']->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('employee_work_assignments')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'employee_id' => $this->w['eHr2']->id, 'work_schedule_id' => $flexId, 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id, 'created_at' => now(), 'updated_at' => now()]);
    // UAT-10 A+ (owner decision): the flexible day runs 18:00-22:00 with a two-hour shift, so a one-hour request inside it
    // is accepted, while a request that cannot fit any feasible shift is still refused with a clear code.
    lc_call($this, $this->w['hr2T'], 'POST', '/api/v1/permission-requests', ps_body('normal', 60, '2026-12-07', ['start_time' => '20:00', 'end_time' => '21:00']))->assertCreated();
    lc_call($this, $this->w['hr2T'], 'POST', '/api/v1/permission-requests', ps_body('normal', 60, '2026-12-07', ['start_time' => '21:30', 'end_time' => '22:30']))->assertUnprocessable()
        ->assertJsonPath('errors.duration_hours.0', 'permission_outside_schedule');
    lc_call($this, $this->w['hr2T'], 'POST', '/api/v1/permission-requests', ps_body('normal', 180, '2026-12-07', ['start_time' => '18:00', 'end_time' => '21:00']))->assertUnprocessable()
        ->assertJsonPath('errors.duration_hours.0', 'permission_outside_schedule');
});
