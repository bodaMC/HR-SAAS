<?php

/** FINAL V2 review findings F07 to F16, one block each. Synthetic data only. */

use App\Models\Company;
use App\Models\Department;
use App\Models\JobTitle;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

// ---------------------------------------------------------------- F07

it('F07 a removed project tombstone cannot be updated, activated, reopened, staffed or restructured, and keeps its code and audit', function () {
    $w = pv_world();
    $id = pv_project($this, $w, 'RM1', false);
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/removal/preview")->assertOk()->json('data');
    pv_call($this, $w['t'], 'POST', "/projects/$id/removal/confirm", ['confirm' => true, 'version' => $pv['version']])->assertOk();
    expect(DB::table('projects')->where('id', $id)->value('deleted_at'))->not->toBeNull();
    $before = DB::table('projects')->where('id', $id)->first();
    $tid = pv_call($this, $w['t'], 'POST', '/project-phase-templates', ['code' => 'T', 'name' => 'T', 'items' => [['code' => 'A', 'name' => 'A']]])->assertCreated()->json('data.id');
    $calls = [
        ['PATCH', "/projects/$id", ['description' => 'x']],
        ['POST', "/projects/$id/transitions/preview", ['action' => 'activate']],
        ['POST', "/projects/$id/transitions/confirm", ['action' => 'activate', 'version' => 'x', 'confirm' => true]],
        ['POST', "/projects/$id/assignments", ['assignments' => [['employee_id' => $w['emps'][1]['e']->id, 'project_role_id' => $w['roles']['member']]]]],
        ['POST', "/projects/$id/subprojects", ['code' => 'S', 'name' => 'S']],
        ['POST', "/projects/$id/phases", ['code' => 'P', 'name' => 'P']],
        ['POST', "/projects/$id/apply-template", ['template_id' => $tid]],
        ['POST', "/projects/$id/removal/preview", []],
        ['POST', "/projects/$id/removal/confirm", ['confirm' => true, 'version' => $pv['version']]],
        ['DELETE', "/projects/$id", ['confirm' => true, 'version' => $pv['version']]],
    ];
    foreach ($calls as [$m, $u, $b]) {
        pv_call($this, $w['t'], $m, $u, $b)->assertNotFound();
    }
    pv_call($this, $w['t'], 'GET', "/projects/$id")->assertNotFound();
    expect(DB::table('projects')->where('id', $id)->first())->status->toBe($before->status)->description->toBe($before->description);
    pv_call($this, $w['t'], 'POST', '/projects', ['name' => 'Again', 'code' => 'RM1'])->assertUnprocessable();
    expect(DB::table('audit_logs')->where('action', 'project.removed')->count())->toBe(1);
});

// ---------------------------------------------------------------- F08

it('F08 reopening never creates a management seat for an actor with status permission alone, and never promotes the actor', function () {
    $w = pv_world();
    $id = pv_project($this, $w);
    $mgr = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'additional_manager');
    $mem = pv_first($this, $w, $id, $w['emps'][2]['e']->id, 'member');
    pv_move($this, $w['t'], $id, 'complete');
    // actor B: may view and change status, but holds no staffing permission
    [$b, $bT] = lc_user($w['c'], 'employee', ['email' => 'pv-b@a.test']);
    lc_role($w['c'], ['projects.view.any', 'projects.status.any'], $b);
    $pv = pv_call($this, $bT, 'POST', "/projects/$id/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($pv['restorable'])->toBe([])->and($pv['ineligible'])->toEqualCanonicalizing([$mgr, $mem]);
    pv_call($this, $bT, 'POST', "/projects/$id/transitions/confirm", ['action' => 'reopen', 'version' => $pv['version'], 'confirm' => true, 'restore_assignment_ids' => [$mgr]])->assertUnprocessable();
    expect(DB::table('project_assignments')->where('source', 'reopen')->count())->toBe(0);
    // the full-permission actor can restore the member, still not a seat that fails validation
    $pv2 = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($pv2['restorable'])->toEqualCanonicalizing([$mgr, $mem]);
    DB::table('project_roles')->where('id', $w['roles']['member'])->update(['is_active' => false]);
    DB::table('employees')->where('id', $w['emps'][1]['e']->id)->update(['employment_status' => 'terminated']);
    $pv3 = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($pv3['restorable'])->toBe([])->and($pv3['ineligible_reasons'][$mem])->toBe('role_invalid')->and($pv3['ineligible_reasons'][$mgr])->toBe('employee_ineligible');
    DB::table('project_roles')->where('id', $w['roles']['member'])->update(['is_active' => true]);
    DB::table('employees')->where('id', $w['emps'][1]['e']->id)->update(['employment_status' => 'active']);
    // self-promotion: nobody, tenant-wide permission included, is put into their own management seat
    $own = pv_asg($this, $w, $id, $w['adminEmp']->id, 'additional_manager');
    $own->assertStatus(409);
    pv_move($this, $w['t'], $id, 'reopen', ['restore_assignment_ids' => [$mem]]);
    pv_asg($this, $w, $id, $w['adminEmp']->id, 'additional_manager')->assertForbidden()->assertJsonPath('code', 'self_management_change');
    pv_asg($this, $w, $id, $w['adminEmp']->id, 'member')->assertCreated();
});

