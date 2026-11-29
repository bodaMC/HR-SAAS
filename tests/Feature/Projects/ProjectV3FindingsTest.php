<?php

/** FINAL V3 review findings F17 to F26, one block each (focused regression tests). Synthetic data only. */

use App\Models\Department;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

// ---------------------------------------------------------------- F17

it('F17 a participant sees only current management that applies to their scope, never other branches or future appointments', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V3A');
    $id = $t['id'];
    [$mgr, $a, $b, $fut, $other] = array_map(fn ($i) => $w['emps'][$i]['e']->id, [1, 2, 3, 4, 5]);
    pv_first($this, $w, $id, $mgr, 'main_project_manager');
    pv_first($this, $w, $id, $a, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']]);
    p3_raw_asg($w, $id, $b, 'deputy_manager', 'deputy_manager', ['scope_type' => 'subproject', 'subproject_id' => $t['s2']]);
    p3_raw_asg($w, $id, $fut, 'deputy_manager', 'deputy_manager', ['scope_type' => 'project'], now()->addDays(10)->toDateString());
    $mine = $w['emps'][2]['t'];
    foreach (["/projects/$id/management", "/projects/$id"] as $uri) {
        $j = pv_call($this, $mine, 'GET', $uri)->assertOk()->json('data');
        $m = $uri === "/projects/$id" ? $j['management'] : $j;
        expect(collect($m['assignments'])->pluck('employee.id')->all())->toBe([$mgr]);
    }
    // a tenant-wide viewer still sees everything, including the scheduled appointment and the other branch
    $all = pv_call($this, $w['t'], 'GET', "/projects/$id/management")->assertOk()->json('data');
    expect(collect($all['assignments'])->pluck('employee.id')->all())->toEqualCanonicalizing([$mgr, $b, $fut]);
});

// ---------------------------------------------------------------- F21

