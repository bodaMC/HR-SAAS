<?php

use App\Models\ApprovalRoute;
use App\Models\BalancePolicy;
use App\Models\OrgPosition;
use App\Models\OrgPositionAssignment;
use App\Models\PermissionRequest;
use App\Models\PolicyPreset;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

test('closure unused preset removal previews dependencies and requires the exact reviewed state', function () {
    $w = lc_world('closure-preset.test');
    $id = lc_call($this, $w['hrT'], 'POST', '/api/v1/work-policies/balance/presets',
        ['key' => 'clean', 'name' => 'Misrconsult', 'template_key' => 'misrconsult'])->assertCreated()->json('data.id');
    $url = "/api/v1/work-policies/balance/presets/$id/remove";
    $preview = lc_call($this, $w['hrT'], 'POST', $url, ['reason' => 'Reviewed duplicate cleanup'])->assertOk();
    $preview->assertJsonPath('data.action', 'delete')->assertJsonPath('data.policy_versions', 0);
    expect(PolicyPreset::withoutGlobalScopes()->find($id))->not->toBeNull();
    lc_call($this, $w['empT'], 'POST', $url, ['reason' => 'Unauthorized deletion'])->assertForbidden();
    lc_call($this, $w['hrT'], 'POST', $url, ['reason' => 'Reviewed duplicate cleanup', 'confirm' => true,
        'preview_fingerprint' => 'stale'])->assertConflict();
    lc_call($this, $w['hrT'], 'POST', $url, ['reason' => 'Reviewed duplicate cleanup', 'confirm' => true,
        'preview_fingerprint' => $preview->json('data.preview_fingerprint')])->assertOk();
    expect(PolicyPreset::withoutGlobalScopes()->find($id))->toBeNull();
});

test('closure HR calendar configuration enables employee submission and route replacement preserves pending workflows', function () {
    $this->travelTo(Carbon::parse('2026-12-05 12:00:00'));
    $w = lc_world('closure-calendar.test');
    lc_role($w['c'], ['work_policies.view', 'work_policies.manage', 'approval_routes.view', 'approval_routes.manage'], $w['hr']);
    app(TenantContext::class)->set($w['c']);
    $w['eHr']->update(['user_id' => null]);
    $w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $top = OrgPosition::create(['code' => 'C-TOP', 'title' => 'Top', 'kind' => 'position', 'status' => 'active']);
    $manager = OrgPosition::create(['code' => 'C-MGR', 'title' => 'Manager', 'kind' => 'position', 'status' => 'active', 'parent_id' => $top->id]);
    $position = OrgPosition::create(['code' => 'C-EMP', 'title' => 'Employee', 'kind' => 'position', 'status' => 'active', 'parent_id' => $manager->id]);
    foreach ([[$manager, $w['eHr2']], [$position, $w['eEmp']]] as [$pos, $employee]) {
        OrgPositionAssignment::create(['position_id' => $pos->id, 'employee_id' => $employee->id, 'type' => 'primary',
            'starts_on' => '2020-01-01', 'status' => 'active', 'is_primary_placement' => true]);
    }
    $rules = config('balance_presets.templates.misrconsult.rules');
    $rules['ramadan_windows'] = [];
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    app(TenantContext::class)->clear();
    lc_call($this, $w['hrT'], 'POST', '/api/v1/work-policies/schedules', ['name' => 'Synthetic flexible schedule',
        'kind' => 'standard', 'is_default' => true, 'working_days' => [0, 1, 2, 3, 4], 'daily_minutes' => 540,
        'start_time' => '08:30', 'attendance_type' => 'flexible', 'earliest_start_time' => '07:30', 'effective_from' => '2026-01-01'])->assertCreated();
    $route = ['confirm' => true, 'steps' => [['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => false]],
        'reminders_enabled' => true, 'reminder_after_hours' => 24, 'reminder_repeat_hours' => 24];
    lc_call($this, $w['hrT'], 'PUT', '/api/v1/approval-routes/permission', $route)->assertOk();
    $permission = ['type' => 'normal', 'date' => '2026-12-21', 'start_time' => '10:00', 'end_time' => '11:00', 'duration_hours' => 1];
    lc_call($this, $w['empT'], 'POST', '/api/v1/permission-requests', $permission)->assertUnprocessable();
    $calendar = ['name' => 'Synthetic reviewed Ramadan', 'kind' => 'ramadan', 'confirmation_status' => 'confirmed',
        'start_date' => '2026-02-18', 'end_date' => '2026-03-17', 'is_active' => true];
    lc_call($this, $w['hrT'], 'POST', '/api/v1/work-policies/holidays', $calendar)->assertCreated();
    lc_call($this, $w['hrT'], 'GET', '/api/v1/work-policies/ramadan-readiness')->assertOk()->assertJsonPath('years.2026', 'confirmed');
    $created = lc_call($this, $w['empT'], 'POST', '/api/v1/permission-requests', $permission)->assertCreated();
    $requestId = $created->json('data.id');
    $request = PermissionRequest::withoutGlobalScopes()->findOrFail($requestId);
    $workflow = $request->workflow()->firstOrFail();
    $before = $workflow->load('steps')->toArray();
    $routeId = ApprovalRoute::withoutGlobalScopes()->where('company_id', $w['c']->id)->where('request_type', 'permission')->value('id');
    $url = "/api/v1/approval-routes/$routeId/retire";
    lc_call($this, $w['empT'], 'POST', $url, ['reason' => 'Unauthorized change'])->assertForbidden();
    $preview = lc_call($this, $w['hrT'], 'POST', $url, ['reason' => 'Reviewed route replacement'])->assertOk();
    lc_call($this, $w['hrT'], 'POST', $url, ['reason' => 'Reviewed route replacement', 'confirm' => true,
        'preview_fingerprint' => $preview->json('data.preview_fingerprint')])->assertOk();
    lc_call($this, $w['empT'], 'POST', '/api/v1/permission-requests', $permission + ['reason' => 'Blocked until replacement'])->assertUnprocessable();
    lc_call($this, $w['hrT'], 'PUT', '/api/v1/approval-routes/permission', $route)->assertOk();
    $catalog = lc_call($this, $w['hrT'], 'GET', '/api/v1/approval-routes')->assertOk();
    expect(collect($catalog->json('routes'))->where('request_type', 'permission'))->toHaveCount(1)
        ->and($catalog->json('archived_routes'))->toHaveCount(1)
        ->and($workflow->fresh()->load('steps')->toArray())->toBe($before);
    $this->travelBack();
});

test('closure referenced preset is archived while policy rules and identity remain unchanged', function () {
    $w = lc_world('closure-history.test');
    app(TenantContext::class)->set($w['c']);
    $preset = PolicyPreset::factory()->create();
    $policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id]);
    $before = $policy->fresh()->toArray();
    app(TenantContext::class)->clear();
    $url = "/api/v1/work-policies/balance/presets/{$preset->id}/remove";
    $preview = lc_call($this, $w['hrT'], 'POST', $url, ['reason' => 'Retire referenced template'])->assertOk();
    $preview->assertJsonPath('data.action', 'archive')->assertJsonPath('data.policy_versions', 1);
    lc_call($this, $w['hrT'], 'POST', $url, ['reason' => 'Retire referenced template', 'confirm' => true,
        'preview_fingerprint' => $preview->json('data.preview_fingerprint')])->assertOk();
    expect(PolicyPreset::withoutGlobalScopes()->findOrFail($preset->id)->is_active)->toBeFalse()
        ->and(BalancePolicy::withoutGlobalScopes()->findOrFail($policy->id)->toArray())->toBe($before);
});