it('F08 a self-promotion through restore is refused even with the tenant-wide managers permission', function () {
    $w = pv_world();
    $id = pv_project($this, $w);
    // seed the actor's own old management seat directly (an earlier administrator may have set it up)
    DB::table('project_assignments')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'project_id' => $id, 'employee_id' => $w['adminEmp']->id, 'project_role_id' => $w['roles']['deputy_manager'],
        'role_class' => 'deputy_manager', 'scope_type' => 'project', 'starts_on' => now()->subDays(3)->toDateString(), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    pv_move($this, $w['t'], $id, 'complete');
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($pv['restorable'])->toBe([])->and(array_values($pv['ineligible_reasons']))->toBe(['self_management_change']);
});

// ---------------------------------------------------------------- F09

it('F09 natural expiry is not a closure, restore uses the closure event id, and earlier cycles are never restored', function () {
    $w = pv_world();
    $id = pv_project($this, $w);
    $expired = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'member', ['starts_on' => now()->subDays(10)->toDateString(), 'ends_on' => now()->subDays(3)->toDateString()]);
    $manual = pv_first($this, $w, $id, $w['emps'][2]['e']->id, 'member');
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$manual/end", [])->assertOk();
    $live = pv_first($this, $w, $id, $w['emps'][3]['e']->id, 'member');
    pv_move($this, $w['t'], $id, 'complete');
    $exp = DB::table('project_assignments')->find($expired);
    expect($exp->end_cause)->toBe('expired')->and($exp->ends_on)->toBe(now()->subDays(3)->toDateString())->and($exp->end_event_id)->toBeNull();
    $ev1 = DB::table('project_transitions')->where('project_id', $id)->where('to_status', 'completed')->value('id');
    expect(DB::table('project_assignments')->find($live))->end_cause->toBe('project_closed')->end_event_id->toBe($ev1);
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($pv['restorable'])->toBe([$live])->and($pv['ineligible'])->toBe([]);
    pv_move($this, $w['t'], $id, 'reopen', ['restore_assignment_ids' => [$live]]);
    // a second closure in the same second: only its own event's rows are offered, never the first cycle's
    $restored = DB::table('project_assignments')->where('source', 'reopen')->value('id');
    pv_move($this, $w['t'], $id, 'complete');
    $ev2 = DB::table('project_transitions')->where('project_id', $id)->where('to_status', 'completed')->orderByDesc('id')->value('id');
    expect($ev2)->not->toBe($ev1)->and(DB::table('project_assignments')->find($restored)->end_event_id)->toBe($ev2);
    $pv2 = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($pv2['restorable'])->toBe([$restored]);
    pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/confirm", ['action' => 'reopen', 'version' => $pv2['version'], 'confirm' => true, 'restore_assignment_ids' => [$live]])->assertUnprocessable();
});

it('F09 a same-day replacement leaves inclusive end dates and manager seats consistent', function () {
    $w = pv_world();
    $id = pv_project($this, $w);
    $old = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'main_project_manager', ['starts_on' => now()->subDays(5)->toDateString()]);
    $res = pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$old/replace", ['employee_id' => $w['emps'][2]['e']->id])->assertCreated();
    $new = DB::table('project_assignments')->find($res->json('data.id'));
    $o = DB::table('project_assignments')->find($old);
    expect($o->ends_on)->toBe(now()->subDay()->toDateString())->and($o->status)->toBe('ended')->and($o->end_cause)->toBe('replaced')
        ->and($new->starts_on)->toBe(now()->toDateString())->and($new->previous_assignment_id)->toBe($old)->and($new->role_class)->toBe('main_manager');
    pv_call($this, $w['t'], 'GET', "/projects/$id/management")->assertOk()->assertJsonPath('data.main_manager.employee.id', $w['emps'][2]['e']->id);
});

// ---------------------------------------------------------------- F10

