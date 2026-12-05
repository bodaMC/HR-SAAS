<?php

use App\Models\CompensatoryBalance;
use App\Models\PermissionRequest;
use App\Services\Permissions\PermissionSettlementService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

/** UAT-10 (owner decision): the cap is the day, not the single interval. */
test('UAT-10: two half-day permissions that each fit are refused when together they leave one shift', function () {
    // Flexible day: earliest start 08:00, eight-hour shift, official end 18:00.
    $schedule = ['attendance_type' => 'flexible', 'start_time' => '09:00:00', 'earliest_start_time' => '08:00:00',
        'daily_minutes' => 480, 'official_end_time' => '18:00:00'];

    // 08:00-12:00 fits on its own, 14:00-18:00 fits on its own, together they need ten hours.
    expect(PermissionSettlementService::fitsOneFlexibleShift($schedule, 480, 720))->toBeTrue();
    expect(PermissionSettlementService::fitsOneFlexibleShift($schedule, 840, 1080))->toBeTrue();
    expect(PermissionSettlementService::fitsOneFlexibleShiftForDay($schedule, [[480, 720], [840, 1080]]))->toBeFalse();

    // A single eight-hour permission still passes, and a morning plus an afternoon inside one shift passes.
    expect(PermissionSettlementService::fitsOneFlexibleShiftForDay($schedule, [[480, 960]]))->toBeTrue();
    expect(PermissionSettlementService::fitsOneFlexibleShiftForDay($schedule, [[480, 600], [600, 720]]))->toBeTrue();
});

test('UAT-10: the union of the day is what has to fit, not each interval separately', function () {
    $schedule = ['attendance_type' => 'flexible', 'start_time' => '09:00:00', 'earliest_start_time' => '08:00:00',
        'daily_minutes' => 480, 'official_end_time' => '18:00:00'];

    // Two four-hour permissions, one at the earliest minute and one at the official end: no single shift holds both.
    expect(PermissionSettlementService::fitsOneFlexibleShiftForDay($schedule, [[480, 720], [840, 1080]]))->toBeFalse();
    // A permission before the earliest permitted start fails even when it is short.
    expect(PermissionSettlementService::fitsOneFlexibleShiftForDay($schedule, [[420, 480]]))->toBeFalse();
    // A zero-length or inverted interval fails.
    expect(PermissionSettlementService::fitsOneFlexibleShiftForDay($schedule, [[600, 600]]))->toBeFalse();
    // No intervals at all is not a fit.
    expect(PermissionSettlementService::fitsOneFlexibleShiftForDay($schedule, []))->toBeFalse();
});

test('UAT-10: the day check reads the permissions already active on that date', function () {
    $w = lc_world('u10day.test');
    app(TenantContext::class)->set($w['c']);
    $date = now()->toDateString();
    PermissionRequest::create(['company_id' => $w['c']->id, 'employee_id' => $w['eEmp']->id, 'type' => 'normal',
        'date' => $date, 'start_time' => '09:00:00', 'end_time' => '11:00:00', 'duration_hours' => 2, 'reason' => 'Synthetic morning permission', 'status' => 'approved']);
    PermissionRequest::create(['company_id' => $w['c']->id, 'employee_id' => $w['eEmp']->id, 'type' => 'normal',
        'date' => $date, 'start_time' => '15:00:00', 'end_time' => '17:00:00', 'duration_hours' => 2, 'reason' => 'Synthetic cancelled permission', 'status' => 'cancelled']);

    $intervals = PermissionSettlementService::dayIntervals($w['eEmp'], $date, '12:00:00', '13:00:00');
    app(TenantContext::class)->clear();

    // The candidate interval plus the approved one; the cancelled one does not occupy the day.
    expect($intervals)->toHaveCount(2);
    expect($intervals)->toContain([720, 780]);
    expect($intervals)->toContain([540, 660]);
});

test('UAT-10: the source-balance restriction is one shared check, not a copy inside each path', function () {
    $w = lc_world('u10guard.test');
    app(TenantContext::class)->set($w['c']);

    // No compensatory balance exists, so a compensatory request is refused by the shared check itself.
    expect(PermissionSettlementService::sourceBalanceBlocked($w['eEmp'], 'compensatory', '120'))->toBe('compensatory_balance_insufficient');
    expect(PermissionSettlementService::sourceBalanceBlockedForRequest($w['eEmp'], ['type' => 'compensatory', 'duration_hours' => 2]))->toBe('compensatory_balance_insufficient');
    // A source without a balance restriction is not blocked here.
    expect(PermissionSettlementService::sourceBalanceBlocked($w['eEmp'], 'regular', '120'))->toBeNull();
    expect(PermissionSettlementService::sourceBalanceBlockedForRequest($w['eEmp'], ['type' => 'normal', 'duration_hours' => 2]))->toBeNull();

    // Once the balance covers the request, the shared check stops blocking it.
    CompensatoryBalance::create(['employee_id' => $w['eEmp']->id, 'total_earned_hours' => 4, 'used_as_permission_hours' => 0,
        'converted_to_leave_hours' => 0, 'pending_permission_hours' => 0]);
    expect(PermissionSettlementService::sourceBalanceBlocked($w['eEmp'], 'compensatory', '120'))->toBeNull();
    app(TenantContext::class)->clear();
});
