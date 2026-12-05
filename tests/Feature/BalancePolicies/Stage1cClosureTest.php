<?php

use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\LeaveType;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\PolicyPreset;
use App\Models\SickLeaveTracker;
use App\Services\Leave\SickLeaveService;
use App\Services\Workflow\RequestBalancePostings;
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
    $this->w['eNone']->update(['department_id' => $this->w['eEmp']->department_id]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['special_day_basis' => 'working']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
});

test('D13 two working days starting Thursday are Thursday and Sunday, and a distinct event of the same kind is not suppressed', function () {
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $type = LeaveType::create(['code' => 'SPECIAL', 'name' => 'Marriage', 'special_event_key' => 'marriage']);
    $q = fn (string $to, string $event) => '/api/v1/balances/leave-preview?'.http_build_query(['leave_type_id' => $type->id, 'start_date' => '2026-12-03', 'end_date' => $to, 'special_event_date' => $event, 'evidence_reference' => 'HR-register-QA-D13', 'substitute_employee_id' => $this->w['eNone']->id]);
    $two = lc_call($this, $this->w['empT'], 'GET', $q('2026-12-06', '2026-12-01'))->assertOk();
    $three = lc_call($this, $this->w['empT'], 'GET', $q('2026-12-07', '2026-12-01'))->assertOk();

    expect($two->json('data.blocked'))->toBe([])->and($three->json('data.blocked.0.code'))->toBe('special_grant_exceeded');
    $body = ['leave_type_id' => $type->id, 'start_date' => '2026-12-03', 'end_date' => '2026-12-06', 'special_event_date' => '2026-12-01', 'evidence_reference' => 'HR-register-QA-D13', 'substitute_employee_id' => $this->w['eNone']->id];
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', $body)->assertCreated();
    $again = array_replace($body, ['start_date' => '2026-12-13', 'end_date' => '2026-12-14']);
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', $again)->assertUnprocessable();
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', array_replace($again, ['special_event_date' => '2026-12-10', 'evidence_reference' => 'HR-register-QA-D13-second']))->assertCreated();
});

test('S4 worked-time credit that has been consumed as permission time cannot be reversed', function () {
    $balance = CompensatoryBalance::create(['employee_id' => $this->w['eEmp']->id, 'total_earned_hours' => '8']);
    $posting = ['model' => CompensatoryBalance::class, 'id' => $balance->id, 'year' => $balance->year, 'month' => $balance->month, 'leave_type_id' => $balance->leave_type_id, 'version' => 2, 'changes' => ['total_earned_hours' => '3.000000000000']];
    $balance->update(['used_as_permission_hours' => '6']);
    $request = PermissionRequest::factory()->create(['employee_id' => $this->w['eEmp']->id, 'balance_postings' => [$posting]]);
    expect(fn () => RequestBalancePostings::reverse($request))->toThrow(HttpException::class);
    expect($balance->fresh()->total_earned_hours)->toBe('8.000000000000');
    $balance->update(['used_as_permission_hours' => '1']);
    RequestBalancePostings::reverse($request);
    expect($balance->fresh()->total_earned_hours)->toBe('5.000000000000');
});

test('D11 July 1 hire: 3.5 sick days allowed, 9.5 used gives 6 excess days and 1.5 liability at the quarter-day factor', function () {
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $this->w['eEmp']->update(['hire_date' => '2026-07-01']);
    $rules = array_replace($this->policy->rules, ['sick_grant_timing' => 'on_hire_prorated']);
    $this->policy->update(['rules' => $rules]);
    $sick = app(SickLeaveService::class);
    expect($sick->allowance($this->w['eEmp'], 2026, $this->policy->fresh()))->toBe('3.500000000000');
    $sick->recordApprovedSickDays($this->w['eEmp'], 2026, 9.5, $this->policy->fresh());
    $tracker = SickLeaveTracker::where('employee_id', $this->w['eEmp']->id)->sole();
    expect($tracker->policy_threshold_days)->toBe('3.500000000000')->and($tracker->excess_sick_days)->toBe('6.000000000000')->and($tracker->total_penalty_deduction_days)->toBe('1.500000000000');
});

test('S5 historical evidence stays in hundredths: finer inputs are bounded by the rounded cap and never exceed it', function () {
    $balance = PermissionMonthlyBalance::create(['employee_id' => $this->w['eEmp']->id, 'year' => 2026, 'month' => 12, 'normal_used_hours' => '2']);
    $request = PermissionRequest::factory()->create(['employee_id' => $this->w['eEmp']->id, 'type' => 'normal', 'date' => '2026-12-07', 'duration_hours' => '0.3333']);
    $make = fn (int $amount) => RequestBalancePostings::fromEvidence($request, [['bucket' => 'normal', 'id' => $balance->id, 'amount' => $amount]]);
    expect($make(33)[0]['changes'])->toBe(['normal_used_hours' => 33]);
    expect(fn () => $make(34))->toThrow(HttpException::class);
});
