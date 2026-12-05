<?php

use App\Models\BalancePolicy;
use App\Models\CasualLeaveTracker;
use App\Models\CompensatoryBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Workflow\RequestBalancePostings;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

test('D10 approved emergency departure credits evidenced worked minutes once and cancellation reverses annual casual and worked-time effects together', function () {
    $w = lc_world();
    app(TenantContext::class)->set($w['c']);
    $annual = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $casual = LeaveType::create(['code' => 'CASUAL', 'name' => 'Casual']);
    $preset = PolicyPreset::factory()->create(['rules' => config('balance_presets.templates.misrconsult.rules')]);
    $policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $preset->rules]);
    $svc = app(BalanceAccountingService::class);
    $allocation = $svc->allocation($w['eEmp'], 2026);
    $allocation->update(['allocated_days' => '5']);
    $allocation->used_days = '1';
    $aPosting = RequestBalancePostings::save($allocation);
    $tracker = CasualLeaveTracker::create(['employee_id' => $w['eEmp']->id, 'year' => 2026, 'max_quota_days' => '7']);
    $tracker->used_quota_days = '1';
    $cPosting = RequestBalancePostings::save($tracker);
    $request = LeaveRequest::factory()->approved()->create(['employee_id' => $w['eEmp']->id, 'leave_type_id' => $casual->id, 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'deducted_leave_days' => '1']);
    $request->balance_policy_id = $policy->id;
    $request->balance_postings = [$aPosting, $cPosting];
    $request->save();
    $body = ['worked_minutes' => 240, 'evidence' => 'HR-reviewed synthetic attendance entry QA-only', 'reason' => 'Approved emergency departure review'];
    lc_call($this, $w['empT'], 'POST', "/api/v1/balances/emergency/$request->id", $body)->assertForbidden();
    lc_call($this, $w['hrT'], 'POST', "/api/v1/balances/emergency/$request->id", $body)->assertOk()->assertJsonPath('data.amount', '240.000000000000');
    lc_call($this, $w['hrT'], 'POST', "/api/v1/balances/emergency/$request->id", $body)->assertOk();
    expect(CompensatoryBalance::withoutGlobalScopes()->sole()->total_earned_hours)->toBe('4.000000000000');
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed original linked emergency reversal'])->assertOk();
    lc_call($this, $w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Repeated cancellation'])->assertConflict();
    expect($allocation->fresh()->used_days)->toBe('0.000000000000')->and($tracker->fresh()->used_quota_days)->toBe('0.000000000000')
        ->and(CompensatoryBalance::withoutGlobalScopes()->sole()->total_earned_hours)->toBe('0.000000000000');
});
