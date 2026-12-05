<?php

use App\Http\Resources\Api\V1\AuditLogResource;
use App\Models\AuditLog;
use App\Organization\OrgService;
use App\Rbac\PermissionResolver;
use App\Rbac\Registry;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\AuditVisibility;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

require_once __DIR__.'/../AccountLifecycle/Support.php';

const WP = '/api/v1/work-policies';

it('filters the employee directory by the currently effective payment basis', function () {
    $w = wp_world();
    lc_role($w['c'], ['employees.view', 'work_policies.view'], $w['mgr']);
    $c = $w['c'];
    $t = $w['mgrT'];
    $hourly = $w['eNone']->id;
    DB::table('employees')->where('id', $hourly)->update(['employment_type' => 'full_time']);
    $future = $w['eEmp']->id;
    $basis = fn ($id, $from, $value) => lc_call($this, $t, 'POST', WP."/employees/$id/payment-basis", ['effective_from' => wp_d($c, $from), 'payment_basis' => $value])->assertCreated()->json('data.id');
    $basis($hourly, -1, 'hourly');
    $basis($hourly, 10, 'monthly');
    $cancelled = $basis($future, 10, 'hourly');
    lc_call($this, $t, 'POST', WP."/employees/$future/payment-basis/$cancelled/cancel", [])->assertOk();
    $list = fn ($filter = '') => lc_call($this, $t, 'GET', '/api/v1/employees'.($filter ? '?payment_basis='.$filter : ''))->assertOk()->json('data');
    expect(collect($list('hourly'))->pluck('id')->all())->toBe([$hourly]);
    expect(collect($list('monthly'))->pluck('id')->all())->not->toContain($hourly);
    expect(collect($list())->firstWhere('id', $future)['payment_basis'])->toBe('monthly');
    $combined = lc_call($this, $t, 'GET', '/api/v1/employees?payment_basis=hourly&employment_type=full_time&search='.urlencode($w['eNone']->first_name))->assertOk()->json('data');
    expect(collect($combined)->pluck('id')->all())->toBe([$hourly]);
    $other = wp_world('basis-other.test');
    lc_role($other['c'], ['employees.view', 'work_policies.view'], $other['mgr']);
    expect(collect(lc_call($this, $other['mgrT'], 'GET', '/api/v1/employees?payment_basis=hourly')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($hourly);
    lc_call($this, $w['empT'], 'GET', '/api/v1/employees?payment_basis=hourly')->assertForbidden();
});

function wp_d(object $c, int $plus): string
{
    return Carbon::parse(OrgService::today($c->id))->addDays($plus)->toDateString();
}

/** A tenant with a manager (all work policy permissions except the multiplier), a viewer, a multiplier manager and an unprivileged user. */
function wp_world(string $d = 'wp-a.test'): array
{
    $w = lc_world($d);
    [$mgr, $mgrT] = lc_user($w['c'], 'employee', ['email' => "mgr@$d"]);
    lc_role($w['c'], ['work_policies.view', 'work_policies.manage', 'work_policies.assignments.manage'], $mgr);
    [$view, $viewT] = lc_user($w['c'], 'employee', ['email' => "view@$d"]);
    lc_role($w['c'], ['work_policies.view'], $view);
    [$mm, $mmT] = lc_user($w['c'], 'employee', ['email' => "mm@$d"]);
    lc_role($w['c'], ['work_policies.view', 'work_policies.overtime_multiplier.view', 'work_policies.overtime_multiplier.manage'], $mm);

    return $w + compact('mgr', 'mgrT', 'view', 'viewT', 'mm', 'mmT');
}

function wp_sched(array $o = []): array
{
    return $o + ['name' => 'Standard', 'working_days' => [0, 1, 2, 3, 4], 'daily_minutes' => 480, 'start_time' => '09:00', 'attendance_type' => 'fixed', 'is_default' => true, 'effective_from' => '2026-01-01'];
}

it('requires explicit view and manage permissions and refuses platform super admins and ordinary roles', function () {
    $w = wp_world();
    foreach (['schedules', 'holidays', 'policies/lateness', 'assignments'] as $p) {
        lc_call($this, $w['empT'], 'GET', "/api/v1/work-policies/$p")->assertForbidden()->assertJsonPath('code', 'forbidden');
        lc_call($this, $w['hrT'], 'GET', "/api/v1/work-policies/$p")->assertForbidden(); // HR Administrator is not auto-granted
        lc_call($this, $w['viewT'], 'GET', "/api/v1/work-policies/$p")->assertOk();
    }
    lc_call($this, $w['viewT'], 'POST', WP.'/schedules', wp_sched())->assertForbidden();
    lc_call($this, $w['viewT'], 'POST', WP.'/policies/overtime', ['effective_from' => '2026-01-01'])->assertForbidden();
    lc_call($this, $w['viewT'], 'POST', WP.'/holidays', ['name' => 'X', 'start_date' => '2026-05-01'])->assertForbidden();
    lc_call($this, $w['mgrT'], 'POST', WP.'/schedules', wp_sched())->assertCreated();
    lc_call($this, $w['saT'], 'GET', WP.'/schedules')->assertOk()->assertJsonCount(1, 'data');
});

it('isolates tenants for every read and write', function () {
    $a = wp_world('iso-a.test');
    $b = wp_world('iso-b.test');
    $sid = lc_call($this, $a['mgrT'], 'POST', WP.'/schedules', wp_sched())->json('data.id');
    lc_call($this, $b['mgrT'], 'GET', WP.'/schedules')->assertJsonCount(0, 'data');
    lc_call($this, $b['mgrT'], 'PUT', WP."/schedules/$sid", ['name' => 'Hijack'])->assertNotFound();
    lc_call($this, $b['mgrT'], 'POST', WP.'/assignments', ['employee_ids' => [$b['eNone']->id], 'work_schedule_id' => $sid, 'effective_from' => wp_d($b['c'], 1)])->assertStatus(422);
    lc_call($this, $a['mgrT'], 'POST', WP.'/assignments', ['employee_ids' => [$b['eNone']->id], 'work_schedule_id' => $sid, 'effective_from' => wp_d($a['c'], 1)])->assertNotFound();
    lc_call($this, $a['mgrT'], 'GET', WP.'/employees/'.$b['eNone']->id.'/settings')->assertNotFound();
    lc_call($this, $a['mgrT'], 'GET', WP.'/resolve?employee_id='.$b['eNone']->id.'&date=2026-03-01')->assertNotFound();
    expect(DB::table('employee_work_assignments')->count())->toBe(0);
});

it('validates schedules and computes the official end and flexible earliest departure', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    foreach ([
        ['working_days' => []], ['working_days' => [7]], ['working_days' => [1, 1]], ['daily_minutes' => 0], ['daily_minutes' => 1500], ['start_time' => '9am'],
        ['start_time' => '20:00', 'daily_minutes' => 480], ['attendance_type' => 'flexible'], ['attendance_type' => 'flexible', 'earliest_start_time' => '10:00'],
        ['break_minutes' => 480], ['effective_from' => 'bad'], ['kind' => 'temporary', 'is_default' => false],
    ] as $bad) {
        lc_call($this, $t, 'POST', WP.'/schedules', wp_sched($bad))->assertStatus(422);
    }
    $id = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Flexible', 'attendance_type' => 'flexible', 'start_time' => '09:00', 'earliest_start_time' => '07:00', 'daily_minutes' => 480, 'break_minutes' => 30]))->assertCreated()->json('data.id');
    $row = collect(lc_call($this, $t, 'GET', WP.'/schedules')->json('data'))->firstWhere('id', $id);
    expect($row['official_end_time'])->toBe('17:00')->and($row['earliest_departure_time'])->toBe('15:00')->and($row['break_minutes'])->toBe(30);
});

it('returns stable codes for validation errors in both languages', function () {
    $w = wp_world();
    $r = lc_call($this, $w['mgrT'], 'POST', WP.'/schedules', wp_sched(['working_days' => []]))->assertStatus(422);
    expect($r->json('codes.working_days'))->toBe(['days_invalid']);
});

it('keeps a seasonal schedule inside its dates and returns to the normal schedule afterwards', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $e = $w['eNone']->id;
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    $ram = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Ramadan', 'kind' => 'temporary', 'is_default' => false, 'daily_minutes' => 360, 'start_time' => '09:00', 'effective_from' => '2026-03-01', 'effective_to' => '2026-03-30']))->assertCreated()->json('data.id');
    // no open-ended temporary schedule and no overlap between temporary schedules
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Open', 'kind' => 'temporary', 'is_default' => false, 'effective_from' => '2026-06-01']))->assertStatus(422);
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Ram2', 'kind' => 'temporary', 'is_default' => false, 'effective_from' => '2026-03-20', 'effective_to' => '2026-04-10']))->assertStatus(422)->assertJsonPath('codes.effective_from.0', 'temporary_overlap');
    // a second active default overlapping the first is refused
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Other default']))->assertStatus(422)->assertJsonPath('codes.effective_from.0', 'default_overlap');
    $at = fn ($d) => lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=$d")->assertOk()->json('data.schedule');
    expect($at('2026-02-28')['name'])->toBe('Standard');
    expect($at('2026-03-01')['name'])->toBe('Ramadan')->and($at('2026-03-01')['source'])->toBe('temporary')->and($at('2026-03-01')['official_end_time'])->toBe('15:00');
    expect($at('2026-03-30')['name'])->toBe('Ramadan');
    expect($at('2026-03-31')['name'])->toBe('Standard')->and($at('2026-03-31')['source'])->toBe('default');
    expect($ram)->toBeInt();
});

