<?php

// Phase 4.2.1 Stage 1 regression tests. WRITTEN BUT NOT EXECUTED: the authoring environment had no PHP or PostgreSQL.

use App\Models\AuditLog;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceDebtService;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01']);
    $this->type = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $this->preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => now()->addMonth()->toDateString(), 'rules' => $rules]);
    $this->svc = app(BalancePolicyService::class);
    $this->leave = fn (string $status, ?string $from = null) => LeaveRequest::create(['employee_id' => $this->w['eEmp']->id, 'leave_type_id' => $this->type->id,
        'start_date' => $from ?? now()->addMonths(2)->toDateString(), 'end_date' => $from ?? now()->addMonths(2)->toDateString(), 'calendar_days_count' => 1, 'deducted_leave_days' => 1, 'status' => $status, 'reason' => 'Synthetic']);
});

test('C4 a version that owns requests cannot be cancelled and an empty future version still can', function () {
    $request = ($this->leave)('approved');
    $request->forceFill(['balance_policy_id' => $this->policy->id])->save();
    expect(fn () => $this->svc->cancel($this->w['hr'], $this->policy->id, 'Attempt to erase attached history'))->toThrow(HttpException::class);
    expect(BalancePolicy::withoutGlobalScopes()->findOrFail($this->policy->id)->cancelled_at)->toBeNull();
    $request->forceFill(['balance_policy_id' => null])->save();
    $this->svc->cancel($this->w['hr'], $this->policy->id, 'Withdraw an unused planned version');
    expect(BalancePolicy::withoutGlobalScopes()->findOrFail($this->policy->id)->cancelled_at)->not->toBeNull();
});

test('C3 ending a version reports a coverage gap, requires acknowledgement and records approved requests after the end date', function () {
    $request = ($this->leave)('approved');
    $request->forceFill(['balance_policy_id' => $this->policy->id])->save();
    $end = now()->addMonths(1)->addDays(5)->toDateString();
    $preview = $this->svc->end($this->w['hr'], $this->policy->id, ['effective_to' => $end, 'reason' => 'Plan the end of this version']);
    expect($preview['coverage_gap'])->toBeTrue()->and($preview['approved_after_end']['leave_requests'])->toBe(1);
    expect(fn () => $this->svc->end($this->w['hr'], $this->policy->id, ['effective_to' => $end, 'reason' => 'Plan the end of this version', 'confirm' => true]))->toThrow(HttpException::class);
    $done = $this->svc->end($this->w['hr'], $this->policy->id, ['effective_to' => $end, 'reason' => 'Plan the end of this version', 'confirm' => true, 'acknowledge_coverage_gap' => true]);
    expect($done['balance_reconciliation_required'])->toBeTrue()
        ->and(BalanceReviewItem::where('kind', 'policy_end_approved_after')->count())->toBe(1)
        ->and($request->fresh()->balance_policy_id)->toBe($this->policy->id);
});

test('C2 a correction preserves attached history, refuses rules it cannot reconcile and waits for pending requests', function () {
    $request = ($this->leave)('approved');
    $request->forceFill(['balance_policy_id' => $this->policy->id])->save();
    $this->preset->update(['rules' => $this->svc->rules(array_replace($this->preset->rules, ['annual_standard_days' => '24']))]);
    $data = ['preset_id' => $this->preset->id, 'reason' => 'Reviewed correction with preserved history', 'retrospective' => true];
    $preview = $this->svc->correct($this->w['hr'], $this->policy->id, $data);
    expect($preview['preview'])->toBeTrue()->and($preview['reconciliation_required'])->toBeTrue()->and($preview['historical_records_preserved'])->toBeTrue()
        ->and($preview['can_activate'])->toBeTrue()->and(BalancePolicy::withoutGlobalScopes()->findOrFail($this->policy->id)->cancelled_at)->toBeNull();
    $done = $this->svc->correct($this->w['hr'], $this->policy->id, $data + ['confirm' => true]);
    expect($done['balance_reconciliation_required'])->toBeFalse()
        ->and($request->fresh()->balance_policy_id)->toBe($this->policy->id)
        ->and(BalancePolicy::withoutGlobalScopes()->findOrFail($this->policy->id)->rules['annual_standard_days'])->not->toBe('24');
    // A pending request attached to the new version must be decided first.
    $pending = ($this->leave)('pending', now()->addMonths(3)->toDateString());
    $pending->forceFill(['balance_policy_id' => $done['policy']->id])->save();
    $this->preset->update(['rules' => $this->svc->rules(array_replace($this->preset->rules, ['annual_standard_days' => '25']))]);
    expect(fn () => $this->svc->correct($this->w['hr'], $done['policy']->id, $data + ['confirm' => true]))->toThrow(HttpException::class);
    // A rule whose historical effect has no exact compensating reconciliation cannot be corrected over history.
    $pending->forceFill(['balance_policy_id' => null])->save();
    $request->forceFill(['balance_policy_id' => $done['policy']->id])->save();
    $this->preset->update(['rules' => $this->svc->rules(array_replace($this->preset->rules, ['annual_standard_days' => '25', 'sick_annual_days' => '9']))]);
    expect(fn () => $this->svc->correct($this->w['hr'], $done['policy']->id, $data + ['confirm' => true]))->toThrow(HttpException::class);
});

test('C5 reordered map rules are not treated as customizations', function () {
    $same = new ReflectionMethod(BalancePolicyService::class, 'same');
    $same->setAccessible(true);
    expect($same->invoke(null, ['b' => '1', 'a' => ['y' => 2, 'x' => 1]], ['a' => ['x' => 1, 'y' => 2], 'b' => '1']))->toBeTrue()
        ->and($same->invoke(null, [60, 120], [120, 60]))->toBeFalse();
});