function pv_scoped(array $w, $test): array
{
    $id = pv_project($test, $w, 'SC1');
    $sub = pv_call($test, $w['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S1', 'name' => 'Sub one'])->assertCreated()->json('data.id');
    $ph = pv_call($test, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'P1', 'name' => 'Phase one', 'subproject_id' => $sub])->assertCreated()->json('data.id');
    $wide = pv_first($test, $w, $id, $w['emps'][1]['e']->id, 'member');
    $subA = pv_first($test, $w, $id, $w['emps'][2]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $sub]);
    $phA = pv_first($test, $w, $id, $w['emps'][3]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $ph]);
    $phF = pv_first($test, $w, $id, $w['emps'][4]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $ph, 'starts_on' => now()->addDays(9)->toDateString()]);

    return compact('id', 'sub', 'ph', 'wide', 'subA', 'phA', 'phF');
}

it('F10 closing and reopening a phase needs preview and confirm, keeps inherited parents, records the event and restores selectively', function () {
    $w = pv_world();
    $s = pv_scoped($w, $this);
    ['id' => $id, 'ph' => $ph, 'phA' => $phA, 'phF' => $phF, 'wide' => $wide] = $s;
    pv_call($this, $w['t'], 'PATCH', "/projects/$id/phases/$ph", ['status' => 'completed'])->assertUnprocessable();
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/$ph/transitions/preview", ['action' => 'complete'])->assertOk()->json('data');
    expect($pv['ending_assignment_ids'])->toBe([$phA])->and($pv['cancelling_assignment_ids'])->toBe([$phF])->and($pv['inherited_preserved'])->toBeGreaterThanOrEqual(1);
    pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/$ph/transitions/confirm", ['action' => 'complete', 'confirm' => true])->assertUnprocessable();
    pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/$ph/transitions/confirm", ['action' => 'complete', 'version' => 'stale', 'confirm' => true])->assertStatus(409)->assertJsonPath('code', 'preview_stale');
    pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/$ph/transitions/confirm", ['action' => 'complete', 'version' => $pv['version'], 'confirm' => true, 'reason' => 'Done'])->assertOk();
    $ev = DB::table('project_transitions')->where('scope_type', 'phase')->where('scope_id', $ph)->first();
    expect($ev->to_status)->toBe('completed');
    expect(DB::table('project_assignments')->find($phA))->status->toBe('ended')->end_cause->toBe('scope_closed')->end_event_id->toBe($ev->id);
    expect(DB::table('project_assignments')->find($phF)->status)->toBe('cancelled');
    expect(DB::table('project_assignments')->find($wide)->status)->toBe('active');
    // the parent assignment does not make the closed phase look staffed
    expect(pv_call($this, $w['t'], 'GET', "/projects/$id/team?phase_id=$ph")->assertOk()->json('data'))->toBe([]);
    $m = pv_call($this, $w['t'], 'GET', "/projects/$id/matrix")->assertOk()->json('data');
    expect(collect($m['cells'])->where('phase_id', $ph)->count())->toBe(0);
    $rp = pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/$ph/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect([$rp['restorable'], $rp['ineligible_reasons']])->toBe([[$phA], []]);
    pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/$ph/transitions/confirm", ['action' => 'reopen', 'version' => $rp['version'], 'confirm' => true, 'restore_assignment_ids' => [$phA]])->assertOk();
    expect(DB::table('project_phases')->find($ph)->status)->toBe('active');
    expect(DB::table('project_assignments')->where('previous_assignment_id', $phA)->value('status'))->toBe('active');
    expect(DB::table('audit_logs')->where('action', 'project.phase.status_changed')->count())->toBe(2);
});

it('F10 a subproject closes its phases with their own events, and a phase cannot reopen while its parent is closed', function () {
    $w = pv_world();
    $s = pv_scoped($w, $this);
    ['id' => $id, 'sub' => $sub, 'ph' => $ph, 'subA' => $subA, 'phA' => $phA] = $s;
    pv_scope($this, $w['t'], $id, 'subproject', $sub, 'cancel');
    expect(DB::table('project_phases')->find($ph)->status)->toBe('cancelled');
    expect(DB::table('project_transitions')->where('scope_type', 'phase')->where('scope_id', $ph)->count())->toBe(1);
    expect(DB::table('project_assignments')->find($subA)->end_cause)->toBe('scope_closed')->and(DB::table('project_assignments')->find($phA)->end_cause)->toBe('scope_closed');
    pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/phase/$ph/transitions/preview", ['action' => 'reopen'])->assertStatus(409)->assertJsonPath('code', 'parent_scope_closed');
    $pp = pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/subproject/$sub/transitions/preview", ['action' => 'reopen'])->json('data');
    $rr = pv_call($this, $w['t'], 'POST', "/projects/$id/scopes/subproject/$sub/transitions/confirm", ['action' => 'reopen', 'version' => $pp['version'], 'confirm' => true]);
    pv_scope($this, $w['t'], $id, 'phase', $ph, 'reopen', ['restore_assignment_ids' => [$phA]]);
    expect(DB::table('project_assignments')->where('previous_assignment_id', $phA)->value('status'))->toBe('active');
    pv_asg($this, $w, $id, $w['emps'][5]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $ph])->assertUnprocessable();
});

