<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\Company;
use App\Models\CompensatoryBalance;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAdjustmentService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01']);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['overtime_minutes_basis' => 'approved_unpaid_raw_minutes']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->svc = app(BalanceAdjustmentService::class);
});
test('D18 HR adjusts existing authoritative counters in explicit units with read-only preview and once-only posting', function (string $bucket, string $field, string $delta, string $after) {
    $body = ['bucket' => $bucket, 'field' => $field, 'delta' => $delta, 'year' => 2026, 'month' => 12, 'effective_date' => '2026-12-02', 'reason' => 'Reviewed synthetic time-counter correction', 'source_key' => (string) Str::uuid(), 'evidence' => 'Approved unpaid source record QA-001', 'confirmed_unpaid' => true];
    expect($this->svc->adjust($this->w['eEmp'], $this->w['hr'], $body)['after'])->toBe($after)->and(BalanceMovement::count())->toBe(0);
    $first = $this->svc->adjust($this->w['eEmp'], $this->w['hr'], $body + ['confirm' => true]);
    expect($this->svc->adjust($this->w['eEmp'], $this->w['hr'], $body + ['confirm' => true])['id'])->toBe($first['id'])->and(BalanceMovement::count())->toBe(1)->and(Notification::count())->toBe(0);
})->with([['annual', 'allocated_days', '1.125', '1.125000000000'], ['casual', 'used_quota_days', '2', '2.000000000000'], ['sick', 'used_sick_days', '1', '1.000000000000'], ['regular', 'normal_used_hours', '60', '1.000000000000'], ['compensatory', 'total_earned_hours', '240', '4.000000000000'], ['overtime', 'earned_minutes', '60', '60.000000000000']]);
test('D18 counter API denies ordinary employees and foreign tenants and rejects unsupported financial fields', function () {
    $body = ['employee_id' => $this->w['eEmp']->id, 'bucket' => 'annual', 'field' => 'allocated_days', 'delta' => '1', 'year' => 2026, 'effective_date' => '2026-12-02', 'reason' => 'Unauthorized synthetic attempt', 'source_key' => (string) Str::uuid(), 'confirm' => true];
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/counter-adjustments', $body)->assertForbidden();
    [, $foreign] = lc_user(Company::factory()->create(), 'sysadmin');
    lc_call($this, $foreign, 'POST', '/api/v1/balances/counter-adjustments', $body)->assertNotFound();
    $body['field'] = 'base_salary';
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/counter-adjustments', $body)->assertUnprocessable();
    expect(BalanceMovement::withoutGlobalScopes()->count())->toBe(0);
});
test('D18 preview rejects a compensatory correction that would consume reserved time', function () {
    CompensatoryBalance::create(['employee_id' => $this->w['eEmp']->id, 'total_earned_hours' => '4', 'pending_permission_hours' => '3']);
    $body = ['bucket' => 'compensatory', 'field' => 'total_earned_hours', 'delta' => '-120', 'year' => 2026, 'effective_date' => '2026-12-02', 'reason' => 'Synthetic invalid reservation correction', 'source_key' => (string) Str::uuid()];
    expect(fn () => $this->svc->adjust($this->w['eEmp'], $this->w['hr'], $body))->toThrow(HttpException::class);
    expect(CompensatoryBalance::sole()->total_earned_hours)->toBe('4.000000000000');
});