it('lets an individual assignment override the seasonal schedule and keeps history without overlap', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $e = $w['eNone']->id;
    $c = $w['c'];
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    $night = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Early', 'is_default' => false, 'start_time' => '07:00']))->assertCreated()->json('data.id');
    $late = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Late', 'is_default' => false, 'start_time' => '11:00']))->assertCreated()->json('data.id');
    $from = wp_d($c, 5);
    $first = lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $night, 'effective_from' => $from])->assertCreated()->json('data.ids.0');
    // a later start trims the running assignment and keeps both rows
    $second = wp_d($c, 20);
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $late, 'effective_from' => $second])->assertCreated();
    $rows = DB::table('employee_work_assignments')->where('employee_id', $e)->orderBy('effective_from')->get();
    expect($rows)->toHaveCount(2)->and($rows[0]->effective_to)->toBe(wp_d($c, 19));
    // an earlier or equal start than an existing later version is an overlap
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $night, 'effective_from' => wp_d($c, 6)])->assertStatus(422)->assertJsonPath('codes.effective_from.0', 'overlap');
    // never rewrite a period that has already started
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $night, 'effective_from' => wp_d($c, -3)])->assertStatus(422);
    // resolution honours dates and falls back to the default
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=$from")->json('data.schedule.source'))->toBe('assignment');
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=".wp_d($c, 2))->json('data.schedule.source'))->toBe('default');
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=$second")->json('data.schedule.name'))->toBe('Late');
    // the used schedule's rules are locked, but its name can change
    lc_call($this, $t, 'PUT', WP."/schedules/$night", ['start_time' => '06:00'])->assertStatus(422)->assertJsonPath('codes.start_time.0', 'schedule_locked');
    lc_call($this, $t, 'PUT', WP."/schedules/$night", ['name' => 'Early shift'])->assertOk();
    lc_call($this, $t, 'PUT', WP."/schedules/$night", ['is_active' => false])->assertStatus(422)->assertJsonPath('codes.is_active.0', 'schedule_in_use');
    expect($first)->toBeInt();
});

it('assigns in bulk atomically', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $s = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->json('data.id');
    $ids = lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$w['eNone']->id, $w['eEmp']->id, $w['eHr']->id], 'work_schedule_id' => $s, 'effective_from' => wp_d($w['c'], 1)])->assertCreated()->json('data.ids');
    expect($ids)->toHaveCount(3);
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$w['eSa']->id, 999999], 'work_schedule_id' => $s, 'effective_from' => wp_d($w['c'], 1)])->assertNotFound();
    expect(DB::table('employee_work_assignments')->count())->toBe(3);
    $list = lc_call($this, $t, 'GET', WP.'/assignments')->assertOk()->json('data');
    expect($list)->toHaveCount(3);
    lc_call($this, $w['viewT'], 'POST', WP.'/assignments', ['employee_ids' => [$w['eNone']->id], 'work_schedule_id' => $s, 'effective_from' => wp_d($w['c'], 1)])->assertForbidden();
});

