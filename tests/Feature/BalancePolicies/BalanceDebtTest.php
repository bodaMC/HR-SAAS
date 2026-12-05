<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceDebtService;
use App\Services\Workflow\RequestBalancePostings;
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
    $type = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->accounting = app(BalanceAccountingService::class);
    $this->allocation = $this->accounting->allocation($this->w['eEmp'], 2026);
    $this->allocation->update(['allocated_days' => '2', 'used_days' => '5']);
    $this->request = LeaveRequest::create(['employee_id' => $this->w['eEmp']->id, 'leave_type_id' => $type->id, 'start_date' => '2026-08-02', 'end_date' => '2026-08-06', 'calendar_days_count' => 5, 'deducted_leave_days' => 5, 'status' => 'approved', 'reason' => 'Synthetic approved annual source']);
    $this->request->forceFill(['balance_policy_id' => $policy->id,
        'balance_postings' => [['version' => 2, 'model' => LeaveAllocation::class, 'id' => $this->allocation->id, 'leave_type_id' => $type->id, 'year' => 2026, 'month' => null, 'changes' => ['used_days' => '5.000000000000']]]])->save();
    $this->svc = app(BalanceDebtService::class);
    $this->body = ['request_id' => $this->request->id, 'amount' => '3', 'effective_date' => '2026-08-31', 'payroll_period' => '2026-08', 'reason' => 'HR selected collection of the original annual debt', 'source_key' => (string) Str::uuid()];
});
test('D19 annual debt collection pairs a balance credit and time obligation once and refunds both on original cancellation', function () {
    $preview = $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body);
    expect($preview['after'])->toBe('0.000000000000')->and($this->allocation->fresh()->remainingExact(false))->toBe('-3.000000000000');
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    expect($this->allocation->fresh()->remainingExact(false))->toBe('0.000000000000')->and(BalanceMovement::where('kind', 'annual_debt_obligation')->count())->toBe(1);
    RequestBalancePostings::reverse($this->request, $this->w['hr']);
    expect($this->allocation->fresh()->remainingExact(false))->toBe('2.000000000000')->and(BalanceMovement::where('bucket', 'deduction')->sum('amount'))->toEqual(0);
    $this->svc->reverseForRequest($this->request, $this->w['hr']);
    expect(BalanceMovement::where('kind', 'annual_debt_refund')->count())->toBe(1);
});
test('D19 a future grant offsets other debt without refunding already settled consumption and explicit correction retains original history', function () {
    $result = $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]);
    $this->allocation->fresh()->update(['allocated_days' => '26']);
    expect($this->allocation->fresh()->remainingExact(false))->toBe('21.000000000000');
    $this->svc->cancel($this->w['hr'], $result['id'], 'Reverse the separately approved collection');
    $this->svc->cancel($this->w['hr'], $result['id'], 'Idempotent administrative retry');
    expect($this->allocation->fresh()->remainingExact(false))->toBe('18.000000000000')->and(BalanceMovement::where('bucket', 'deduction')->sum('amount'))->toEqual(0);
});
test('D19 employees and overcollection are denied and a pending source never creates a payroll obligation', function () {
    expect(fn () => $this->svc->settle($this->w['eEmp'], $this->w['emp'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    expect(fn () => $this->svc->settle($this->w['eEmp'], $this->w['hr'], array_replace($this->body, ['amount' => '4', 'confirm' => true])))->toThrow(HttpException::class);
    $this->request->update(['status' => 'pending']);
    expect(fn () => $this->svc->settle($this->w['eEmp'], $this->w['hr'], $this->body + ['confirm' => true]))->toThrow(HttpException::class);
    expect(BalanceMovement::count())->toBe(0);
});