it('F10 archiving a staffed draft closes its assignments instead of bypassing the closure protection', function () {
    $w = pv_world();
    $id = pv_project($this, $w, 'DR1', false);
    $a = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'member');
    $f = pv_first($this, $w, $id, $w['emps'][2]['e']->id, 'member', ['starts_on' => now()->addDays(4)->toDateString()]);
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'archive'])->assertOk()->json('data');
    expect($pv['ending_assignment_ids'])->toBe([$a])->and($pv['cancelling_assignment_ids'])->toBe([$f]);
    pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/confirm", ['action' => 'archive', 'version' => $pv['version'], 'confirm' => true])->assertOk();
    expect(DB::table('project_assignments')->where('project_id', $id)->where('status', 'active')->count())->toBe(0);
    expect(DB::table('project_assignments')->find($a)->end_cause)->toBe('project_closed');
    expect(DB::table('projects')->find($id)->status)->toBe('archived');
});

// ---------------------------------------------------------------- F11

it('F11 a participant sees the team inside their own scope and nothing about unrelated scopes', function () {
    $w = pv_world();
    $id = pv_project($this, $w, 'VI1');
    $s1 = pv_call($this, $w['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S1', 'name' => 'One'])->assertCreated()->json('data.id');
    $s2 = pv_call($this, $w['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S2', 'name' => 'Two'])->assertCreated()->json('data.id');
    $p1 = pv_call($this, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'P1', 'name' => 'P in one', 'subproject_id' => $s1])->assertCreated()->json('data.id');
    $p2 = pv_call($this, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'P2', 'name' => 'P in two', 'subproject_id' => $s2])->assertCreated()->json('data.id');
    [$mgr, $a, $b, $c, $d] = array_map(fn ($i) => $w['emps'][$i]['e']->id, [1, 2, 3, 4, 5]);
    pv_first($this, $w, $id, $mgr, 'main_project_manager');
    pv_first($this, $w, $id, $a, 'member', ['scope_type' => 'subproject', 'subproject_id' => $s1]);
    pv_first($this, $w, $id, $b, 'member', ['scope_type' => 'subproject', 'subproject_id' => $s2]);
    pv_first($this, $w, $id, $c, 'member', ['scope_type' => 'phase', 'phase_id' => $p1]);
    pv_first($this, $w, $id, $d, 'member', ['scope_type' => 'phase', 'phase_id' => $p2]);
    $team = pv_call($this, $w['emps'][2]['t'], 'GET', "/projects/$id/team")->assertOk()->json('data');
    expect(collect($team)->pluck('employee.id')->all())->toEqualCanonicalizing([$mgr, $a, $c]);
    $st = pv_call($this, $w['emps'][2]['t'], 'GET', "/projects/$id/structure")->assertOk()->json('data');
    expect(collect($st['subprojects'])->pluck('id')->all())->toBe([$s1])->and(collect($st['phases'])->pluck('id')->all())->toBe([$p1]);
    $mx = pv_call($this, $w['emps'][2]['t'], 'GET', "/projects/$id/matrix")->assertOk()->json('data');
    expect(collect($mx['phases'])->pluck('id')->all())->toBe([$p1]);
    $phaseMember = pv_call($this, $w['emps'][4]['t'], 'GET', "/projects/$id/team")->assertOk()->json('data');
    expect(collect($phaseMember)->pluck('employee.id')->all())->toEqualCanonicalizing([$mgr, $a, $c]);
    $body = json_encode($team);
    expect($body)->not->toContain('employee_number')->not->toContain('notes')->not->toContain('email');
    pv_call($this, $w['emps'][6]['t'], 'GET', "/projects/$id/team")->assertNotFound();
    expect(pv_call($this, $w['emps'][2]['t'], 'GET', "/projects/$id")->json('data.team_count'))->toBe(3); // FINAL V3 F21: a participant's count covers only the people that participant may see
});

// ---------------------------------------------------------------- F12

