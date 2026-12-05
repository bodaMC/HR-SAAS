<?php

use App\Services\Compensatory\CompensatoryConversionService;
use App\Services\Permissions\PermissionSettlementService;

/** UAT-09: the compensatory conversion ratio is a tenant policy value, independent of the schedule. */
test('UAT-09: a configured ratio wins over the scheduled workday', function () {
    // Misrconsult converts every 540 minutes, even though its workday is 8 hours.
    expect(CompensatoryConversionService::conversionHours(['compensatory_conversion_minutes' => 540], 8.0))->toBe(9.0);
    expect(CompensatoryConversionService::conversionHours(['compensatory_conversion_minutes' => 480], 8.0))->toBe(8.0);
});

test('UAT-09: a policy without the key keeps the effective workday, and refuses an unreviewed override', function () {
    expect(CompensatoryConversionService::conversionHours([], 8.0))->toBe(8.0);
    expect(CompensatoryConversionService::conversionHours([], 8.0, 8.0))->toBe(8.0);
    expect(fn () => CompensatoryConversionService::conversionHours([], 8.0, 9.0))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
});

test('UAT-09: a configured ratio outside one day is refused', function () {
    expect(fn () => CompensatoryConversionService::conversionHours(['compensatory_conversion_minutes' => 0], 8.0))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
});

/** UAT-10 A+: a flexible schedule accepts a permission that fits inside one feasible shift. */
test('UAT-10: a permission inside one feasible flexible shift is accepted', function () {
    // Flexible day: may start at 08:00, an eight-hour shift, official end 18:00.
    $schedule = ['attendance_type' => 'flexible', 'start_time' => '09:00:00', 'earliest_start_time' => '08:00:00',
        'daily_minutes' => 480, 'official_end_time' => '18:00:00', 'earliest_departure_time' => '16:00:00'];

    // 10:00-12:00 fits any shift that starts between 08:00 and 10:00.
    expect(PermissionSettlementService::fitsOneFlexibleShift($schedule, 600, 720))->toBeTrue();
    // Starting at the earliest permitted minute fits.
    expect(PermissionSettlementService::fitsOneFlexibleShift($schedule, 480, 600))->toBeTrue();
    // Ending exactly at the official end fits.
    expect(PermissionSettlementService::fitsOneFlexibleShift($schedule, 1020, 1080))->toBeTrue();
});

test('UAT-10: a permission that cannot fit any feasible shift is refused', function () {
    $schedule = ['attendance_type' => 'flexible', 'start_time' => '09:00:00', 'earliest_start_time' => '08:00:00',
        'daily_minutes' => 480, 'official_end_time' => '18:00:00', 'earliest_departure_time' => '16:00:00'];

    // Before the earliest permitted start.
    expect(PermissionSettlementService::fitsOneFlexibleShift($schedule, 420, 540))->toBeFalse();
    // After the official end.
    expect(PermissionSettlementService::fitsOneFlexibleShift($schedule, 1080, 1140))->toBeFalse();
    // Longer than one scheduled shift, whatever the start.
    expect(PermissionSettlementService::fitsOneFlexibleShift($schedule, 480, 1080))->toBeFalse();
});