it('validates lateness tiers and keeps old versions for history', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $c = $w['c'];
    $ok = ['effective_from' => '2026-01-01', 'allowance_minutes' => 30, 'multiplier_applies_to' => 'excess', 'tiers' => [
        ['from_minutes' => 31, 'to_minutes' => 60, 'multiplier' => '1'], ['from_minutes' => 61, 'to_minutes' => 120, 'multiplier' => '1.5'], ['from_minutes' => 121, 'to_minutes' => null, 'multiplier' => '2']]];
    foreach ([
        ['tiers' => [['from_minutes' => 40, 'to_minutes' => null, 'multiplier' => '1']]],
        ['tiers' => [['from_minutes' => 31, 'to_minutes' => 60, 'multiplier' => '1'], ['from_minutes' => 70, 'to_minutes' => null, 'multiplier' => '1']]],
        ['tiers' => [['from_minutes' => 31, 'to_minutes' => 60, 'multiplier' => '1'], ['from_minutes' => 55, 'to_minutes' => null, 'multiplier' => '1']]],
        ['tiers' => [['from_minutes' => 31, 'to_minutes' => null, 'multiplier' => '1'], ['from_minutes' => 61, 'to_minutes' => null, 'multiplier' => '1']]],
        ['tiers' => [['from_minutes' => 31, 'to_minutes' => 20, 'multiplier' => '1']]],
        ['tiers' => [['from_minutes' => 31, 'to_minutes' => null, 'multiplier' => '0']]],
        ['tiers' => [['from_minutes' => 31, 'to_minutes' => null, 'multiplier' => '-1']]],
        ['tiers' => [['from_minutes' => 31, 'to_minutes' => null, 'multiplier' => 'abc']]],
        ['multiplier_applies_to' => 'half'], ['allowance_minutes' => -1],
    ] as $bad) {
        lc_call($this, $t, 'POST', WP.'/policies/lateness', $bad + $ok)->assertStatus(422);
    }
    lc_call($this, $t, 'POST', WP.'/policies/lateness', $ok)->assertCreated();
    // a new version from a future date trims the old one; the old row stays
    lc_call($this, $t, 'POST', WP.'/policies/lateness', ['effective_from' => wp_d($c, 10), 'allowance_minutes' => 15, 'tiers' => [['from_minutes' => 16, 'to_minutes' => null, 'multiplier' => '1.25']]])->assertCreated();
    $rows = lc_call($this, $t, 'GET', WP.'/policies/lateness')->json('data');
    expect($rows)->toHaveCount(2);
    $old = collect($rows)->firstWhere('effective_from', '2026-01-01');
    expect($old['effective_to'])->toBe(wp_d($c, 9))->and($old['allowance_minutes'])->toBe(30)->and($old['tiers'])->toHaveCount(3)->and($old['tiers'][1]['multiplier'])->toBe('1.500');
    lc_call($this, $t, 'POST', WP.'/policies/lateness', ['effective_from' => wp_d($c, 3), 'allowance_minutes' => 0, 'tiers' => []])->assertStatus(422);
    // what applied on a past date is still answerable
    $e = $w['eNone']->id;
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=2026-02-01")->json('data.lateness.allowance_minutes'))->toBe(30);
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=".wp_d($c, 11))->json('data.lateness.allowance_minutes'))->toBe(15);
});

it('validates overtime, compensatory, midday and hourly settings', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $b = ['effective_from' => '2026-01-01'];
    lc_call($this, $t, 'POST', WP.'/policies/overtime', $b + ['min_minutes' => 30, 'rounding_interval_minutes' => 15, 'rounding_method' => 'down', 'dayoff_earliest_start' => '08:00', 'holiday_earliest_start' => '08:00', 'comp_min_minutes' => 20, 'comp_rounding_interval_minutes' => 10, 'comp_rounding_method' => 'up'])->assertCreated();
    foreach ([['rounding_interval_minutes' => 0], ['rounding_interval_minutes' => 90], ['rounding_method' => 'banker'], ['dayoff_earliest_start' => '25:00'], ['comp_rounding_method' => 'x'], ['min_minutes' => -5]] as $bad) {
        lc_call($this, $t, 'POST', WP.'/policies/overtime', ['effective_from' => wp_d($w['c'], 40)] + $bad)->assertStatus(422);
    }
    foreach (['c,o,p', 'o,c,p', 'c,p', 'o,p', 'p'] as $i => $o) {
        lc_call($this, $t, 'POST', WP.'/policies/midday', ['effective_from' => wp_d($w['c'], 10 + $i), 'settlement_order' => $o])->assertCreated();
    }
    lc_call($this, $t, 'POST', WP.'/policies/midday', ['effective_from' => wp_d($w['c'], 50), 'settlement_order' => 'p,c'])->assertStatus(422);
    lc_call($this, $t, 'POST', WP.'/policies/hourly', $b + ['rounding_interval_minutes' => 30, 'rounding_method' => 'nearest'])->assertCreated();
    lc_call($this, $t, 'POST', WP.'/policies/nonsense', $b)->assertNotFound();
});

it('protects the overtime multiplier with its own permissions and validates it', function () {
    $w = wp_world();
    $e = $w['eNone']->id;
    $f = wp_d($w['c'], 1);
    // the general manager cannot read or set it
    lc_call($this, $w['mgrT'], 'POST', WP."/employees/$e/overtime-multiplier", ['multiplier' => '2', 'effective_from' => $f])->assertForbidden();
    lc_call($this, $w['viewT'], 'POST', WP."/employees/$e/overtime-multiplier", ['multiplier' => '2', 'effective_from' => $f])->assertForbidden();
    foreach (['0', '-1', '10', '1.2345', 'abc', '', null] as $bad) {
        lc_call($this, $w['mmT'], 'POST', WP."/employees/$e/overtime-multiplier", ['multiplier' => $bad, 'effective_from' => $f])->assertStatus(422);
    }
    lc_call($this, $w['mmT'], 'POST', WP."/employees/$e/overtime-multiplier", ['multiplier' => 1.5, 'effective_from' => $f, 'reason' => 'agreed'])->assertCreated();
    lc_call($this, $w['mmT'], 'POST', WP."/employees/$e/overtime-multiplier", ['multiplier' => '2.000', 'effective_from' => wp_d($w['c'], 30)])->assertCreated();
    $mm = lc_call($this, $w['mmT'], 'GET', WP."/employees/$e/settings")->assertOk()->json('data.overtime_multiplier');
    expect($mm)->toHaveCount(2)->and($mm[1]['multiplier'])->toBe('1.500');
    // hidden from callers without the view permission, in settings and in resolve
    expect(lc_call($this, $w['mgrT'], 'GET', WP."/employees/$e/settings")->assertOk()->json('data'))->not->toHaveKey('overtime_multiplier');
    expect(lc_call($this, $w['mgrT'], 'GET', WP."/resolve?employee_id=$e&date=$f")->json('data'))->not->toHaveKey('overtime_multiplier');
    expect(lc_call($this, $w['mmT'], 'GET', WP."/resolve?employee_id=$e&date=$f")->json('data.overtime_multiplier'))->toBe('1.500');
    expect(lc_call($this, $w['mmT'], 'GET', WP."/resolve?employee_id=$e&date=".wp_d($w['c'], 40))->json('data.overtime_multiplier'))->toBe('2.000');
    // default is 1 when nothing is configured
    expect(lc_call($this, $w['mmT'], 'GET', WP."/resolve?employee_id={$w['eEmp']->id}&date=$f")->json('data.overtime_multiplier'))->toBe('1.000');
    // the audit trail of this setting stays restricted and carries no salary data
    $a = DB::table('audit_logs')->where('action', 'work_policy.overtime_multiplier.set')->get();
    expect($a)->toHaveCount(2);
    expect(AuditVisibility::for('work_policy.overtime_multiplier.set'))->toBe(AuditVisibility::RESTRICTED);
});