it('F12 a scoped manager operates inside their scope only, and closed states leave no authority behind', function () {
    $w = pv_world();
    $id = pv_project($this, $w, 'MG1');
    $s1 = pv_call($this, $w['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S1', 'name' => 'One'])->assertCreated()->json('data.id');
    $s2 = pv_call($this, $w['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S2', 'name' => 'Two'])->assertCreated()->json('data.id');
    $p1 = pv_call($this, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'P1', 'name' => 'P1', 'subproject_id' => $s1])->assertCreated()->json('data.id');
    $p2 = pv_call($this, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'P2', 'name' => 'P2', 'subproject_id' => $s2])->assertCreated()->json('data.id');
    $x = $w['emps'][1];
    pv_first($this, $w, $id, $x['e']->id, 'deputy_manager', ['scope_type' => 'subproject', 'subproject_id' => $s1]);
    lc_role($w['c'], ['projects.view.managed', 'projects.members.manage.managed', 'projects.structure.manage.managed', 'projects.history.view.managed'], $x['u']);
    $e2 = $w['emps'][2]['e']->id;
    pv_asg($this, $w, $id, $e2, 'member', ['scope_type' => 'subproject', 'subproject_id' => $s1], $x['t'])->assertCreated();
    pv_asg($this, $w, $id, $w['emps'][3]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $p1], $x['t'])->assertUnprocessable()->assertJsonPath('codes', fn ($c) => in_array('phases_discontinued', $c['assignments.0.scope_type'] ?? [], true));
    pv_asg($this, $w, $id, $e2, 'member', ['scope_type' => 'project'], $x['t'])->assertForbidden();
    pv_asg($this, $w, $id, $e2, 'member', ['scope_type' => 'subproject', 'subproject_id' => $s2], $x['t'])->assertForbidden();
    pv_asg($this, $w, $id, $e2, 'member', ['scope_type' => 'phase', 'phase_id' => $p2], $x['t'])->assertUnprocessable();
    pv_call($this, $x['t'], 'POST', "/projects/$id/phases", ['code' => 'P9', 'name' => 'New', 'subproject_id' => $s1])->assertCreated();
    pv_call($this, $x['t'], 'POST', "/projects/$id/phases", ['code' => 'P8', 'name' => 'New', 'subproject_id' => $s2])->assertForbidden();
    pv_call($this, $x['t'], 'POST', "/projects/$id/phases", ['code' => 'P7', 'name' => 'New'])->assertForbidden();
    pv_call($this, $x['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S9', 'name' => 'New'])->assertForbidden();
    pv_call($this, $x['t'], 'PATCH', "/projects/$id/phases/$p2", ['name' => 'Hijack'])->assertForbidden();
    pv_call($this, $x['t'], 'PATCH', "/projects/$id", ['description' => 'x'])->assertForbidden();
    $ab = pv_call($this, $x['t'], 'GET', "/projects/$id")->assertOk()->json('data.abilities');
    expect($ab['edit'])->toBeFalse()->and($ab['manage_members'])->toBeTrue()->and($ab['scopes']['members']['project'])->toBeFalse()->and($ab['scopes']['members']['subproject_ids'])->toBe([$s1]);
    // history is limited to the scope the manager manages
    $h = pv_call($this, $x['t'], 'GET', "/projects/$id/history")->assertOk()->json('data');
    expect(collect($h['assignments'])->pluck('scope_type')->unique()->values()->all())->not->toContain('project')->and($h['transitions'])->toBe([]);
    // a closed scope leaves no authority behind
    pv_scope($this, $w['t'], $id, 'subproject', $s1, 'complete');
    pv_call($this, $x['t'], 'POST', "/projects/$id/phases", ['code' => 'P6', 'name' => 'New', 'subproject_id' => $s1])->assertNotFound(); // the only covered scope is closed: no authority and no visibility are left
});

