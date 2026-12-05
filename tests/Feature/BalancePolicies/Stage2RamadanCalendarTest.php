<?php

use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\Notification;
use App\Models\PolicyPreset;
use App\Models\User;
use App\Services\Permissions\PermissionSettlementService;
use App\Services\Permissions\RamadanCalendarService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $this->setRules = function (array $over = []) {
        BalancePolicy::query()->delete();
        $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['ramadan_windows' => [], 'ramadan_mode' => 'strict'], $over);
        $preset = PolicyPreset::factory()->create(['rules' => $rules]);
        BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    };
    ($this->setRules)();
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'QA fixed shift', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $this->window = fn (string $from, string $to, string $status) => DB::table('company_holidays')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Ramadan', 'start_date' => $from, 'end_date' => $to, 'days_count' => (int) CarbonImmutable::parse($from)->diffInDays($to) + 1, 'year' => (int) substr($from, 0, 4), 'is_active' => true, 'kind' => 'ramadan', 'confirmation_status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    // A normal 60 minute request on the first working day (Sun-Thu) on or after the given date.
    $this->codes = function (string $date) {
        app(TenantContext::class)->set($this->w['c']);
        $d = CarbonImmutable::parse($date);
        while (in_array($d->dayOfWeek, [5, 6], true)) {
            $d = $d->addDay();
        }
        $p = app(PermissionSettlementService::class)->preview($this->w['eEmp'], ['date' => $d->toDateString(), 'type' => 'normal', 'start_time' => '09:00:00', 'end_time' => '10:00:00', 'duration_minutes' => 60]);

        return ['date' => $d->toDateString(), 'blocked' => array_column($p['blocked'], 'code'), 'warnings' => array_column($p['warnings'], 'code'), 'from' => $p['period_from'], 'to' => $p['period_to']];
    };
});

test('F2 no reviewed window flags readiness and holds; a tentative provisional window frees unaffected dates and holds possibly affected ones', function () {
    expect(($this->codes)('2027-06-14')['blocked'])->toContain('permission_ramadan_dates_unconfirmed');
    ($this->window)('2027-02-08', '2027-03-09', 'tentative');
    expect(($this->codes)('2027-06-14')['blocked'])->toBe([])
        ->and(($this->codes)('2027-02-21')['blocked'])->toContain('permission_ramadan_tentative_hold')
        ->and(($this->codes)('2027-02-07')['blocked'])->toContain('permission_ramadan_tentative_hold')
        ->and(($this->codes)('2027-02-01')['blocked'])->toContain('permission_ramadan_shared_quota_unconfirmed')
        ->and(($this->codes)('2027-03-30')['blocked'])->toContain('permission_ramadan_shared_quota_unconfirmed')
        ->and(($this->codes)('2027-04-12')['blocked'])->toBe([])
        ->and(($this->codes)('2027-01-17')['blocked'])->toBe([]);
});

test('D08 a confirmed window blocks only Ramadan days, shares one allowance across its two months, and stays unaffected elsewhere', function () {
    ($this->window)('2027-02-08', '2027-03-09', 'confirmed');
    $inside = ($this->codes)('2027-02-21');
    $feb = ($this->codes)('2027-02-01');
    $mar = ($this->codes)('2027-03-30');
    expect($inside['blocked'])->toBe(['permission_ramadan'])
        ->and($feb['blocked'])->toBe([])->and($mar['blocked'])->toBe([])
        ->and([$feb['from'], $feb['to']])->toBe(['2027-02-01', '2027-03-31'])->and([$mar['from'], $mar['to']])->toBe(['2027-02-01', '2027-03-31'])
        ->and(($this->codes)('2027-06-14'))->toMatchArray(['blocked' => [], 'from' => '2027-06-01', 'to' => '2027-06-30']);
    ($this->setRules)(['ramadan_mode' => 'disabled']);
    expect(($this->codes)('2027-02-21')['blocked'])->toBe([])->and(($this->codes)('2027-06-14')['blocked'])->toBe([]);
    ($this->setRules)(['ramadan_mode' => 'warning']);
    expect(($this->codes)('2027-02-21')['warnings'])->toBe(['permission_ramadan']);
});

