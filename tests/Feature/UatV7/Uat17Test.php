<?php

use App\Models\ApprovalRoute;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\OrgPosition;
use App\Models\OrgPositionAssignment;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

function u17_position($c, string $code, $parent = null): OrgPosition
{
    app(TenantContext::class)->set($c);
    $p = OrgPosition::create(['code' => $code, 'title' => $code, 'kind' => 'position', 'status' => 'active', 'parent_id' => $parent?->id]);
    app(TenantContext::class)->clear();

    return $p;
}

function u17_world($test, string $domain): array
{
    $w = lc_world($domain);
    $top = u17_position($w['c'], 'U17-TOP');
    $mgr = u17_position($w['c'], 'U17-MGR', $top);
    $own = u17_position($w['c'], 'U17-EMP', $mgr);
    foreach ([[$mgr, $w['eHr2']], [$own, $w['eEmp']]] as [$pos, $emp]) {
        app(TenantContext::class)->set($w['c']);
        OrgPositionAssignment::create(['position_id' => $pos->id, 'employee_id' => $emp->id, 'type' => 'primary',
            'starts_on' => now()->subYear()->toDateString(), 'status' => 'active', 'is_primary_placement' => true]);
        app(TenantContext::class)->clear();
    }
    $w['date'] = now()->next('Monday')->toDateString();
    app(TenantContext::class)->set($w['c']);
    foreach (['SPECIAL', 'casual', 'sick'] as $code) {
        $w['types'][$code] = LeaveType::firstOrCreate(['code' => $code], ['name' => ucfirst(strtolower($code)).' leave', 'is_active' => true]);
    }
    app(TenantContext::class)->clear();

    $route = lc_call($test, $w['saT'], 'PUT', '/api/v1/approval-routes/leave', [
        'confirm' => true, 'reminders_enabled' => true, 'reminder_after_hours' => 24, 'reminder_repeat_hours' => 24,
        'steps' => [
            ['source' => 'substitute', 'conditions' => ['always'], 'allow_alternative' => false],
            ['source' => 'direct_manager', 'conditions' => ['always'], 'allow_alternative' => false],
        ],
    ]);
    expect($route->status())->toBe(200);

    return $w;
}

function u17_exempt(array $w, array $ids): void
{
    app(TenantContext::class)->set($w['c']);
    ApprovalRoute::where('request_type', 'leave')->update(['substitute_exempt_leave_type_ids' => json_encode($ids)]);
    app(TenantContext::class)->clear();
}

/** The routing preview the requester sees, which runs the same resolver a submission runs. */
function u17_preview($test, array $w, string $code, bool $withSubstitute = true): array
{
    $query = http_build_query(array_filter([
        'request_type' => 'leave',
        'employee_id' => $w['eEmp']->id,
        'leave_type_id' => $w['types'][$code]->id,
        'substitute_employee_id' => $withSubstitute ? $w['eNone']->id : null,
        'date' => $w['date'],
    ]));
    $preview = lc_call($test, $w['empT'], 'GET', '/api/v1/routing-preview?'.$query);
    expect($preview->status())->toBe(200);

    return array_values(array_map(fn ($step) => $step['source'], $preview->json('steps')));
}

test('UAT-17: casual and sick leave skip the substitute step while other leave keeps it', function () {
    $w = u17_world($this, 'u17a.test');

    expect(u17_preview($this, $w, 'casual'))->toBe(['direct_manager']);
    expect(u17_preview($this, $w, 'sick'))->toBe(['direct_manager']);
    expect(u17_preview($this, $w, 'SPECIAL'))->toBe(['substitute', 'direct_manager']);
});

test('UAT-17 exempt leave passes governance and can actually be submitted without a substitute', function (string $code) {
    $w = u17_world($this, 'u17-submit-'.$code.'.test');
    app(TenantContext::class)->set($w['c']);
    $type = $w['types'][strtolower($code)];
    $type->update(['code' => $code]);
    $annual = LeaveType::firstOrCreate(['code' => 'annual'], ['name' => 'Annual leave', 'is_active' => true]);
    LeaveAllocation::create(['employee_id' => $w['eEmp']->id, 'leave_type_id' => $annual->id,
        'year' => (int) substr($w['date'], 0, 4), 'allocated_days' => 21, 'used_days' => 0, 'pending_days' => 0, 'carried_over_days' => 0]);
    app(TenantContext::class)->clear();
    lc_call($this, $w['empT'], 'POST', '/api/v1/leave-requests', [
        'leave_type_id' => $type->id, 'start_date' => $w['date'], 'end_date' => $w['date'],
        'reason' => 'Synthetic exempt submission',
    ])->assertCreated();
})->with(['casual', 'sick', 'CASUAL', 'SICK']);

test('UAT-17: the tenant list decides which leave types skip the step', function () {
    $w = u17_world($this, 'u17b.test');

    // An empty list means no leave type skips it, so casual goes through the substitute step again.
    u17_exempt($w, []);
    expect(u17_preview($this, $w, 'casual'))->toBe(['substitute', 'direct_manager']);

    // A list naming only the special type: that one skips it, casual does not.
    u17_exempt($w, [$w['types']['SPECIAL']->id]);
    expect(u17_preview($this, $w, 'SPECIAL'))->toBe(['direct_manager']);
    expect(u17_preview($this, $w, 'casual'))->toBe(['substitute', 'direct_manager']);
});