test('closure unlinked HR can enter compensatory selection and an unlinked employee sees an empty state', function () {
    $w = lc_world('closure-unlinked.test');
    $w['eHr']->delete();
    lc_call($this, $w['hrT'], 'GET', '/api/v1/compensatory-conversions?year=2026')->assertOk()
        ->assertJsonPath('can_manage', true)->assertJsonPath('employee_id', null);
    $w['eEmp']->delete();
    lc_call($this, $w['empT'], 'GET', '/api/v1/compensatory-conversions?year=2026')->assertOk()
        ->assertJsonPath('can_manage', false)->assertJsonPath('employee_id', null);
});

test('closure permits a temporary empty preset selection then one clean replacement without changing policy history', function () {
    $w = lc_world('closure-replace.test');
    app(TenantContext::class)->set($w['c']);
    $first = PolicyPreset::factory()->create(['name' => 'Old reference']);
    $second = PolicyPreset::factory()->create(['name' => 'Old copy']);
    $policy = BalancePolicy::factory()->create(['policy_preset_id' => $first->id]);
    $before = $policy->fresh()->toArray();
    app(TenantContext::class)->clear();
    $other = lc_world('closure-other.test');
    foreach ([$first, $second] as $preset) {
        $url = "/api/v1/work-policies/balance/presets/{$preset->id}/remove";
        lc_call($this, $other['hrT'], 'POST', $url, ['reason' => 'Foreign tenant attempt'])->assertNotFound();
        lc_call($this, $w['hrT'], 'PUT', "/api/v1/work-policies/balance/presets/{$preset->id}", ['is_active' => false])->assertOk();
    }
    $catalog = lc_call($this, $w['hrT'], 'GET', '/api/v1/work-policies/balance')->assertOk();
    expect(collect($catalog->json('presets'))->where('is_active', true))->toHaveCount(0);
    lc_call($this, $w['hrT'], 'POST', '/api/v1/work-policies/balance/presets',
        ['key' => 'replacement', 'name' => 'Misrconsult', 'template_key' => 'misrconsult'])->assertCreated();
    $catalog = lc_call($this, $w['hrT'], 'GET', '/api/v1/work-policies/balance')->assertOk();
    $selectable = collect($catalog->json('presets'))->where('is_active', true);
    expect($selectable)->toHaveCount(1)->and($selectable->first()['name'])->toBe('Misrconsult')
        ->and(BalancePolicy::withoutGlobalScopes()->findOrFail($policy->id)->toArray())->toBe($before);
});