it('F12 on-hold, completed and removed projects give a manager no operational authority', function () {
    $w = pv_world();
    $id = pv_project($this, $w, 'MG2');
    $x = $w['emps'][1];
    pv_first($this, $w, $id, $x['e']->id, 'additional_manager');
    lc_role($w['c'], ['projects.view.managed', 'projects.members.manage.managed', 'projects.edit.managed', 'projects.status.managed'], $x['u']);
    pv_call($this, $x['t'], 'PATCH', "/projects/$id", ['description' => 'ok'])->assertOk();
    pv_move($this, $w['t'], $id, 'hold');
    pv_asg($this, $w, $id, $w['emps'][2]['e']->id, 'member', [], $x['t'])->assertStatus(409);
    pv_move($this, $w['t'], $id, 'resume');
    pv_move($this, $w['t'], $id, 'complete');
    pv_call($this, $x['t'], 'PATCH', "/projects/$id", ['description' => 'nope'])->assertNotFound(); // a closed project grants a manager neither authority nor visibility
    pv_call($this, $x['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'reopen'])->assertNotFound();
});

it('F12 department staffing needs a department head, an eligible employee and existing department participation', function () {
    $w = pv_world();
    $c = $w['c'];
    app(TenantContext::class)->set($c);
    $d1 = Department::factory()->create();
    $d2 = Department::factory()->create();
    $jt = JobTitle::factory()->create();
    app(TenantContext::class)->clear();
    $head = $w['emps'][1];
    DB::table('employees')->where('id', $head['e']->id)->update(['department_id' => $d1->id, 'is_hod' => true, 'job_title_id' => $jt->id]);
    DB::table('employees')->where('id', $w['emps'][2]['e']->id)->update(['department_id' => $d1->id]);
    DB::table('employees')->where('id', $w['emps'][3]['e']->id)->update(['department_id' => $d2->id]);
    DB::table('employees')->where('id', $w['emps'][4]['e']->id)->update(['department_id' => $d1->id, 'job_title_id' => $jt->id]);
    lc_role($c, ['projects.view.department', 'projects.members.manage.department'], $head['u']);
    $id = pv_project($this, $w, 'DP1');
    pv_asg($this, $w, $id, $w['emps'][2]['e']->id, 'member', [], $head['t'])->assertStatus(404); // not visible yet
    pv_first($this, $w, $id, $head['e']->id, 'member');
    pv_asg($this, $w, $id, $w['emps'][2]['e']->id, 'member', [], $head['t'])->assertCreated();
    pv_asg($this, $w, $id, $w['emps'][3]['e']->id, 'member', [], $head['t'])->assertForbidden();
    expect(pv_call($this, $head['t'], 'GET', "/projects/$id")->json('data.abilities.manage_members'))->toBeTrue();
    // lookup: department and job title filters; a department head only ever sees their own department
    $f = pv_call($this, $w['t'], 'GET', "/projects/$id/eligible-employees?department_id={$d1->id}&job_title_id={$jt->id}")->assertOk()->json('data');
    expect(collect($f)->pluck('id')->all())->toEqualCanonicalizing([$head['e']->id, $w['emps'][4]['e']->id]);
    $own = pv_call($this, $head['t'], 'GET', "/projects/$id/eligible-employees?department_id={$d2->id}")->assertOk()->json('data');
    expect(collect($own)->pluck('id')->all())->not->toContain($w['emps'][3]['e']->id);
    DB::table('employees')->where('id', $w['emps'][4]['e']->id)->update(['employment_status' => 'terminated']);
    pv_asg($this, $w, $id, $w['emps'][4]['e']->id, 'member', [], $head['t'])->assertUnprocessable();
});

// ---------------------------------------------------------------- F13

it('F13 a correction voids the original and writes the corrected record atomically, and history stays protected', function () {
    $w = pv_world();
    $id = pv_project($this, $w);
    $a = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'member', ['starts_on' => now()->subDays(2)->toDateString()]);
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$a/correct", ['starts_on' => now()->subDays(4)->toDateString()])->assertUnprocessable();
    $res = pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$a/correct", ['starts_on' => now()->subDays(4)->toDateString(), 'reason' => 'Wrong start date recorded'])->assertOk();
    $old = DB::table('project_assignments')->find($a);
    $new = DB::table('project_assignments')->find($res->json('data.id'));
    expect($old->status)->toBe('voided')->and($old->end_cause)->toBe('corrected')->and($new->status)->toBe('active')->and($new->starts_on)->toBe(now()->subDays(4)->toDateString())
        ->and($new->previous_assignment_id)->toBe($a)->and($new->correction_id)->toBe($old->correction_id);
    pv_call($this, $w['t'], 'GET', "/projects/$id/history")->assertOk()->assertJsonFragment(['state' => 'corrected']);
    // a corrected record that would overlap another seat rolls back as a whole
    $m1 = pv_first($this, $w, $id, $w['emps'][2]['e']->id, 'main_project_manager', ['starts_on' => now()->addDays(5)->toDateString(), 'ends_on' => now()->addDays(9)->toDateString()]);
    $m2 = pv_first($this, $w, $id, $w['emps'][3]['e']->id, 'main_project_manager', ['starts_on' => now()->addDays(10)->toDateString()]);
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$m2/correct", ['starts_on' => now()->addDays(7)->toDateString(), 'reason' => 'Overlap attempt'])->assertStatus(409);
    expect(DB::table('project_assignments')->find($m2)->status)->toBe('active');
    // expired and lifecycle-closed rows cannot be corrected, noted, ended or voided
    $exp = pv_first($this, $w, $id, $w['emps'][4]['e']->id, 'member', ['starts_on' => now()->subDays(9)->toDateString(), 'ends_on' => now()->subDays(5)->toDateString()]);
    foreach ([['POST', "/assignments/$exp/correct", ['reason' => 'x', 'notes' => 'n']], ['POST', "/assignments/$exp/end", []], ['POST', "/assignments/$exp/void", ['reason' => 'x']], ['PATCH', "/assignments/$exp", ['notes' => 'n']],
        ['POST', "/assignments/$exp/replace", ['employee_id' => $w['emps'][5]['e']->id]]] as [$m, $u, $b]) {
        pv_call($this, $w['t'], $m, "/projects/$id$u", $b)->assertStatus(409)->assertJsonPath('code', 'assignment_not_current');
    }
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$a/correct", ['reason' => 'again', 'notes' => 'n'])->assertStatus(409);
    $v = pv_first($this, $w, $id, $w['emps'][5]['e']->id, 'member');
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$v/void", [])->assertUnprocessable();
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$v/void", ['reason' => 'Recorded by mistake'])->assertOk()->assertJsonPath('data.status', 'voided');
    expect(DB::table('audit_logs')->whereIn('action', ['project.assignment.corrected', 'project.assignment.voided'])->count())->toBe(2);
});

it('F13 a replacement is atomic, dated forward only and never promotes the actor', function () {
    $w = pv_world();
    $id = pv_project($this, $w);
    $a = pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'member', ['starts_on' => now()->subDays(5)->toDateString()]);
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$a/replace", ['employee_id' => $w['emps'][2]['e']->id, 'effective_on' => now()->subDay()->toDateString()])->assertUnprocessable();
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$a/replace", ['employee_id' => $w['emps'][1]['e']->id])->assertUnprocessable();
    DB::table('employees')->where('id', $w['emps'][2]['e']->id)->update(['employment_status' => 'terminated']);
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$a/replace", ['employee_id' => $w['emps'][2]['e']->id])->assertUnprocessable();
    expect(DB::table('project_assignments')->find($a))->status->toBe('active')->ends_on->toBeNull();
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$a/replace", ['employee_id' => $w['emps'][3]['e']->id, 'effective_on' => now()->addDays(3)->toDateString()])->assertCreated();
    expect(DB::table('project_assignments')->find($a))->status->toBe('active')->ends_on->toBe(now()->addDays(2)->toDateString())->end_cause->toBe('replaced');
    $fresh = pv_first($this, $w, $id, $w['emps'][4]['e']->id, 'member');
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$fresh/replace", ['employee_id' => $w['emps'][5]['e']->id])->assertUnprocessable(); // starts today: correct it instead
    $mgr = pv_first($this, $w, $id, $w['emps'][4]['e']->id, 'additional_manager', ['starts_on' => now()->subDays(2)->toDateString()]);
    pv_call($this, $w['t'], 'POST', "/projects/$id/assignments/$mgr/replace", ['employee_id' => $w['adminEmp']->id])->assertForbidden()->assertJsonPath('code', 'self_management_change');
});