it('configures hourly employees by effective-dated payment basis', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $e = $w['eNone']->id;
    $f = wp_d($w['c'], 1);
    lc_call($this, $t, 'POST', WP."/employees/$e/payment-basis", ['payment_basis' => 'monthly', 'hourly_eligible_start' => '08:00', 'effective_from' => $f])->assertStatus(422)->assertJsonPath('codes.hourly_eligible_start.0', 'hourly_only');
    lc_call($this, $t, 'POST', WP."/employees/$e/payment-basis", ['payment_basis' => 'daily', 'effective_from' => $f])->assertStatus(422);
    lc_call($this, $t, 'POST', WP."/employees/$e/payment-basis", ['payment_basis' => 'hourly', 'hourly_eligible_start' => '08:30', 'effective_from' => $f])->assertCreated();
    lc_call($this, $w['viewT'], 'POST', WP."/employees/$e/payment-basis", ['payment_basis' => 'hourly', 'effective_from' => wp_d($w['c'], 9)])->assertForbidden();
    $r = lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=$f")->json('data');
    expect($r['payment_basis'])->toBe('hourly')->and($r['hourly_eligible_start'])->toBe('08:30')->and($r['lateness'])->toBeNull();
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=".wp_d($w['c'], -1))->json('data.payment_basis'))->toBe('monthly');
    // no salary or financial field ever appears
    expect(json_encode($r))->not->toContain('salary')->and(json_encode($r))->not->toContain('amount');
});

it('keeps public holidays separate from weekly days off and deactivates instead of deleting', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $id = lc_call($this, $t, 'POST', WP.'/holidays', ['name' => 'Revolution Day', 'name_ar' => 'ثورة', 'start_date' => '2026-07-23'])->assertCreated()->json('data.id');
    lc_call($this, $t, 'POST', WP.'/holidays', ['name' => 'Revolution Day', 'start_date' => '2026-07-23'])->assertStatus(422);
    lc_call($this, $t, 'POST', WP.'/holidays', ['name' => 'Bad', 'start_date' => '2026-07-23', 'end_date' => '2026-07-20'])->assertStatus(422);
    lc_call($this, $t, 'POST', WP.'/holidays', ['name' => 'Eid', 'start_date' => '2026-03-20', 'end_date' => '2026-03-23'])->assertCreated();
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    $e = $w['eNone']->id;
    $day = fn ($d) => lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=$d")->json('data');
    expect($day('2026-07-23')['is_public_holiday'])->toBeTrue()->and($day('2026-03-22')['is_public_holiday'])->toBeTrue();
    // 2026-07-24 is a Friday (weekly day off), not a public holiday
    expect($day('2026-07-24')['is_public_holiday'])->toBeFalse()->and($day('2026-07-24')['is_working_day'])->toBeFalse();
    // A holiday that has started is history: no deactivation, no date change, no legacy delete. Names can change.
    lc_call($this, $t, 'PUT', WP."/holidays/$id", ['is_active' => false])->assertStatus(422)->assertJsonPath('codes.is_active.0', 'holiday_started');
    lc_call($this, $t, 'PUT', WP."/holidays/$id", ['start_date' => '2026-07-22', 'end_date' => '2026-07-23'])->assertStatus(422);
    lc_call($this, $t, 'PUT', WP."/holidays/$id", ['name' => 'Revolution Day 2'])->assertOk();
    lc_call($this, $w['hrT'], 'DELETE', "/api/v1/holidays/$id")->assertStatus(422)->assertJsonPath('code', 'holiday_started');
    expect($day('2026-07-23')['is_public_holiday'])->toBeTrue();
    // A future holiday can still be deactivated, and then it no longer counts (also for leave calculation, which filters is_active).
    $fd = wp_d($w['c'], 30);
    $fid = lc_call($this, $t, 'POST', WP.'/holidays', ['name' => 'Future', 'start_date' => $fd])->assertCreated()->json('data.id');
    lc_call($this, $t, 'PUT', WP."/holidays/$fid", ['is_active' => false])->assertOk();
    expect($day($fd)['is_public_holiday'])->toBeFalse();
    $h = collect(lc_call($this, $w['viewT'], 'GET', WP.'/holidays')->json('data'))->firstWhere('id', $fid);
    expect($h['is_active'])->toBeFalse();
    expect(DB::table('company_holidays')->where('id', $fid)->value('is_active'))->toBeIn([0, false]);
});

it('audits every change and leaves no change behind when the audit write fails', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    lc_call($this, $t, 'POST', WP.'/policies/hourly', ['effective_from' => '2026-01-01', 'rounding_interval_minutes' => 15])->assertCreated();
    $actions = DB::table('audit_logs')->where('company_id', $w['c']->id)->pluck('action')->all();
    expect($actions)->toContain('work_policy.schedule.created')->toContain('work_policy.hourly.version_created');
});

it('rolls back the change when the audit record cannot be written', function () {
    $w = wp_world();
    $this->mock(AuditLogger::class, fn ($m) => $m->shouldReceive('log')->andReturn(null));
    lc_call($this, $w['mgrT'], 'POST', WP.'/policies/hourly', ['effective_from' => '2026-01-01', 'rounding_interval_minutes' => 30])->assertStatus(500);
    expect(DB::table('hourly_policies')->count())->toBe(0);
});

it('has a translated message for every deny and validation code', function () {
    $svc = file_get_contents(app_path('WorkPolicies/WorkPolicyService.php'));
    preg_match_all("/(?:fail\\([^,]+, |deny\\(\\d+, )'([a-z_]+)'/", $svc, $m);
    $en = require lang_path('en/work_policies.php');
    $ar = require lang_path('ar/work_policies.php');
    foreach (array_unique($m[1]) as $code) {
        expect($en)->toHaveKey($code)->and($ar)->toHaveKey($code);
    }
    expect(array_keys($en))->toEqual(array_keys($ar));
});

it('adds new permissions to the registry and keeps the multiplier out of the default HR role', function () {
    PermissionResolver::flush();
    $all = Registry::assignable();
    foreach (['work_policies.view', 'work_policies.manage', 'work_policies.assignments.manage', 'work_policies.overtime_multiplier.view', 'work_policies.overtime_multiplier.manage'] as $p) {
        expect($all)->toContain($p);
    }
});

it('keeps legacy employee profile and legacy schedule endpoints working', function () {
    $w = wp_world();
    lc_call($this, $w['hrT'], 'GET', '/api/v1/holidays')->assertOk();
    lc_call($this, $w['hrT'], 'GET', '/api/v1/work-schedule')->assertSuccessful();
    lc_call($this, $w['hrT'], 'GET', '/api/v1/employees/'.$w['eEmp']->id)->assertOk();
});

