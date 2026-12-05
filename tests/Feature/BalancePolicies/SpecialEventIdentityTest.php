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
    $rules = config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'QA fixed shift', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $this->type = LeaveType::create(['code' => 'SPECIAL', 'name' => 'Parent death', 'special_event_key' => 'parent_death', 'deducts_from_annual_balance' => true]);
});

function sei_body($test, string $start, string $event, string $evidence): array
{
    return ['leave_type_id' => $test->type->id, 'start_date' => $start, 'end_date' => $start, 'special_event_date' => $event,
        'evidence_reference' => $evidence, 'substitute_employee_id' => $test->w['eNone']->id];
}

test('R11 two independently evidenced eligible events on the same day are two grants, and the same event is still refused', function () {
    $r = lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', sei_body($this, '2026-11-30', '2026-11-30', 'EVENT-REGISTER-0001'));
    $first = $r->assertCreated()->json('data.id');
    // Same event date, different evidence, different leave day: a genuinely distinct event.
    $second = lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', sei_body($this, '2026-12-01', '2026-11-30', 'EVENT-REGISTER-0002'))->assertCreated()->json('data.id');
    // The same event (same evidence) cannot be claimed twice, on this day or any other.
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', sei_body($this, '2026-12-02', '2026-11-30', 'EVENT-REGISTER-0001'))->assertUnprocessable();
    lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances/leave-preview?'.http_build_query(sei_body($this, '2026-12-02', '2026-11-30', 'EVENT-REGISTER-0001')))
        ->assertOk()->assertJsonPath('data.blocked.0.code', 'special_event_already_claimed');

    // The second event is never silent: HR gets one item naming the request and its distinct evidence.
    $item = BalanceReviewItem::withoutGlobalScopes()->where('subject_key', "special-event-day:$second")->first();
    expect($item)->not->toBeNull()->and($item->kind)->toBe('special_event_same_day_review')
        ->and($item->detail['evidence_reference'])->toBe('event register 0002')
        ->and($item->detail['special_event_date'])->toBe('2026-11-30')
        ->and(BalanceReviewItem::withoutGlobalScopes()->where('subject_key', "special-event-day:$first")->exists())->toBeFalse();

    // Owner decision (option C): the second claim stays pending, and no entitlement is posted for it, until HR verifies it.
    $approveAll = function (int $id) {
        $request = LeaveRequest::withoutGlobalScopes()->findOrFail($id);
        foreach ($request->workflow->steps()->where('status', 'pending')->orderBy('step_order')->get() as $step) {
            $r = lc_call($this, $this->w['saT'], 'POST', "/api/v1/leave-requests/$id/approve", ['exceptional' => true, 'step_id' => $step->id]);
            if ($r->status() !== 200) {
                return $r->status();
            }
        }

        return 200;
    };
    expect($approveAll($first))->toBe(200)
        ->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'special_leave_grant')->count())->toBe(1);
    expect($approveAll($second))->toBe(409)
        ->and(LeaveRequest::withoutGlobalScopes()->findOrFail($second)->status)->toBe('pending')
        ->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'special_leave_grant')->count())->toBe(1);
    // A free-text note that is too short does not verify it; documented HR verification does.
    expect(fn () => app(BalanceReviewService::class)->resolve($this->w['hr'], $item->id, 'ok'))->toThrow(HttpException::class);
    app(BalanceReviewService::class)->resolve($this->w['hr'], $item->id, 'Registry certificate 0002 checked: a different death than certificate 0001.');
    expect($approveAll($second))->toBe(200);
    // Each verified event carries its own one-day grant; the approved history keeps both.
    expect(BalanceMovement::withoutGlobalScopes()->where('kind', 'special_leave_grant')->count())->toBe(2)
        ->and(BalanceMovement::withoutGlobalScopes()->where('kind', 'special_leave_grant')->sum('amount'))->toEqual(2);
});

test('R11 evidence text that only differs by case, punctuation, spacing or invisible characters is the same event', function () {
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', sei_body($this, '2026-11-30', '2026-11-30', 'EVENT-REGISTER-0001'))->assertCreated();
    foreach (['event-register-0001', 'EVENT-REGISTER-0001.', "EVENT-REGISTER-0001\u{200B}", 'EVENT  REGISTER 0001', ' Event-Register-0001 ', 'EVENT/REGISTER/0001'] as $i => $variant) {
        lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', sei_body($this, '2026-12-0'.(2 + $i), '2026-11-30', $variant))->assertUnprocessable();
    }
    expect(LeaveRequest::withoutGlobalScopes()->where('special_event_date', '2026-11-30')->count())->toBe(1)
        ->and(BalanceAccountingService::normalizeEvidence("  Évent-\u{200B}Reg.  001 "))->toBe('évent reg 001')
        ->and(BalanceAccountingService::normalizeEvidence('...'))->toBeNull();
});