it('F21 aggregate counts never exceed what the viewer may see', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V3B');
    $id = $t['id'];
    [$mgr, $a, $b, $c] = array_map(fn ($i) => $w['emps'][$i]['e']->id, [1, 2, 3, 4]);
    pv_first($this, $w, $id, $mgr, 'main_project_manager');
    pv_first($this, $w, $id, $a, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']]);
    pv_first($this, $w, $id, $b, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s2']]);
    pv_first($this, $w, $id, $c, 'member', ['scope_type' => 'phase', 'phase_id' => $t['p2']]);
    $mine = $w['emps'][2]['t'];
    $d = pv_call($this, $mine, 'GET', "/projects/$id")->assertOk()->json('data');
    expect($d['team_count'])->toBe(2)->and($d['counts'])->toBe(['subprojects' => 1, 'phases' => 1]);
    $row = collect(pv_call($this, $mine, 'GET', '/projects')->assertOk()->json('data'))->firstWhere('id', $id);
    expect($row['team_count'])->toBe(2);
    $full = pv_call($this, $w['t'], 'GET', "/projects/$id")->assertOk()->json('data');
    expect($full['team_count'])->toBe(4)->and($full['counts'])->toBe(['subprojects' => 2, 'phases' => 2]);
});

// ---------------------------------------------------------------- F22

it('F22 a department head sees only the branches where the department works', function () {
    $w = pv_world();
    $c = $w['c'];
    app(TenantContext::class)->set($c);
    $d1 = Department::factory()->create();
    $d2 = Department::factory()->create();
    app(TenantContext::class)->clear();
    $head = $w['emps'][1];
    DB::table('employees')->where('id', $head['e']->id)->update(['department_id' => $d1->id, 'is_hod' => true]);
    DB::table('employees')->where('id', $w['emps'][2]['e']->id)->update(['department_id' => $d1->id]);
    DB::table('employees')->where('id', $w['emps'][3]['e']->id)->update(['department_id' => $d2->id]);
    lc_role($c, ['projects.view.department'], $head['u']);
    $t = p3_tree($this, $w, 'V3C');
    $id = $t['id'];
    pv_first($this, $w, $id, $w['emps'][4]['e']->id, 'main_project_manager');
    pv_first($this, $w, $id, $w['emps'][2]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']]);
    pv_first($this, $w, $id, $w['emps'][3]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s2']]);
    $team = pv_call($this, $head['t'], 'GET', "/projects/$id/team")->assertOk()->json('data');
    expect(collect($team)->pluck('employee.id')->all())->toEqualCanonicalizing([$w['emps'][4]['e']->id, $w['emps'][2]['e']->id]);
    $st = pv_call($this, $head['t'], 'GET', "/projects/$id/structure")->assertOk()->json('data');
    expect(collect($st['subprojects'])->pluck('id')->all())->toBe([$t['s1']])->and(collect($st['phases'])->pluck('id')->all())->toBe([$t['p1']]);
    $mx = pv_call($this, $head['t'], 'GET', "/projects/$id/matrix")->assertOk()->json('data');
    expect(collect($mx['phases'])->pluck('id')->all())->toBe([$t['p1']]);
    $d = pv_call($this, $head['t'], 'GET', "/projects/$id")->assertOk()->json('data');
    expect($d['team_count'])->toBe(2)->and($d['counts'])->toBe(['subprojects' => 1, 'phases' => 1]);
});

// ---------------------------------------------------------------- F23

it('F23 scope filters must belong to the project and be visible to the viewer', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V3D');
    $o = p3_tree($this, $w, 'V3E');
    $id = $t['id'];
    pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'main_project_manager');
    pv_first($this, $w, $id, $w['emps'][2]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']]);
    // tenant-wide viewer: own project scopes work, another project's scope and a mismatched pair are refused
    pv_call($this, $w['t'], 'GET', "/projects/$id/team?subproject_id={$t['s2']}")->assertOk();
    pv_call($this, $w['t'], 'GET', "/projects/$id/team?subproject_id={$o['s1']}")->assertUnprocessable();
    pv_call($this, $w['t'], 'GET', "/projects/$id/team?phase_id={$o['p1']}")->assertUnprocessable();
    pv_call($this, $w['t'], 'GET', "/projects/$id/team?subproject_id={$t['s1']}&phase_id={$t['p2']}")->assertUnprocessable();
    pv_call($this, $w['t'], 'GET', "/projects/$id/team?subproject_id=999999")->assertUnprocessable();
    // a participant cannot probe a branch outside their own scope: same answer as a foreign id
    $mine = $w['emps'][2]['t'];
    pv_call($this, $mine, 'GET', "/projects/$id/team?subproject_id={$t['s1']}")->assertOk();
    pv_call($this, $mine, 'GET', "/projects/$id/team?subproject_id={$t['s2']}")->assertUnprocessable();
    pv_call($this, $mine, 'GET', "/projects/$id/team?phase_id={$t['p2']}")->assertUnprocessable();
});

// ---------------------------------------------------------------- F20

it('F20 a future-dated replacement leaves the incumbent in office, with authority, until the day before the new person starts', function () {
    $w = pv_world();
    lc_role($w['c'], ['projects.view.managed', 'projects.members.manage.managed', 'projects.managers.manage.managed'], $w['emps'][1]['u']);
    $id = pv_project($this, $w, 'V3F');
    $old = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'main_project_manager', ['starts_on' => now()->subDays(5)->toDateString()]);
    $on = now()->addDays(5)->toDateString();
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$old/replace", ['employee_id' => $w['emps'][2]['e']->id, 'effective_on' => $on])->assertCreated();
    $row = DB::table('project_assignments')->find($old);
    expect($row->status)->toBe('active')->and($row->ends_on)->toBe(now()->addDays(4)->toDateString());
    $m = pv_call($this, $w['t'], 'GET', "/projects/$id/management")->assertOk()->json('data');
    expect($m['main_manager']['employee']['id'])->toBe($w['emps'][1]['e']->id);
    $d = pv_call($this, $w['emps'][1]['t'], 'GET', "/projects/$id")->assertOk()->json('data');
    expect($d['abilities']['manage_members'])->toBeTrue()->and($d['abilities']['manage_managers'])->toBeTrue();
    pv_asg($this, $w, $id, $w['emps'][3]['e']->id, 'member', [], $w['emps'][1]['t'])->assertCreated();
    $list = collect(pv_call($this, $w['t'], 'GET', '/projects')->json('data'))->firstWhere('id', $id);
    expect($list['main_manager']['id'])->toBe($w['emps'][1]['e']->id);
});

it('F20 a replacement effective tomorrow keeps the incumbent active through today, and one effective today ends them yesterday', function () {
    $w = pv_world();
    lc_role($w['c'], ['projects.view.managed', 'projects.members.manage.managed'], $w['emps'][1]['u']);
    $id = pv_project($this, $w, 'V3G');
    $old = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'main_project_manager', ['starts_on' => now()->subDays(5)->toDateString()]);
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$old/replace", ['employee_id' => $w['emps'][2]['e']->id, 'effective_on' => now()->addDay()->toDateString()])->assertCreated();
    $row = DB::table('project_assignments')->find($old);
    expect($row->status)->toBe('active')->and($row->ends_on)->toBe(now()->toDateString());
    $d = pv_call($this, $w['emps'][1]['t'], 'GET', "/projects/$id")->assertOk()->json('data');
    expect($d['abilities']['manage_members'])->toBeTrue();
    expect(pv_call($this, $w['t'], 'GET', "/projects/$id/management")->json('data.main_manager.employee.id'))->toBe($w['emps'][1]['e']->id);
    // a replacement effective today ends the incumbent yesterday, as before
    $w2 = $w;
    $id2 = pv_project($this, $w2, 'V3H');
    $o2 = pv_first($this, $w2, $id2, $w2['emps'][1]['e']->id, 'main_project_manager', ['starts_on' => now()->subDays(5)->toDateString()]);
    pv_call($this, $w2['t'], 'POST', "/projects/$id2/assignments/$o2/replace", ['employee_id' => $w2['emps'][2]['e']->id])->assertCreated();
    expect(DB::table('project_assignments')->find($o2)->status)->toBe('ended');
});