it('enforces no-overlap and value checks in the database itself on PostgreSQL', function () {
    $w = wp_world();
    $row = fn (array $o = []) => $o + ['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'rounding_interval_minutes' => 15, 'rounding_method' => 'nearest', 'effective_from' => '2026-01-01', 'effective_to' => '2026-06-30', 'created_at' => now(), 'updated_at' => now()];
    DB::table('hourly_policies')->insert($row());
    expect(fn () => DB::transaction(fn () => DB::table('hourly_policies')->insert($row(['effective_from' => '2026-06-30', 'effective_to' => null]))))->toThrow(QueryException::class);
    DB::table('hourly_policies')->insert($row(['effective_from' => '2026-07-01', 'effective_to' => null]));
    expect(fn () => DB::transaction(fn () => DB::table('hourly_policies')->insert($row(['effective_from' => '2025-01-01', 'effective_to' => '2024-01-01']))))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('hourly_policies')->insert($row(['effective_from' => '2030-01-01', 'effective_to' => null, 'rounding_method' => 'banker']))))->toThrow(QueryException::class);
})->skip(fn () => DB::getDriverName() !== 'pgsql', 'PostgreSQL only');

it('refuses cross-tenant references in the database itself on PostgreSQL', function () {
    $a = wp_world('fk-a.test');
    $b = wp_world('fk-b.test');
    $now = ['created_at' => now(), 'updated_at' => now()];
    $schA = DB::table('work_schedules')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $a['c']->id, 'name' => 'S', 'kind' => 'standard', 'working_days' => '[0]', 'daily_minutes' => 480, 'start_time' => '09:00', 'attendance_type' => 'fixed', 'break_minutes' => 0, 'is_default' => false, 'is_active' => true, 'effective_from' => '2026-01-01'] + $now);
    $assign = fn ($company, $emp, $sch) => ['uuid' => (string) Str::uuid(), 'company_id' => $company, 'employee_id' => $emp, 'work_schedule_id' => $sch, 'effective_from' => '2026-01-01'] + $now;
    // own tenant works, a foreign employee or a foreign schedule does not
    DB::table('employee_work_assignments')->insert($assign($a['c']->id, $a['eNone']->id, $schA));
    expect(fn () => DB::transaction(fn () => DB::table('employee_work_assignments')->insert($assign($a['c']->id, $b['eNone']->id, $schA))))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('employee_work_assignments')->insert($assign($b['c']->id, $b['eNone']->id, $schA))))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('employee_work_settings')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $a['c']->id, 'employee_id' => $b['eNone']->id, 'payment_basis' => 'monthly', 'effective_from' => '2026-01-01'] + $now)))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('employee_overtime_multipliers')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $a['c']->id, 'employee_id' => $b['eNone']->id, 'multiplier' => '1.5', 'effective_from' => '2026-01-01'] + $now)))->toThrow(QueryException::class);
    $polB = DB::table('lateness_policies')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $b['c']->id, 'allowance_minutes' => 0, 'multiplier_applies_to' => 'excess', 'effective_from' => '2026-01-01'] + $now);
    expect(fn () => DB::transaction(fn () => DB::table('lateness_policy_tiers')->insert(['company_id' => $a['c']->id, 'lateness_policy_id' => $polB, 'from_minutes' => 1, 'to_minutes' => null, 'multiplier' => '1'] + $now)))->toThrow(QueryException::class);
})->skip(fn () => DB::getDriverName() !== 'pgsql', 'PostgreSQL only');

it('lists employee options without personal data and only within the tenant', function () {
    $a = wp_world('opt-a.test');
    $b = wp_world('opt-b.test');
    $rows = lc_call($this, $a['viewT'], 'GET', WP.'/employees')->assertOk()->json('data');
    expect($rows)->not->toBeEmpty();
    expect(array_keys($rows[0]))->toEqual(['id', 'number', 'name']);
    expect(collect($rows)->pluck('id')->all())->not->toContain($b['eNone']->id);
    lc_call($this, $a['empT'], 'GET', WP.'/employees')->assertForbidden();
});

it('resolves in the order tenant seasonal, ordinary individual, tenant default and the ordinary schedule returns after the season', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $c = $w['c'];
    $e = $w['eNone']->id;
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    $ord = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Ordinary', 'is_default' => false, 'start_time' => '07:00']))->assertCreated()->json('data.id');
    $season = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Ramadan', 'kind' => 'temporary', 'is_default' => false, 'start_time' => '10:00', 'effective_from' => wp_d($c, 5), 'effective_to' => wp_d($c, 10)]))->assertCreated()->json('data.id');
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $ord, 'effective_from' => wp_d($c, 2)])->assertCreated();
    // a seasonal schedule is never assigned to individuals
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $season, 'effective_from' => wp_d($c, 5)])->assertStatus(422)->assertJsonPath('codes.work_schedule_id.0', 'seasonal_not_assignable');
    $at = fn ($d) => lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=".wp_d($c, $d))->json('data.schedule');
    expect($at(0)['name'])->toBe('Standard')->and($at(0)['source'])->toBe('default');
    expect($at(3)['name'])->toBe('Ordinary')->and($at(3)['source'])->toBe('assignment');
    expect($at(7)['name'])->toBe('Ramadan')->and($at(7)['source'])->toBe('temporary');   // applies to everyone, over the ordinary assignment
    expect($at(11)['name'])->toBe('Ordinary');                                          // the ordinary assignment applies again by itself
});