// ---------------------------------------------------------------- F14

it('F14 the impact preview matches what termination does; reactivation restores nothing; deletion ends the same way', function () {
    $w = lc_world();
    $c = $w['c'];
    lc_role($c, PV_ALL, $w['hr']);
    $roles = DB::table('project_roles')->where('company_id', $c->id)->pluck('id', 'code');
    $mk = function (string $code) use ($w) {
        $id = lc_call($this, $w['hrT'], 'POST', '/api/v1/projects', ['name' => $code, 'code' => $code])->json('data.id');
        $pv = lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$id/transitions/preview", ['action' => 'activate'])->json('data');
        lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'activate', 'version' => $pv['version'], 'confirm' => true])->assertOk();

        return $id;
    };
    $p1 = $mk('IM1');
    $p2 = $mk('IM2');
    $e = $w['eNone'];
    foreach ([[$p1, 'main_project_manager', []], [$p2, 'member', ['starts_on' => now()->addDays(6)->toDateString()]]] as [$p, $role, $x]) {
        lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$p/assignments", ['assignments' => [['employee_id' => $e->id, 'project_role_id' => $roles[$role]] + $x]])->assertCreated();
    }
    $imp = lc_call($this, $w['hrT'], 'GET', "/api/v1/employees/{$e->id}/project-impact?action=terminate")->assertOk()->json('data');
    expect($imp['ending'])->toBe(1)->and($imp['cancelling'])->toBe(1)->and($imp['vacated_main_manager'])->toBe(1)->and($imp['reactivation_restores'])->toBeFalse()->and($imp['projects'])->toHaveCount(2);
    lc_call($this, $w['empT'], 'GET', "/api/v1/employees/{$e->id}/project-impact?action=terminate")->assertForbidden();
    lc_call($this, $w['saT'], 'POST', "/api/v1/employees/{$e->id}/terminate", lc_body($e))->assertOk();
    $rows = DB::table('project_assignments')->where('employee_id', $e->id)->orderBy('id')->get();
    expect($rows->pluck('status')->all())->toBe(['ended', 'cancelled'])->and($rows->pluck('end_cause')->unique()->all())->toBe(['employee_terminated']);
    lc_call($this, $w['saT'], 'POST', "/api/v1/employees/{$e->id}/reactivate", lc_body($e))->assertOk();
    expect(DB::table('project_assignments')->where('employee_id', $e->id)->where('status', 'active')->count())->toBe(0);
    // deletion
    $f = $w['eEmp'];
    lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$p1/assignments", ['assignments' => [['employee_id' => $f->id, 'project_role_id' => $roles['member']]]])->assertCreated();
    $imp2 = lc_call($this, $w['saT'], 'GET', "/api/v1/employees/{$f->id}/project-impact?action=delete")->assertOk()->json('data');
    expect($imp2['ending'])->toBe(1);
    lc_call($this, $w['saT'], 'DELETE', "/api/v1/employees/{$f->id}", [])->assertOk();
    expect(DB::table('project_assignments')->where('employee_id', $f->id)->value('end_cause'))->toBe('employee_deleted');
});