// ---------------------------------------------------------------- F24

it('F24 a completion preview cannot confirm a cancellation, and the same holds for scopes', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V3I');
    $id = $t['id'];
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'complete'])->assertOk()->json('data');
    pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/confirm", ['action' => 'cancel', 'version' => $pv['version'], 'confirm' => true, 'children_decision' => 'cancel'])->assertStatus(409);
    expect(DB::table('projects')->find($id)->status)->toBe('active');
    $sv = pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/{$t['p1']}/transitions/preview", ['action' => 'complete'])->assertOk()->json('data');
    pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/{$t['p1']}/transitions/confirm", ['action' => 'cancel', 'version' => $sv['version'], 'confirm' => true])->assertStatus(409);
    expect(DB::table('project_phases')->find($t['p1'])->status)->not->toBe('cancelled');
});

// ---------------------------------------------------------------- F19

it('F19 archive and unarchive keep the completion date and the restoration candidates', function () {
    $w = pv_world();
    $id = pv_project($this, $w, 'V3J');
    $a = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'member', ['starts_on' => now()->subDays(4)->toDateString()]);
    pv_move($this, $w['t'], $id, 'complete');
    $end = DB::table('projects')->find($id)->actual_end_date;
    DB::table('projects')->where('id', $id)->update(['actual_end_date' => now()->subDays(2)->toDateString()]);
    pv_move($this, $w['t'], $id, 'archive');
    pv_move($this, $w['t'], $id, 'unarchive');
    expect(DB::table('projects')->find($id)->actual_end_date)->toBe(now()->subDays(2)->toDateString())->and(DB::table('projects')->find($id)->status)->toBe('completed');
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($pv['restorable'])->toBe([$a]);
    expect($end)->not->toBeNull();
});

// ---------------------------------------------------------------- F18

