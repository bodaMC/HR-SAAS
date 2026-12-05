<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceReviewService;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->year = (int) now()->year;
    $this->w['eEmp']->update(['hire_date' => '2020-01-01']);
    $this->type = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $this->preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => $this->year.'-01-01', 'rules' => $rules]);
    $this->accounting = app(BalanceAccountingService::class);
    $this->svc = app(BalancePolicyService::class);
});

test('C2 a correction posts exact compensating adjustments atomically and keeps original grants and references', function () {
    $this->accounting->grantDue($this->w['eEmp'], now()->toDateString());
    $original = BalanceMovement::where('kind', 'annual_grant')->sole();
    expect($this->accounting->allocation($this->w['eEmp'], $this->year)->allocated_days)->toBe('21.000000000000');
    $this->preset->update(['rules' => $this->svc->rules(array_replace($this->preset->rules, ['annual_standard_days' => '24']))]);
    $data = ['preset_id' => $this->preset->id, 'reason' => 'Reviewed correction of the standard rate', 'retrospective' => true];

    $preview = $this->svc->correct($this->w['hr'], $this->policy->id, $data);
    expect($preview['preview'])->toBeTrue()->and($preview['reconciliation']['adjustments'])->toBeGreaterThan(0)->and($preview['reconciliation']['blocked'])->toBe([]);
    expect($this->accounting->allocation($this->w['eEmp'], $this->year)->allocated_days)->toBe('21.000000000000')
        ->and(BalancePolicy::withoutGlobalScopes()->findOrFail($this->policy->id)->cancelled_at)->toBeNull()
        ->and(BalanceMovement::where('kind', 'policy_rate_adjustment')->count())->toBe(0);

    $done = $this->svc->correct($this->w['hr'], $this->policy->id, $data + ['confirm' => true]);
    expect($done['unchanged'])->toBeFalse()
        ->and($this->accounting->allocation($this->w['eEmp'], $this->year)->allocated_days)->toBe('24.000000000000')
        ->and(BalanceMovement::where('kind', 'annual_grant')->sole()->id)->toBe($original->id)
        ->and($original->fresh()->balance_policy_id)->toBe($this->policy->id)
        ->and(bcadd((string) BalanceMovement::where('kind', 'policy_rate_adjustment')->sum('amount'), '0', 12))->toBe('3.000000000000');
    // A retry is a no-op: no second adjustment.
    $again = $this->svc->correct($this->w['hr'], $this->policy->id, $data + ['confirm' => true]);
    expect($again['unchanged'])->toBeTrue()
        ->and($this->accounting->allocation($this->w['eEmp'], $this->year)->allocated_days)->toBe('24.000000000000');
});

test('C2 a correction that cannot reconcile is not activated at all', function () {
    $this->accounting->grantDue($this->w['eEmp'], now()->toDateString());
    $this->preset->update(['rules' => $this->svc->rules(array_replace($this->preset->rules, ['annual_standard_days' => '24']))]);
    // An approved termination marker blocks rate reconciliation for the year.
    BalanceMovement::create(['employee_id' => $this->w['eEmp']->id, 'balance_policy_id' => $this->policy->id, 'kind' => 'end_service_marker', 'bucket' => 'annual', 'unit' => 'days', 'amount' => '0',
        'source_key' => 'test-end-marker', 'effective_date' => now()->toDateString(), 'metadata' => ['year' => $this->year]]);
    $data = ['preset_id' => $this->preset->id, 'reason' => 'Reviewed correction of the standard rate', 'retrospective' => true];
    expect($this->svc->correct($this->w['hr'], $this->policy->id, $data)['can_activate'])->toBeFalse();
    expect(fn () => $this->svc->correct($this->w['hr'], $this->policy->id, $data + ['confirm' => true]))->toThrow(HttpException::class);
    expect(BalancePolicy::withoutGlobalScopes()->findOrFail($this->policy->id)->cancelled_at)->toBeNull()
        ->and(BalancePolicy::withoutGlobalScopes()->count())->toBe(1)
        ->and(BalanceMovement::where('kind', 'policy_rate_adjustment')->count())->toBe(0);
});