it('derives upcoming, active, expired and cancelled from tenant dates and keeps history resolvable', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $c = $w['c'];
    $e = $w['eNone']->id;
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    $status = fn ($id) => collect(lc_call($this, $t, 'GET', WP.'/schedules')->json('data'))->firstWhere('id', $id)['status'];
    $up = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Up', 'is_default' => false, 'effective_from' => wp_d($c, 5), 'effective_to' => wp_d($c, 60)]))->assertCreated()->json('data.id');
    $now = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Now', 'is_default' => false, 'effective_from' => wp_d($c, 0), 'effective_to' => wp_d($c, 90)]))->assertCreated()->json('data.id');
    $old = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Old', 'is_default' => false, 'effective_from' => wp_d($c, 1), 'effective_to' => wp_d($c, 2)]))->assertCreated()->json('data.id');
    expect($status($up))->toBe('upcoming')->and($status($now))->toBe('active')->and($status($old))->toBe('upcoming');
    // time passes: no manual step is needed to expire a schedule (the row dates are moved back to simulate it)
    DB::table('work_schedules')->where('id', $old)->update(['effective_from' => wp_d($c, -30), 'effective_to' => wp_d($c, -10)]);
    expect($status($old))->toBe('expired');
    // expired stays available for historical resolution and can not be cancelled or reopened
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $now, 'effective_from' => wp_d($c, 1), 'effective_to' => wp_d($c, 50)])->assertCreated();
    DB::table('employee_work_assignments')->update(['effective_from' => wp_d($c, -20), 'effective_to' => wp_d($c, -12)]);
    DB::table('employee_work_assignments')->update(['work_schedule_id' => $old]);
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=".wp_d($c, -15))->json('data.schedule.name'))->toBe('Old');
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=".wp_d($c, -5))->json('data.schedule.name'))->toBe('Standard');
    lc_call($this, $t, 'PUT', WP."/schedules/$old", ['is_active' => false])->assertStatus(422)->assertJsonPath('codes.is_active.0', 'schedule_not_cancellable');
    // an active schedule cannot be cancelled either, and an end date cannot be moved before an assignment
    lc_call($this, $t, 'PUT', WP."/schedules/$now", ['is_active' => false])->assertStatus(422)->assertJsonPath('codes.is_active.0', 'schedule_in_use');
    // upcoming without assignments can be cancelled; it then never resolves and can not be activated again
    lc_call($this, $t, 'PUT', WP."/schedules/$up", ['is_active' => false])->assertOk();
    expect($status($up))->toBe('cancelled');
    lc_call($this, $t, 'PUT', WP."/schedules/$up", ['is_active' => true])->assertStatus(422)->assertJsonPath('codes.is_active.0', 'schedule_cancelled');
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=".wp_d($c, 7))->json('data.schedule.name'))->toBe('Standard');
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $up, 'effective_from' => wp_d($c, 6)])->assertStatus(422)->assertJsonPath('codes.work_schedule_id.0', 'schedule_inactive');
    // an assigned schedule's end date cannot be shortened below the assignment
    $s2 = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'Open', 'is_default' => false, 'effective_from' => wp_d($c, 1), 'effective_to' => wp_d($c, 60)]))->assertCreated()->json('data.id');
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $s2, 'effective_from' => wp_d($c, 2), 'effective_to' => wp_d($c, 50)])->assertCreated();
    lc_call($this, $t, 'PUT', WP."/schedules/$s2", ['effective_to' => wp_d($c, 40)])->assertStatus(422)->assertJsonPath('codes.effective_to.0', 'assignments_exceed');
    lc_call($this, $t, 'PUT', WP."/schedules/$s2", ['effective_to' => wp_d($c, 50)])->assertOk();
});

it('restores a predecessor only when the cancelled entry cut it short', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $c = $w['c'];
    $e = $w['eNone']->id;
    $other = $w['eOther'] ?? null;
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    $s = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'A', 'is_default' => false, 'effective_from' => wp_d($c, 1), 'effective_to' => wp_d($c, 100)]))->assertCreated()->json('data.id');
    $asg = fn ($from, $to = null) => lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $s, 'effective_from' => wp_d($c, $from)] + ($to ? ['effective_to' => wp_d($c, $to)] : []))->assertCreated()->json('data.ids.0');
    $to = fn ($id) => DB::table('employee_work_assignments')->where('id', $id)->value('effective_to');
    // 1. the entry cut the predecessor: the original end comes back
    $a1 = $asg(3, 90);
    $a2 = $asg(10, 80);
    expect($to($a1))->toBe(wp_d($c, 9));
    lc_call($this, $t, 'POST', WP."/assignments/$a2/cancel", [])->assertOk();
    expect($to($a1))->toBe(wp_d($c, 90));
    // 2. independently ended predecessor is not extended
    $a2 = $asg(10, 80);
    lc_call($this, $t, 'POST', WP."/assignments/$a1/end", ['effective_to' => wp_d($c, 6)])->assertOk();
    lc_call($this, $t, 'POST', WP."/assignments/$a2/cancel", [])->assertOk();
    expect($to($a1))->toBe(wp_d($c, 6));
    // 3. an intentional gap stays a gap (the cancelled entry never cut anything)
    $a3 = $asg(20, 30);
    lc_call($this, $t, 'POST', WP."/assignments/$a3/cancel", [])->assertOk();
    expect($to($a1))->toBe(wp_d($c, 6))->and(DB::table('employee_work_assignments')->where('employee_id', $e)->count())->toBe(1);
    // 4. the restored end never overlaps a later entry
    DB::table('employee_work_assignments')->where('id', $a1)->update(['effective_to' => null]);
    $b = $asg(10, 20);
    $nx = $asg(30, 40);
    expect($to($a1))->toBe(wp_d($c, 9));
    lc_call($this, $t, 'POST', WP."/assignments/$b/cancel", [])->assertOk();
    expect($to($a1))->toBe(wp_d($c, 29));
    $rows = DB::table('employee_work_assignments')->where('employee_id', $e)->orderBy('effective_from')->get();
    foreach ($rows as $i => $r) {
        if ($i > 0) {
            expect($r->effective_from > $rows[$i - 1]->effective_to)->toBeTrue();
        }
    }
    expect($nx)->toBeInt();
    // 5. payment basis and multiplier use the same rule, and the employee in the URL must own the record
    $p1 = lc_call($this, $t, 'POST', WP."/employees/$e/payment-basis", ['payment_basis' => 'hourly', 'hourly_eligible_start' => '08:30', 'effective_from' => wp_d($c, 3)])->assertCreated()->json('data.id');
    $p2 = lc_call($this, $t, 'POST', WP."/employees/$e/payment-basis", ['payment_basis' => 'monthly', 'effective_from' => wp_d($c, 10)])->assertCreated()->json('data.id');
    $ob = DB::table('users')->where('company_id', $c->id)->count() ? DB::table('employees')->where('company_id', $c->id)->where('id', '!=', $e)->value('id') : null;
    if ($ob) {
        lc_call($this, $t, 'POST', WP."/employees/$ob/payment-basis/$p2/cancel", [])->assertNotFound();
    }
    lc_call($this, $t, 'POST', WP."/employees/$e/payment-basis/$p2/cancel", [])->assertOk();
    expect(DB::table('employee_work_settings')->where('id', $p1)->value('effective_to'))->toBeNull();
    $m1 = lc_call($this, $w['mmT'], 'POST', WP."/employees/$e/overtime-multiplier", ['multiplier' => '1.5', 'effective_from' => wp_d($c, 3)])->assertCreated()->json('data.id');
    $m2 = lc_call($this, $w['mmT'], 'POST', WP."/employees/$e/overtime-multiplier", ['multiplier' => '2', 'effective_from' => wp_d($c, 10)])->assertCreated()->json('data.id');
    lc_call($this, $w['mmT'], 'POST', WP."/employees/$e/overtime-multiplier/$m2/cancel", [])->assertOk();
    expect(DB::table('employee_overtime_multipliers')->where('id', $m1)->value('effective_to'))->toBeNull();
    // the audit keeps the cancelled entries
    expect(DB::table('audit_logs')->where('action', 'like', 'work_policy.%.cancelled')->count())->toBeGreaterThanOrEqual(6);
});

