<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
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
    // Strict Ramadan mode. The policy window covers 1-10 February; the calendar is corrected later in the test.
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['ramadan_windows' => [['from' => '2026-02-01', 'to' => '2026-02-10']]]);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'QA fixed shift', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    CompensatoryBalance::create(['employee_id' => $this->w['eEmp']->id, 'total_earned_hours' => '8']);
    OvertimeTimeBalance::create(['employee_id' => $this->w['eEmp']->id, 'earned_minutes' => 480]);
});

function rv_body(string $date): array
{
    return ['type' => 'normal', 'date' => $date, 'start_time' => '09:00', 'end_time' => '10:00', 'duration_hours' => 1, 'duration_minutes' => 60];
}
function rv_approve($test, int $id)
{
    $request = PermissionRequest::withoutGlobalScopes()->findOrFail($id);
    $step = $request->workflow->steps()->orderBy('step_order')->first();

    return lc_call($test, $test->w['saT'], 'POST', "/api/v1/permission-requests/$id/approve", ['step_id' => $step->id, 'exceptional' => true]);
}

test('R05 a pending permission that a corrected Ramadan calendar now covers cannot finalize or post', function () {
    $id = lc_call($this, $this->w['empT'], 'POST', '/api/v1/permission-requests', rv_body('2026-02-17'))->assertCreated()->json('data.id');
    $movements = BalanceMovement::count();

    // HR confirms the full window: 17 February is now inside the strict Ramadan window.
    lc_call($this, $this->w['saT'], 'POST', '/api/v1/work-policies/holidays', ['name' => 'Ramadan 2026', 'name_ar' => 'رمضان ٢٠٢٦', 'start_date' => '2026-02-01', 'end_date' => '2026-02-28', 'kind' => 'ramadan', 'confirmation_status' => 'confirmed'])->assertCreated();

    // The change names the affected pending request, one item per request.
    $item = BalanceReviewItem::withoutGlobalScopes()->where('subject_key', 'like', 'ramadan-request:'.$id.':%')->first();
    expect($item)->not->toBeNull()->and((int) $item->detail['permission_request_id'])->toBe($id)
        ->and($item->detail['date'])->toBe('2026-02-17');

    $blocked = rv_approve($this, $id);
    expect($blocked->status())->toBe(409);
    expect($blocked->json('message'))->toContain('permission_ramadan');
    expect(PermissionRequest::withoutGlobalScopes()->find($id)->status)->toBe('pending')
        ->and(BalanceMovement::count())->toBe($movements)
        // The submission's pending reservation is untouched; nothing was approved, posted or settled.
        ->and(PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_used_hours)->toBe('0.000000000000')
        ->and(PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_pending_hours)->toBe('1.000000000000');

    // Correcting the calendar back releases the request: it approves and posts exactly once.
    $holiday = DB::table('company_holidays')->where('company_id', $this->w['c']->id)->where('kind', 'ramadan')->first();
    lc_call($this, $this->w['saT'], 'PUT', "/api/v1/work-policies/holidays/$holiday->id", ['name' => 'Ramadan 2026', 'start_date' => '2026-02-01', 'end_date' => '2026-02-10', 'kind' => 'ramadan', 'confirmation_status' => 'confirmed'])->assertOk();
    rv_approve($this, $id)->assertOk();
    expect(PermissionRequest::withoutGlobalScopes()->find($id)->status)->toBe('approved')
        ->and(PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_used_hours)->toBe('1.000000000000');
});

test('R05 an unrelated date and a request outside the corrected window are unaffected', function () {
    $inside = lc_call($this, $this->w['empT'], 'POST', '/api/v1/permission-requests', rv_body('2026-02-17'))->assertCreated()->json('data.id');
    $other = lc_call($this, $this->w['empT'], 'POST', '/api/v1/permission-requests', rv_body('2026-03-03'))->assertCreated()->json('data.id');
    lc_call($this, $this->w['saT'], 'POST', '/api/v1/work-policies/holidays', ['name' => 'Ramadan 2026', 'start_date' => '2026-02-01', 'end_date' => '2026-02-28', 'kind' => 'ramadan', 'confirmation_status' => 'confirmed'])->assertCreated();
    expect(rv_approve($this, $inside)->status())->toBe(409);
    rv_approve($this, $other)->assertOk();
    expect(PermissionRequest::withoutGlobalScopes()->find($other)->status)->toBe('approved');
});

test('R05 an already approved permission and its postings are never rewritten by a later calendar change', function () {
    $approved = lc_call($this, $this->w['empT'], 'POST', '/api/v1/permission-requests', rv_body('2026-03-03'))->assertCreated()->json('data.id');
    rv_approve($this, $approved)->assertOk();
    $before = BalanceMovement::withoutGlobalScopes()->orderBy('id')->get(['id', 'bucket', 'amount', 'effective_date'])->toArray();
    $used = PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_used_hours;

    // The window is later widened to cover both the pending February date and the already approved March one.
    lc_call($this, $this->w['saT'], 'POST', '/api/v1/work-policies/holidays', ['name' => 'Ramadan 2026', 'start_date' => '2026-02-01', 'end_date' => '2026-03-03', 'kind' => 'ramadan', 'confirmation_status' => 'confirmed'])->assertCreated();

    expect(BalanceMovement::withoutGlobalScopes()->orderBy('id')->get(['id', 'bucket', 'amount', 'effective_date'])->toArray())->toEqual($before)
        ->and(PermissionRequest::withoutGlobalScopes()->find($approved)->status)->toBe('approved')
        ->and(PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_used_hours)->toBe($used);
});