test('C3 ending a policy reports approved later requests and coverage gaps, keeps their snapshot, raises a review item, and refuses pending ones', function () {
    $this->accounting->grantDue($this->w['eEmp'], now()->toDateString());
    $to = now()->addDays(10)->toDateString();
    $mk = fn (string $status) => LeaveRequest::factory()->create(['employee_id' => $this->w['eEmp']->id, 'leave_type_id' => $this->type->id, 'start_date' => now()->addDays(20)->toDateString(), 'end_date' => now()->addDays(21)->toDateString(), 'status' => $status, 'balance_policy_id' => $this->policy->id]);
    $pending = $mk('pending');
    expect(fn () => $this->svc->end($this->w['hr'], $this->policy->id, ['effective_to' => $to, 'reason' => 'Reviewed policy end', 'confirm' => true, 'acknowledge_coverage_gap' => true]))->toThrow(HttpException::class);
    expect(BalancePolicy::findOrFail($this->policy->id)->effective_to)->toBeNull();
    $pending->update(['status' => 'cancelled']);
    $approved = $mk('approved');
    $before = BalanceMovement::count();
    $args = ['effective_to' => $to, 'reason' => 'Reviewed policy end'];
    $preview = $this->svc->end($this->w['hr'], $this->policy->id, $args);
    expect($preview['preview'])->toBeTrue()->and($preview['approved_after_end']['leave_requests'])->toBe(1)->and($preview['coverage_gap'])->toBeTrue();
    expect(fn () => $this->svc->end($this->w['hr'], $this->policy->id, $args + ['confirm' => true]))->toThrow(HttpException::class);
    expect(BalancePolicy::findOrFail($this->policy->id)->effective_to)->toBeNull();
    $done = $this->svc->end($this->w['hr'], $this->policy->id, $args + ['confirm' => true, 'acknowledge_coverage_gap' => true]);
    expect($done['balance_reconciliation_required'])->toBeTrue()->and(BalancePolicy::findOrFail($this->policy->id)->effective_to->toDateString())->toBe($to)
        ->and($approved->fresh()->balance_policy_id)->toBe($this->policy->id)->and($approved->fresh()->status)->toBe('approved')
        // R03: the only movement an end posts is the exact compensation of the advance now reaching past the end;
        // the approved request's own snapshot and postings are untouched.
        ->and(BalanceMovement::count())->toBe($before + 1)->and(BalanceMovement::where('kind', 'policy_rate_adjustment')->count())->toBe(1);
    $item = BalanceReviewItem::where('kind', 'policy_end_approved_after')->sole();
    expect($item->status)->toBe('open');
    // An item of this kind cannot be closed without documented evidence.
    expect(fn () => app(BalanceReviewService::class)->resolve($this->w['hr'], $item->id, 'ok'))->toThrow(HttpException::class);
    app(BalanceReviewService::class)->resolve($this->w['hr'], $item->id, 'Reviewed: approved requests keep their original snapshot');
    expect($item->fresh()->status)->toBe('resolved');
});

test('C4 a future version that owns requests or movements cannot be cancelled, an empty one can and restores its predecessor', function () {
    $start = now()->addYear()->startOfYear();
    $this->policy->update(['effective_to' => $start->copy()->subDay()->toDateString()]);
    $future = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => $start->toDateString(), 'previous_effective_to' => null, 'rules' => $this->preset->rules, 'previous_policy_id' => $this->policy->id]);
    $request = LeaveRequest::factory()->create(['employee_id' => $this->w['eEmp']->id, 'leave_type_id' => $this->type->id, 'start_date' => $future->effective_from->toDateString(), 'end_date' => $future->effective_from->copy()->addDay()->toDateString(), 'status' => 'pending', 'balance_policy_id' => $future->id]);
    expect(fn () => $this->svc->cancel($this->w['hr'], $future->id, 'Reviewed cancellation'))->toThrow(HttpException::class);
    expect($future->fresh()->cancelled_at)->toBeNull();
    $request->update(['status' => 'cancelled']);
    expect(fn () => $this->svc->cancel($this->w['hr'], $future->id, 'Reviewed cancellation'))->toThrow(HttpException::class);
    $request->delete();
    $this->svc->cancel($this->w['hr'], $future->id, 'Reviewed cancellation');
    expect($future->fresh()->cancelled_at)->not->toBeNull();
});

test('C4 a future version that owns balance movements but no requests cannot be cancelled either', function () {
    $start = now()->addYear()->startOfYear();
    $this->policy->update(['effective_to' => $start->copy()->subDay()->toDateString()]);
    $future = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => $start->toDateString(), 'previous_effective_to' => null, 'rules' => $this->preset->rules, 'previous_policy_id' => $this->policy->id]);
    expect($this->svc->attachments($future))->toMatchArray(['leave_requests' => 0, 'permission_requests' => 0, 'pending_requests' => 0, 'movements' => 0]);
    BalanceMovement::create(['employee_id' => $this->w['eEmp']->id, 'balance_policy_id' => $future->id, 'kind' => 'annual_grant', 'bucket' => 'annual', 'unit' => 'days', 'amount' => '21', 'effective_date' => $start->toDateString(), 'coverage_from' => $start->toDateString(), 'coverage_to' => $start->copy()->endOfYear()->toDateString(), 'reason' => 'test', 'created_by' => $this->w['hr']->id, 'source_key' => 'test-c4-movement', 'metadata' => ['year' => $start->year]]);
    expect(fn () => $this->svc->cancel($this->w['hr'], $future->id, 'Reviewed cancellation'))->toThrow(HttpException::class);
    expect($future->fresh()->cancelled_at)->toBeNull();
    // The predecessor keeps its shortened effective_to: an owned version is history and must be corrected, not cancelled.
    expect($this->policy->fresh()->effective_to->toDateString())->toBe($start->copy()->subDay()->toDateString());
});