test('R11 normalization is limited to special-event evidence: sick-leave evidence is stored exactly as entered', function () {
    $sick = LeaveType::create(['code' => 'SICK', 'name' => 'Sick Leave', 'deducts_from_annual_balance' => false, 'requires_attachment' => true]);
    $raw = 'Clinic Rpt A-17 / Dr. Hassan';
    $id = lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', ['leave_type_id' => $sick->id, 'start_date' => '2026-11-30', 'end_date' => '2026-11-30',
        'evidence_reference' => $raw, 'substitute_employee_id' => $this->w['eNone']->id, 'reason' => 'Synthetic sick day'])->assertCreated()->json('data.id');
    expect(LeaveRequest::withoutGlobalScopes()->findOrFail($id)->evidence_reference)->toBe($raw);
    // A special-event request still stores the normalized identity.
    $event = lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', sei_body($this, '2026-12-01', '2026-12-01', 'Event Reg-0009'))->assertCreated()->json('data.id');
    expect(LeaveRequest::withoutGlobalScopes()->findOrFail($event)->evidence_reference)->toBe('event reg 0009');
});

test('V5-03 the preview carries the evidence reference in a POST body, so a distinct same-day event previews as allowed and a normalized duplicate stays blocked', function () {
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', sei_body($this, '2026-11-30', '2026-11-30', 'EVENT-REGISTER-0001'))->assertCreated();
    $preview = fn (string $evidence, ?string $token = null) => lc_call($this, $token ?? $this->w['empT'], 'POST', '/api/v1/balances/leave-preview', sei_body($this, '2026-12-01', '2026-11-30', $evidence));
    // Distinct evidence: not blocked as "already claimed" (the submission would be held for HR verification).
    $preview('EVENT-REGISTER-0002')->assertOk()->assertJsonMissingPath('data.blocked.0');
    // The same event written differently is still the same event.
    foreach (['event register 0001', 'EVENT-REGISTER-0001.', 'EVENT/REGISTER/0001'] as $same) {
        $preview($same)->assertOk()->assertJsonPath('data.blocked.0.code', 'special_event_already_claimed');
    }
    // No evidence stays ambiguous and blocks, exactly as before.
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/leave-preview', ['leave_type_id' => $this->type->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'special_event_date' => '2026-11-30'])
        ->assertOk()->assertJsonPath('data.blocked.0.code', 'special_event_already_claimed');
    // The private reference is never used from a URL query string: a GET stays ambiguous and blocking.
    lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances/leave-preview?'.http_build_query(sei_body($this, '2026-12-01', '2026-11-30', 'EVENT-REGISTER-0002')))->assertOk()->assertJsonPath('data.blocked.0.code', 'special_event_already_claimed');
    // Previewing writes nothing and grants nothing.
    expect(LeaveRequest::withoutGlobalScopes()->count())->toBe(1)->and(BalanceMovement::where('kind', 'special_event_grant')->count())->toBe(0);
    // Invalid evidence is a validation error, unauthenticated is refused, and another tenant's employee cannot preview for this one.
    $preview('x')->assertUnprocessable();
    $this->flushHeaders();
    lc_call($this, null, 'POST', '/api/v1/balances/leave-preview', sei_body($this, '2026-12-01', '2026-11-30', 'EVENT-REGISTER-0002'))->assertUnauthorized();
    $b = lc_world('b.test');
    app(TenantContext::class)->clear();
    lc_call($this, $b['empT'], 'POST', '/api/v1/balances/leave-preview', sei_body($this, '2026-12-01', '2026-11-30', 'EVENT-REGISTER-0002') + ['employee_id' => $this->w['eEmp']->id])->assertStatus(403);
    // The distinct second claim is submitted, held for HR, and posts nothing until verified (Option C is unchanged).
    app(TenantContext::class)->set($this->w['c']);
    $second = lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', sei_body($this, '2026-12-01', '2026-11-30', 'EVENT-REGISTER-0002'))->assertCreated()->json('data.id');
    expect(BalanceReviewItem::withoutGlobalScopes()->where('subject_key', "special-event-day:$second")->where('status', 'open')->exists())->toBeTrue();
});