test('D08 readiness alert is a durable review item that resolves once a window is confirmed', function () {
    $year = (int) now()->year;
    $svc = app(RamadanCalendarService::class);
    $rules = BalancePolicy::first()->rules;
    expect($svc->raiseReadiness($this->w['c']->id, $rules, now()->toDateString()))->toBe([$year => 'missing', $year + 1 => 'missing']);
    expect(BalanceReviewItem::where('kind', 'ramadan_window_unconfirmed')->where('status', 'open')->count())->toBe(2);
    ($this->window)(($year + 1).'-02-08', ($year + 1).'-03-09', 'tentative');
    ($this->window)($year.'-02-18', $year.'-03-19', 'confirmed');
    expect($svc->raiseReadiness($this->w['c']->id, $rules, now()->toDateString()))->toBe([$year => 'confirmed', $year + 1 => 'tentative']);
    expect(BalanceReviewItem::where('kind', 'ramadan_window_unconfirmed')->where('status', 'open')->count())->toBe(1);
});

test('D08 the tentative sighting margin is the approved one day and frees dates beyond it', function () {
    ($this->window)('2027-02-08', '2027-03-09', 'tentative');
    // One day either side is held; two days either side is free again.
    expect(($this->codes)('2027-02-07')['blocked'])->toContain('permission_ramadan_tentative_hold')
        ->and(($this->codes)('2027-02-04')['blocked'])->toContain('permission_ramadan_shared_quota_unconfirmed')
        ->and(($this->codes)('2027-03-10')['blocked'])->toContain('permission_ramadan_tentative_hold')
        ->and(($this->codes)('2027-03-14')['blocked'])->toContain('permission_ramadan_shared_quota_unconfirmed')
        ->and(($this->codes)('2027-01-17')['blocked'])->toBe([])
        ->and(($this->codes)('2027-04-12')['blocked'])->toBe([]);
    expect(RamadanCalendarService::TENTATIVE_MARGIN_DAYS)->toBe(1);
});

test('D08 readiness alerts reach authorized HR through notifications once per cycle and resolve on confirmation', function () {
    $year = (int) now()->year;
    $svc = app(RamadanCalendarService::class);
    $rules = BalancePolicy::first()->rules;
    $hr2 = User::where('company_id', $this->w['c']->id)->where('email', 'hr2@a.test')->sole();
    $notifications = Notification::where('company_id', $this->w['c']->id);
    // First raise: authorized HR users are notified once per year; the ordinary employee is not.
    expect($svc->raiseReadiness($this->w['c']->id, $rules, now()->toDateString()))->toBe([$year => 'missing', $year + 1 => 'missing']);
    expect((clone $notifications)->where('user_id', $hr2->id)->where('dedupe_key', 'like', "ramadan-readiness-notify:{$year}:%")->count())->toBe(1)
        ->and((clone $notifications)->where('user_id', $hr2->id)->where('dedupe_key', 'like', 'ramadan-readiness-notify:'.($year + 1).':%')->count())->toBe(1)
        ->and((clone $notifications)->where('user_id', $this->w['emp']->id ?? 0)->count())->toBe(0);
    $raised = (clone $notifications)->where('dedupe_key', 'like', 'ramadan-readiness-notify:%')->count();
    expect($raised)->toBeGreaterThanOrEqual(4);
    // A nightly re-raise of an already-open item stays silent.
    $svc->raiseReadiness($this->w['c']->id, $rules, now()->toDateString());
    expect((clone $notifications)->where('dedupe_key', 'like', 'ramadan-readiness-notify:%')->count())->toBe($raised);
    // Confirming one year resolves its item; losing the confirmation reopens it and notifies once per cycle.
    ($this->window)($year.'-02-18', $year.'-03-19', 'confirmed');
    $svc->raiseReadiness($this->w['c']->id, $rules, now()->toDateString());
    expect(BalanceReviewItem::where('subject_key', "ramadan-readiness:$year")->sole()->status)->toBe('resolved');
    ($this->window)($year.'-02-20', $year.'-03-21', 'tentative');
    DB::table('company_holidays')->where('company_id', $this->w['c']->id)->where('confirmation_status', 'confirmed')->delete();
    $svc->raiseReadiness($this->w['c']->id, $rules, now()->toDateString());
    expect((clone $notifications)->where('user_id', $hr2->id)->where('dedupe_key', 'like', "ramadan-readiness-notify:{$year}:reopen:%")->count())->toBe(1)
        ->and((clone $notifications)->where('dedupe_key', 'like', 'ramadan-readiness-notify:%')->count())->toBeGreaterThan($raised);
});
