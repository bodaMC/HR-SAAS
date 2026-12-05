<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Compensatory\CompensatoryConversionService;
use App\Services\Leave\WorkedTimeCreditService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['overtime_minutes_basis' => 'approved_unpaid_raw_minutes']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->svc = app(WorkedTimeCreditService::class);
    $this->body = ['target' => 'compensatory', 'worked_minutes' => 240, 'source_reference' => 'SYNTHETIC-WORK-001', 'confirmed_unpaid' => true, 'evidence' => 'Reviewed qualifying unpaid worked-time record', 'effective_date' => '2026-12-02', 'reason' => 'Actual minutes selected for compensatory credit'];
});
test('D17 qualifying worked source credits raw time once without a financial multiplier and reverses original credit once', function () {
    $preview = $this->svc->credit($this->w['eEmp'], $this->w['hr'], $this->body);
    expect($preview['amount'])->toBe('240.000000000000')->and(CompensatoryBalance::count())->toBe(0);
    $result = $this->svc->credit($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    $this->svc->credit($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    expect(CompensatoryBalance::sole()->total_earned_hours)->toBe('4.000000000000')->and(BalanceMovement::where('kind', 'worked_time_credit')->count())->toBe(1);
    expect(fn () => $this->svc->credit($this->w['eEmp'], $this->w['hr'], array_replace($this->body, ['target' => 'overtime', 'confirm' => true])))->toThrow(HttpException::class);
    $this->svc->reverse($this->w['hr'], $result['id'], 'Reverse original unused qualifying work credit');
    $this->svc->reverse($this->w['hr'], $result['id'], 'Retry the correction');
    expect(CompensatoryBalance::sole()->total_earned_hours)->toBe('0.000000000000')->and(BalanceMovement::where('kind', 'worked_time_reversal')->count())->toBe(1);
});
test('D17 used or reserved credit cannot be silently reversed and ordinary employee cannot credit a source', function () {
    expect(fn () => $this->svc->credit($this->w['eEmp'], $this->w['emp'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    $result = $this->svc->credit($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    CompensatoryBalance::sole()->update(['pending_permission_hours' => '1']);
    expect(fn () => $this->svc->reverse($this->w['hr'], $result['id'], 'Invalid consumed-source reversal'))->toThrow(HttpException::class);
});
test('D17 existing compensatory conversion uses a real scheduled day zero initial annual allocation and retry-safe history', function () {
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic fixed day', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 480, 'start_time' => '08:00', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    CompensatoryBalance::create(['employee_id' => $this->w['eEmp']->id, 'total_earned_hours' => '16']);
    $key = (string) Str::uuid();
    $svc = app(CompensatoryConversionService::class);
    $first = $svc->convertHoursToLeaveDay($this->w['eEmp'], 2026, $this->w['hr'], null, $key, 'Reviewed actual scheduled workday conversion');
    expect($svc->convertHoursToLeaveDay($this->w['eEmp'], 2026, $this->w['hr'], null, $key, 'Retry the same conversion')->id)->toBe($first->id)
        ->and(LeaveAllocation::sole()->allocated_days)->toBe('0.000000000000')->and(LeaveAllocation::sole()->converted_from_compensatory_days)->toBe('1.000000000000')->and(CompensatoryBalance::sole()->converted_to_leave_hours)->toBe('8.000000000000');
});