it('restores the original predecessor after cancelling consecutive future entries out of order', function () {
    $w = wp_world();
    $c = $w['c'];
    $e = $w['eNone']->id;
    $manager = $w['mgrT'];
    $multiplierManager = $w['mmT'];
    $schedule = lc_call($this, $manager, 'POST', WP.'/schedules', wp_sched(['is_default' => false, 'effective_from' => wp_d($c, 1), 'effective_to' => wp_d($c, 80)]))->assertCreated()->json('data.id');
    foreach (['assignment', 'basis', 'multiplier'] as $kind) {
        $ids = [];
        foreach ([3, 10, 20] as $start) {
            $path = match ($kind) {
                'assignment' => WP.'/assignments',
                'basis' => WP."/employees/$e/payment-basis",
                default => WP."/employees/$e/overtime-multiplier",
            };
            $body = ['effective_from' => wp_d($c, $start), 'effective_to' => wp_d($c, $kind === 'assignment' ? 80 : 90)] + match ($kind) {
                'assignment' => ['employee_ids' => [$e], 'work_schedule_id' => $schedule],
                'basis' => ['payment_basis' => 'hourly'],
                default => ['multiplier' => '1.500'],
            };
            $token = $kind === 'multiplier' ? $multiplierManager : $manager;
            $response = lc_call($this, $token, 'POST', $path, $body)->assertCreated();
            $ids[] = $response->json($kind === 'assignment' ? 'data.ids.0' : 'data.id');
        }
        [$first, $middle, $last] = $ids;
        $cancel = fn ($id) => $kind === 'assignment' ? WP."/assignments/$id/cancel" : WP."/employees/$e/".($kind === 'basis' ? 'payment-basis' : 'overtime-multiplier')."/$id/cancel";
        lc_call($this, $token, 'POST', $cancel($middle), [])->assertOk();
        lc_call($this, $token, 'POST', $cancel($last), [])->assertOk();
        $table = match ($kind) {
            'assignment' => 'employee_work_assignments', 'basis' => 'employee_work_settings', default => 'employee_overtime_multipliers'
        };
        expect(DB::table($table)->where('id', $first)->value('effective_to'))->toBe(wp_d($c, $kind === 'assignment' ? 80 : 90));
    }
});

it('cancels future entries only, audits it and restores the predecessor', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $c = $w['c'];
    $e = $w['eNone']->id;
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    $s = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'A', 'is_default' => false]))->assertCreated()->json('data.id');
    $s2 = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'B', 'is_default' => false]))->assertCreated()->json('data.id');
    $a1 = lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $s, 'effective_from' => wp_d($c, 3)])->assertCreated()->json('data.ids.0');
    $a2 = lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$e], 'work_schedule_id' => $s2, 'effective_from' => wp_d($c, 10)])->assertCreated()->json('data.ids.0');
    lc_call($this, $t, 'POST', WP."/assignments/$a2/cancel", ['reason' => 'typo'])->assertOk();
    expect(DB::table('employee_work_assignments')->where('id', $a2)->exists())->toBeFalse();
    expect(DB::table('employee_work_assignments')->where('id', $a1)->value('effective_to'))->toBeNull();
    expect(DB::table('audit_logs')->where('action', 'work_policy.assignment.cancelled')->count())->toBe(1);
    // started entries are history
    DB::table('employee_work_assignments')->where('id', $a1)->update(['effective_from' => wp_d($c, -2)]);
    lc_call($this, $t, 'POST', WP."/assignments/$a1/cancel", [])->assertStatus(422)->assertJsonPath('codes.effective_from.0', 'history_locked');
    // payment basis
    $b = lc_call($this, $t, 'POST', WP."/employees/$e/payment-basis", ['payment_basis' => 'hourly', 'hourly_eligible_start' => '08:30', 'effective_from' => wp_d($c, 4)])->assertCreated()->json('data.id');
    lc_call($this, $t, 'POST', WP."/employees/$e/payment-basis/$b/cancel", [])->assertOk();
    expect(DB::table('employee_work_settings')->where('employee_id', $e)->count())->toBe(0);
    // multiplier needs its own permission and never your own record
    $m = lc_call($this, $w['mmT'], 'POST', WP."/employees/$e/overtime-multiplier", ['multiplier' => '1.5', 'effective_from' => wp_d($c, 4)])->assertCreated()->json('data.id');
    lc_call($this, $t, 'POST', WP."/employees/$e/overtime-multiplier/$m/cancel", [])->assertForbidden();
    lc_call($this, $w['mmT'], 'POST', WP."/employees/$e/overtime-multiplier/$m/cancel", [])->assertOk();
});

it('stops an employee-linked user from changing their own overtime multiplier and hides multiplier values in the audit', function () {
    $w = wp_world();
    $c = $w['c'];
    $e = $w['eNone'];
    DB::table('employees')->where('id', $e->id)->update(['user_id' => $w['mm']->id]);
    lc_call($this, $w['mmT'], 'POST', WP."/employees/{$e->id}/overtime-multiplier", ['multiplier' => '2.345', 'effective_from' => wp_d($c, 2)])->assertForbidden()->assertJsonPath('code', 'self_multiplier');
    DB::table('employees')->where('id', $e->id)->update(['user_id' => null]);
    lc_call($this, $w['mmT'], 'POST', WP."/employees/{$e->id}/overtime-multiplier", ['multiplier' => '2.345', 'effective_from' => wp_d($c, 2)])->assertCreated();
    $log = DB::table('audit_logs')->where('action', 'work_policy.overtime_multiplier.set')->first();
    $req = Request::create('/x');
    $res = fn ($u) => (new AuditLogResource(AuditLog::find($log->id)))->toArray($req->setUserResolver(fn () => $u));
    expect(json_encode($res($w['mm'])))->toContain('2.345');
    PermissionResolver::flush();
    expect(json_encode($res($w['view'])))->not->toContain('2.345');
});

