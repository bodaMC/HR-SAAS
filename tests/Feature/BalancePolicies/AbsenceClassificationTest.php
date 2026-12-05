<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceObligationService;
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
    $this->w['eEmp']->update(['hire_date' => '2020-01-01']);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'QA shift', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $this->type = LeaveType::create(['code' => 'CASUAL', 'name' => 'Casual']);
    $this->request = LeaveRequest::factory()->create(['employee_id' => $this->w['eEmp']->id, 'leave_type_id' => $this->type->id, 'status' => 'rejected', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'deducted_leave_days' => 1]);
    $this->request->balance_policy_id = $this->policy->id;
    $this->request->balance_postings = [];
    $this->request->save();
    $this->svc = app(BalanceObligationService::class);
    $this->body = ['confirm_actual_absence' => true, 'evidence' => 'HR-verified actual absence record QA-001', 'reason' => 'Reviewed retrospective absence classification', 'payroll_period' => '2026-12', 'source_key' => (string) Str::uuid()];
});
test('D22 only evidenced rejected retrospective casual absence becomes a one-to-one obligation and reclassification reverses once', function () {
    $preview = $this->svc->classifyAbsence($this->request, $this->w['hr'], $this->body);
    expect($preview['amount'])->toBe('1.000000000000')->and(BalanceMovement::count())->toBe(0);
    $result = $this->svc->classifyAbsence($this->request, $this->w['hr'], $this->body + ['confirm' => true]);
    $this->svc->classifyAbsence($this->request, $this->w['hr'], $this->body + ['confirm' => true]);
    expect(BalanceMovement::where('kind', 'ordinary_absence')->count())->toBe(1)->and(LeaveAllocation::count())->toBe(0)->and($this->request->fresh()->status)->toBe('rejected');
    $original = BalanceMovement::findOrFail($result['id']);
    $this->svc->reverseAbsence($original, $this->w['hr'], 'Attendance reclassified from verified correction');
    $this->svc->reverseAbsence($original, $this->w['hr'], 'Attendance reclassified from verified correction');
    expect(BalanceMovement::where('bucket', 'deduction')->sum('amount'))->toEqual(0)->and(DB::table('balance_absence_days')->where('is_active', true)->count())->toBe(0);
});
test('D22 overlapping rejected requests cannot deduct the same actual absence day twice', function () {
    $this->svc->classifyAbsence($this->request, $this->w['hr'], $this->body + ['confirm' => true]);
    $other = $this->request->replicate(['uuid']);
    $other->save();
    $body = array_replace($this->body, ['source_key' => (string) Str::uuid(), 'confirm' => true]);
    expect(fn () => $this->svc->classifyAbsence($other, $this->w['hr'], $body))->toThrow(HttpException::class);
    expect(BalanceMovement::where('kind', 'ordinary_absence')->count())->toBe(1);
});
test('D22 employees prospective requests and unsupported annual rejection never create absence obligations', function () {
    expect(fn () => $this->svc->classifyAbsence($this->request, $this->w['emp'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    $this->type->update(['code' => 'ANNUAL']);
    expect(fn () => $this->svc->classifyAbsence($this->request->fresh(), $this->w['hr'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    expect(BalanceMovement::count())->toBe(0);
});