test('F5 review items deduplicate by key, count repeats and reopen after resolution', function () {
    $c = $this->w['c']->id;
    $first = BalanceReviewItem::raise($c, 'entitlement_job_step_failed', 'nightly:1:2026:grant', ['step' => 'grant']);
    $again = BalanceReviewItem::raise($c, 'entitlement_job_step_failed', 'nightly:1:2026:grant', ['step' => 'grant']);
    expect($again->id)->toBe($first->id)->and($again->occurrences)->toBe(2);
    BalanceReviewItem::resolveKey($c, 'nightly:1:2026:grant', $this->w['hr']->id, 'Reviewed');
    expect(BalanceReviewItem::where('status', 'open')->count())->toBe(0)
        ->and(BalanceReviewItem::raise($c, 'entitlement_job_step_failed', 'nightly:1:2026:grant', [])->status)->toBe('open');
});

test('F3 D02 an employee without balance administration rights cannot administer their own balance and gets no movement', function () {
    $body = ['employee_id' => $this->w['eEmp']->id, 'year' => 2026, 'amount' => '1', 'effective_date' => now()->toDateString(), 'reason' => 'Attempted self award', 'source_key' => (string) Str::uuid()];
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/adjustments', $body)->assertForbidden();
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/qualifications', ['employee_id' => $this->w['eEmp']->id])->assertForbidden();
    expect(BalanceMovement::withoutGlobalScopes()->count())->toBe(0);
});

test('F3 D02 an authorized HR user can administer their own balance and the action is audited with the actor and reason', function () {
    $hrEmployee = $this->w['eHr'];
    $hrEmployee->update(['hire_date' => '2020-01-01']);
    $this->policy->forceFill(['effective_from' => now()->year.'-01-01'])->save();
    $body = ['employee_id' => $hrEmployee->id, 'year' => (int) now()->year, 'amount' => '1', 'effective_date' => now()->toDateString(), 'reason' => 'Authorized HR self-administration with reason', 'source_key' => (string) Str::uuid(), 'confirm' => true];
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/adjustments', $body)->assertOk();
    $movement = BalanceMovement::withoutGlobalScopes()->where('employee_id', $hrEmployee->id)->where('kind', 'manual_adjustment')->first();
    expect($movement)->not->toBeNull()->and($movement->created_by)->toBe($this->w['hr']->id);
    expect(AuditLog::withoutGlobalScopes()->where('user_id', $this->w['hr']->id)->where('action', 'like', 'balance.%')->exists())->toBeTrue();
    // An unauthorized colleague still cannot do the same for themselves or others.
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/adjustments', ['employee_id' => $this->w['eEmp']->id] + $body)->assertForbidden();
});

test('rules validation stays backward compatible when a payload or stored version lacks the non-earning status rule', function () {
    $legacy = $this->preset->rules;
    unset($legacy['entitlement_non_earning_statuses']);
    $normalized = $this->svc->rules($legacy);
    expect($normalized['entitlement_non_earning_statuses'])->toBe([]);
    expect(fn () => $this->svc->rules(array_replace($legacy, ['entitlement_non_earning_statuses' => ['terminated']])))->toThrow(ValidationException::class);
    // A stored version without the key is the same version when the rule is empty, so no spurious new version appears.
    $rules = $normalized;
    unset($rules['entitlement_non_earning_statuses']);
    ksort($rules);
    $this->policy->forceFill(['rules' => $rules, 'rules_hash' => hash('sha256', json_encode($rules)), 'effective_from' => '2020-01-01'])->save();
    $this->preset->update(['rules' => $legacy]);
    expect($this->svc->correct($this->w['hr'], $this->policy->id, ['preset_id' => $this->preset->id, 'reason' => 'Compatibility check of unchanged rules', 'retrospective' => true, 'confirm' => true])['unchanged'])->toBeTrue();
});

test('C1 linked debt refunds on request reversal need a tenant actor and use the transition actor', function () {
    $accounting = app(BalanceAccountingService::class);
    $allocation = $accounting->allocation($this->w['eEmp'], 2026);
    $allocation->update(['allocated_days' => '2', 'used_days' => '5']);
    $policy = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'rules' => $this->preset->rules]);
    $request = ($this->leave)('approved', '2026-08-02');
    $request->forceFill(['balance_policy_id' => $policy->id, 'balance_postings' => [['version' => 2, 'model' => LeaveAllocation::class, 'id' => $allocation->id, 'leave_type_id' => $this->type->id, 'year' => 2026, 'month' => null, 'changes' => ['used_days' => '5.000000000000']]]])->save();
    $debt = app(BalanceDebtService::class);
    $body = ['request_id' => $request->id, 'amount' => '3', 'effective_date' => '2026-08-31', 'payroll_period' => '2026-08', 'reason' => 'HR selected collection of the original annual debt', 'source_key' => (string) Str::uuid(), 'confirm' => true];
    $debt->settle($this->w['eEmp'], $this->w['hr'], $body);
    expect(fn () => $debt->reverseForRequest($request->fresh()))->toThrow(HttpException::class)
        ->and(BalanceMovement::where('kind', 'annual_debt_refund')->count())->toBe(0);
    $debt->reverseForRequest($request->fresh(), $this->w['hr']);
    expect(BalanceMovement::where('kind', 'annual_debt_refund')->count())->toBe(1);
});