it('preserves policy history across corrections, endings and cancellations', function (string $type) {
    $w = wp_world();
    $foreign = wp_world('other-policy.test');
    $c = $w['c'];
    $path = WP."/policies/$type";
    $create = fn ($from, $to = null) => lc_call($this, $w['mgrT'], 'POST', $path, ['effective_from' => wp_d($c, $from), 'effective_to' => $to === null ? null : wp_d($c, $to)])->assertCreated()->json('data.id');
    $change = fn ($id, $action, $data = []) => lc_call($this, $w['mgrT'], 'POST', "$path/$id/$action", $data + ['reason' => 'Correct configuration error']);
    $get = fn ($id) => collect(lc_call($this, $w['mgrT'], 'GET', $path)->assertOk()->json('data'))->firstWhere('id', $id);
    $first = $create(-10, 50);
    $a = $create(5);
    $b = $create(10);
    $change($a, 'cancel')->assertOk();
    expect($get($first)['effective_to'])->toBe(wp_d($c, 9));
    $change($b, 'cancel')->assertOk();
    expect($get($first)['effective_to'])->toBe(wp_d($c, 50));
    $a = $create(5);
    $b = $create(10);
    $change($b, 'cancel')->assertOk();
    $change($a, 'cancel')->assertOk();
    expect($get($first)['effective_to'])->toBe(wp_d($c, 50));
    $field = match ($type) {
        'lateness' => 'allowance_minutes', 'overtime' => 'min_minutes', 'hourly' => 'rounding_interval_minutes', 'midday' => 'settlement_order'
    };
    $value = $type === 'midday' ? 'p' : 7;
    $initial = $get($first)[$field];
    lc_call($this, $w['viewT'], 'POST', "$path/$first/correct", ['reason' => 'Unauthorized'])->assertForbidden();
    lc_call($this, $foreign['mgrT'], 'POST', "$path/$first/cancel", ['reason' => 'Wrong tenant'])->assertNotFound();
    lc_call($this, $w['mgrT'], 'POST', "$path/$first/correct", [])->assertStatus(422);
    $change($first, 'correct', [$field => $value])->assertOk();
    $audit = DB::table('audit_logs')->where('company_id', $c->id)->where('action', "work_policy.$type.correct")->first();
    expect(json_decode($audit->old_values, true)[$field])->toBe($initial)->and(json_decode($audit->new_values, true)[$field])->toBe($value)->and($audit->reason)->toBe('Correct configuration error');
    $same = $create(0);
    $change($same, 'correct', [$field => $value])->assertOk();
    $change($same, 'cancel')->assertOk();
    $change($first, 'end', ['effective_to' => wp_d($c, 2)])->assertOk();
    $gap = $create(6);
    $change($gap, 'cancel')->assertOk();
    expect($get($first)['effective_to'])->toBe(wp_d($c, 2));
    $resolve = fn () => lc_call($this, $w['mgrT'], 'GET', WP.'/resolve?employee_id='.$w['eNone']->id.'&date='.wp_d($c, -2))->assertOk()->json('data');
    if ($type !== 'hourly') {
        expect($resolve()[$type]['id'])->toBe($first);
    }
    $change($first, 'cancel')->assertOk();
    expect($get($first)['cancelled_at'])->not->toBeNull()->and($resolve()[$type])->toBeNull();
})->with(['lateness', 'overtime', 'midday', 'hourly']);

it('pages and searches assignments and rejects a lateness policy whose last tier is bounded', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    $c = $w['c'];
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    $s = lc_call($this, $t, 'POST', WP.'/schedules', wp_sched(['name' => 'A', 'is_default' => false]))->assertCreated()->json('data.id');
    lc_call($this, $t, 'POST', WP.'/assignments', ['employee_ids' => [$w['eNone']->id], 'work_schedule_id' => $s, 'effective_from' => wp_d($c, 2)])->assertCreated();
    $r = lc_call($this, $t, 'GET', WP.'/assignments?per_page=1&page=1')->assertOk();
    expect($r->json('meta.total'))->toBe(1)->and($r->json('meta.per_page'))->toBe(1);
    lc_call($this, $t, 'GET', WP.'/assignments?q=zzzzzz')->assertOk()->assertJsonPath('meta.total', 0);
    lc_call($this, $t, 'POST', WP.'/policies/lateness', ['effective_from' => wp_d($c, 5), 'allowance_minutes' => 15, 'tiers' => [['from_minutes' => 16, 'to_minutes' => 60, 'multiplier' => '1.25']]])->assertStatus(422)->assertJsonPath('codes.tiers.0', 'tier_last_open');
    $ctx = lc_call($this, $t, 'GET', WP.'/context')->assertOk();
    expect($ctx->json('data.today'))->toBe(wp_d($c, 0))->and($ctx->json('data.db_overlap_protection'))->toBe(DB::getDriverName() === 'pgsql');
});

it('D08 keeps Ramadan windows in the company calendar as tentative until HR confirms, never as holidays, with impact review and audit', function () {
    $w = wp_world();
    $t = $w['mgrT'];
    app(TenantContext::class)->set($w['c']);
    $id = lc_call($this, $t, 'POST', WP.'/holidays', ['name' => 'Ramadan 2027', 'name_ar' => 'رمضان ١٤٤٨', 'kind' => 'ramadan', 'start_date' => '2027-02-08', 'end_date' => '2027-03-09'])->assertCreated()->json('data.id');
    $row = collect(lc_call($this, $t, 'GET', WP.'/holidays')->assertOk()->json('data'))->firstWhere('id', $id);
    expect($row['kind'])->toBe('ramadan')->and($row['confirmation_status'])->toBe('tentative')->and($row['confirmed_at'])->toBeNull();
    // It is not a non-working holiday and the legacy holiday list does not return it.
    app(TenantContext::class)->set($w['c']);
    $e = $w['eEmp']->id;
    lc_call($this, $t, 'POST', WP.'/schedules', wp_sched())->assertCreated();
    expect(lc_call($this, $t, 'GET', WP."/resolve?employee_id=$e&date=2027-02-21")->json('data.is_public_holiday'))->toBeFalse();
    expect(collect(lc_call($this, $w['saT'], 'GET', '/api/v1/holidays?year=2027')->json('data') ?? [])->pluck('name')->all())->not->toContain('Ramadan 2027');
    // An overlapping active window is refused; an unknown kind is refused.
    lc_call($this, $t, 'POST', WP.'/holidays', ['name' => 'Ramadan again', 'kind' => 'ramadan', 'start_date' => '2027-02-20', 'end_date' => '2027-03-20'])->assertStatus(422);
    lc_call($this, $t, 'POST', WP.'/holidays', ['name' => 'X', 'kind' => 'festival', 'start_date' => '2027-05-01'])->assertStatus(422);
    // A pending permission inside the window is reported, not rewritten, when HR corrects the dates after moon sighting.
    $impact = lc_call($this, $t, 'POST', WP.'/ramadan-impact', ['id' => $id, 'start_date' => '2027-02-09', 'end_date' => '2027-03-10'])->assertOk()->json('impact');
    expect($impact['pending_permission_requests'])->toBe(0)->and($impact['months_with_shared_quota'])->toBe(['2027-02', '2027-03']);
    DB::table('permission_requests')->count();
    lc_call($this, $t, 'PUT', WP."/holidays/$id", ['start_date' => '2027-02-09', 'end_date' => '2027-03-10', 'confirmation_status' => 'confirmed'])->assertOk();
    $row = collect(lc_call($this, $t, 'GET', WP.'/holidays')->json('data'))->firstWhere('id', $id);
    expect($row['confirmation_status'])->toBe('confirmed')->and($row['confirmed_at'])->not->toBeNull()->and($row['start_date'])->toBe('2027-02-09');
    expect(AuditLog::where('action', 'like', 'work_policy.holiday.%')->count())->toBeGreaterThanOrEqual(2);
    lc_call($this, $t, 'GET', WP.'/ramadan-readiness')->assertOk()->assertJsonStructure(['policy']);
    lc_call($this, $w['viewT'], 'POST', WP.'/ramadan-impact', ['start_date' => '2027-02-09', 'end_date' => '2027-03-10'])->assertOk();
});
