<?php

use App\Models\BalancePolicy;
use App\Models\LeaveType;
use App\WorkPolicies\WorkPolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

test('owner approved standard and seasonal schedules are explicit audited and repeatable', function () {
    $w = lc_world();
    $date = WorkPolicyService::today($w['c']->id);
    $future = CarbonImmutable::parse($date)->addMonth();
    $window = ['name' => 'Reviewed synthetic calendar', 'start_date' => $future->toDateString(), 'end_date' => $future->addDays(29)->toDateString(), 'confirmation_status' => 'tentative'];
    $manifest = tempnam(sys_get_temp_dir(), 'conure-setup-');
    try {
        file_put_contents($manifest, json_encode(['ramadan' => [$window]], JSON_THROW_ON_ERROR));
        $args = ['company' => $w['c']->id, 'actor' => $w['sa']->id, '--from' => $date, '--schedule-from' => $date,
            '--reason' => 'Reviewed synthetic setup and seasonal date', '--configuration' => $manifest];
        $this->artisan('misrconsult:setup', $args)->assertSuccessful();
        expect(DB::table('work_schedules')->count())->toBe(0)->and(DB::table('company_holidays')->count())->toBe(0);
        $this->artisan('misrconsult:setup', $args + ['--confirm' => true])->assertSuccessful();
        $this->artisan('misrconsult:setup', $args + ['--confirm' => true])->assertSuccessful();
        $service = app(WorkPolicyService::class);
        $normal = $service->effectiveFor($w['c']->id, $w['eEmp']->id, $date)['schedule'];
        $ramadan = $service->effectiveFor($w['c']->id, $w['eEmp']->id, $window['start_date'])['schedule'];
        expect($normal['earliest_start_time'])->toBe('07:30')->and($normal['official_end_time'])->toBe('17:30')
            ->and($normal['daily_minutes'])->toBe(540)->and($normal['working_days'])->toBe([0, 1, 2, 3, 4])
            ->and($normal['break_minutes'])->toBe(0)->and($ramadan['earliest_start_time'])->toBe('08:00')
            ->and($ramadan['official_end_time'])->toBe('15:00')->and($ramadan['daily_minutes'])->toBe(390)
            ->and($ramadan['break_minutes'])->toBe(0)->and($ramadan['source'])->toBe('temporary')
            ->and(DB::table('work_schedules')->count())->toBe(2)->and(DB::table('company_holidays')->count())->toBe(1)
            ->and(BalancePolicy::withoutGlobalScopes()->count())->toBe(1)
            ->and(LeaveType::withoutGlobalScopes()->whereIn('accounting_category', ['ANNUAL', 'CASUAL', 'SICK'])->count())->toBe(3);
    } finally {
        unlink($manifest);
    }
});