it('F18 closing a project closes each open phase through its own event, so a later phase reopening offers the right team', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V3K');
    $id = $t['id'];
    $t['p1'] = pv_call($this, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'PX', 'name' => 'Project phase'])->assertCreated()->json('data.id');
    $x = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $t['p1']]);
    pv_scope($this, $w['t'], $id, 'phase', $t['p1'], 'complete');
    pv_scope($this, $w['t'], $id, 'phase', $t['p1'], 'reopen'); // X is not restored
    $y = pv_first($this, $w, $id, $w['emps'][2]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $t['p1']]);
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'complete'])->assertOk()->json('data');
    pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/confirm", ['action' => 'complete', 'version' => $pv['version'], 'confirm' => true, 'children_decision' => 'complete'])->assertOk();
    expect(DB::table('project_transitions')->where('project_id', $id)->where('scope_type', 'phase')->where('scope_id', $t['p1'])->count())->toBe(3);
    pv_move($this, $w['t'], $id, 'reopen');
    $sp = pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/{$t['p1']}/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($sp['restorable'])->toBe([$y])->and($sp['restorable'])->not->toContain($x);
});

// ---------------------------------------------------------------- F25

it('F25 a termination or deletion keeps naturally expired assignments as expired history', function () {
    $w = lc_world();
    lc_role($w['c'], PV_ALL, $w['hr']);
    $roles = DB::table('project_roles')->where('company_id', $w['c']->id)->pluck('id', 'code');
    $id = lc_call($this, $w['hrT'], 'POST', '/api/v1/projects', ['name' => 'EXP', 'code' => 'EXP'])->json('data.id');
    $pv = lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$id/transitions/preview", ['action' => 'activate'])->json('data');
    lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'activate', 'version' => $pv['version'], 'confirm' => true])->assertOk();
    $e = $w['eNone'];
    $aid = lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$id/assignments", ['assignments' => [['employee_id' => $e->id, 'project_role_id' => $roles['member'], 'starts_on' => now()->subDays(10)->toDateString()]]])->assertCreated()->json('data.created.0');
    DB::table('project_assignments')->where('id', $aid)->update(['ends_on' => now()->subDays(3)->toDateString()]);
    $imp = lc_call($this, $w['hrT'], 'GET', "/api/v1/employees/{$e->id}/project-impact?action=terminate")->assertOk()->json('data');
    expect($imp['ending'])->toBe(0);
    lc_call($this, $w['saT'], 'POST', "/api/v1/employees/{$e->id}/terminate", lc_body($e))->assertOk();
    $row = DB::table('project_assignments')->find($aid);
    expect($row->end_cause)->toBe('expired')->and($row->ends_on)->toBe(now()->subDays(3)->toDateString())->and($row->ended_by)->toBeNull();
});

// ---------------------------------------------------------------- F26 (backend part: the scope choices a department-only head is offered)

it('F26 a department-only head is offered scope choices and can submit a staffing request', function () {
    $w = pv_world();
    app(TenantContext::class)->set($w['c']);
    $d1 = Department::factory()->create();
    app(TenantContext::class)->clear();
    $head = $w['emps'][1];
    DB::table('employees')->where('id', $head['e']->id)->update(['department_id' => $d1->id, 'is_hod' => true]);
    DB::table('employees')->where('id', $w['emps'][2]['e']->id)->update(['department_id' => $d1->id]);
    lc_role($w['c'], ['projects.view.department', 'projects.members.manage.department'], $head['u']);
    $t = p3_tree($this, $w, 'V3L');
    pv_first($this, $w, $t['id'], $head['e']->id, 'member');
    $ab = pv_call($this, $head['t'], 'GET', "/projects/{$t['id']}")->assertOk()->json('data.abilities');
    expect($ab['manage_members'])->toBeTrue()->and($ab['scopes']['members']['project'])->toBeTrue()->and($ab['scopes']['members']['subproject_ids'])->toContain($t['s1'])->and($ab['scopes']['department_only'])->toBeTrue();
    pv_asg($this, $w, $t['id'], $w['emps'][2]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']], $head['t'])->assertCreated();
});