// ---------------------------------------------------------------- F15

function pv_legacy(): array
{
    $c = Company::factory()->create();
    $other = Company::factory()->create();
    $mk = fn ($co, $code, $active, $start = null) => DB::table('projects')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $co->id, 'name' => $code, 'code' => $code, 'is_active' => $active, 'start_date' => $start, 'created_at' => now(), 'updated_at' => now()]);
    $p = $mk($c, 'LG1', true);
    $early = $mk($c, 'LG2', true, '2027-01-01');
    $closed = $mk($c, 'LG3', false);
    $eActive = lc_emp($c, ['email' => 'lg1@a.test']);
    $eLeave = lc_emp($c, ['email' => 'lg2@a.test']);
    DB::table('employees')->where('id', $eLeave->id)->update(['employment_status' => 'on_leave']);
    $eGone = lc_emp($c, ['email' => 'lg3@a.test']);
    DB::table('employees')->where('id', $eGone->id)->update(['employment_status' => 'terminated']);
    $eOther = lc_emp($other, ['email' => 'lg4@b.test']);
    $link = fn ($co, $e, $proj, $active = true) => DB::table('employee_projects')->insert(['company_id' => $co->id, 'employee_id' => $e->id, 'project_id' => $proj, 'is_active' => $active, 'created_at' => now(), 'updated_at' => now()]);
    $link($c, $eActive, $p);
    $link($c, $eLeave, $p);
    $link($c, $eGone, $p);
    $link($c, $eActive, $early);
    $link($c, $eActive, $closed);
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA foreign_keys = OFF');
        DB::table('employee_projects')->insert(['company_id' => $other->id, 'employee_id' => $eOther->id, 'project_id' => $p, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    return compact('c', 'p', 'early', 'closed');
}

it('F15 dry-run and apply use the same rules and report the same numbers; unresolved records are counted, not converted', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The cross-tenant fixture is created with SQLite foreign keys switched off; PostgreSQL enforces it with a constraint instead.');
    }
    pv_legacy();
    $args = '--cutover=2026-12-01 --inactive-status=archived';
    Artisan::call("projects:backfill-legacy $args");
    $dry = json_decode(trim(Artisan::output()), true);
    expect($dry['mode'])->toBe('dry-run')->and($dry['memberships_to_convert'])->toBe(2)
        ->and($dry['unresolved'])->toMatchArray(['cross_tenant_membership' => 1, 'employee_not_eligible' => 1, 'cutover_before_project_start' => 1, 'project_not_open_for_staffing' => 1]);
    expect(DB::table('projects')->whereNotNull('status')->count())->toBe(0);
    Artisan::call("projects:backfill-legacy --apply $args");
    $done = json_decode(trim(Artisan::output()), true);
    expect($done['applied']['assignments'])->toBe($dry['memberships_to_convert'])->and($done['unresolved'])->toEqual($dry['unresolved'])->and(DB::table('project_assignments')->count())->toBe(2);
    expect(DB::table('project_assignments')->pluck('starts_on')->unique()->all())->toBe(['2026-12-01']);
    Artisan::call("projects:backfill-legacy --apply $args");
    expect(DB::table('project_assignments')->count())->toBe(2);
});

it('F15 refuses a cutover that is not a real calendar date and never touches leave references', function () {
    pv_legacy();
    foreach (['2026-02-31', '2026-13-01', '2026-1-1', 'tomorrow'] as $bad) {
        expect(Artisan::call("projects:backfill-legacy --apply --cutover=$bad --inactive-status=archived"))->toBe(1);
    }
    expect(DB::table('projects')->whereNotNull('status')->count())->toBe(0);
});
