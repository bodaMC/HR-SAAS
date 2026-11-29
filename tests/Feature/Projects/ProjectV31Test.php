<?php

/** V3.1 hotfix: remaining parts of F18, F22 and F25. Synthetic data only. */

use App\Models\Department;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

it('F18 closure summary and audit count every ended and cancelled assignment once, child scopes included', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V31A');
    $id = $t['id'];
    $t['px'] = pv_call($this, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'PX', 'name' => 'Project phase'])->assertCreated()->json('data.id');
    pv_first($this, $w, $id, $w['emps'][1]['e']->id, 'member');
    pv_first($this, $w, $id, $w['emps'][2]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $t['px']]);
    pv_first($this, $w, $id, $w['emps'][3]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']]);
    pv_first($this, $w, $id, $w['emps'][4]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $t['p2'], 'starts_on' => now()->addDays(5)->toDateString()]);
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'complete'])->assertOk()->json('data');
    pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/confirm", ['action' => 'complete', 'version' => $pv['version'], 'confirm' => true, 'children_decision' => 'complete'])->assertOk();
    $ended = DB::table('project_assignments')->where('project_id', $id)->where('status', 'ended')->count();
    $cancelled = DB::table('project_assignments')->where('project_id', $id)->where('status', 'cancelled')->count();
    expect($ended)->toBe(3)->and($cancelled)->toBe(1);
    $ev = DB::table('project_transitions')->where('project_id', $id)->whereNull('scope_type')->where('action', 'complete')->first();
    $sum = json_decode($ev->summary, true);
    expect($sum['ended'])->toBe(3)->and($sum['cancelled'])->toBe(1)->and($sum['children'])->toBe(5);
    // one audit entry per assignment, none duplicated
    $audits = DB::table('audit_logs')->where('action', 'project.assignment.ended')->get();
    expect($audits->count())->toBe(4);
    $closed = DB::table('project_transitions')->where('project_id', $id)->whereNotNull('scope_type')->get();
    $perScope = $closed->sum(fn ($r) => (json_decode($r->summary, true)['ended'] ?? 0) + (json_decode($r->summary, true)['cancelled'] ?? 0));
    expect($perScope)->toBe(3); // phase, subproject and the future phase row: each is counted in its own scope event, the project-wide row only in the project event
    $pa = DB::table('audit_logs')->where('action', 'project.transitioned')->orderByDesc('id')->first();
    expect(json_encode(json_decode($pa->new_values ?? $pa->after ?? '{}', true)))->toContain('"ended":3');
});

it('F22 a department head is offered only visible scope ids, and legitimate department staffing still works', function () {
    $w = pv_world();
    app(TenantContext::class)->set($w['c']);
    $d1 = Department::factory()->create();
    app(TenantContext::class)->clear();
    $head = $w['emps'][1];
    DB::table('employees')->where('id', $head['e']->id)->update(['department_id' => $d1->id, 'is_hod' => true]);
    DB::table('employees')->where('id', $w['emps'][2]['e']->id)->update(['department_id' => $d1->id]);
    DB::table('employees')->where('id', $w['emps'][3]['e']->id)->update(['department_id' => $d1->id]);
    lc_role($w['c'], ['projects.view.department', 'projects.members.manage.department'], $head['u']);
    $t = p3_tree($this, $w, 'V31B');
    pv_first($this, $w, $t['id'], $w['emps'][2]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']]);
    $ab = pv_call($this, $head['t'], 'GET', "/projects/{$t['id']}")->assertOk()->json('data.abilities');
    $m = $ab['scopes']['members'];
    expect($ab['manage_members'])->toBeTrue()->and($m['project'])->toBeTrue()
        ->and($m['subproject_ids'])->toBe([$t['s1']])->and($m['phase_ids'])->toBe([$t['p1']])
        ->and($m['subproject_ids'])->not->toContain($t['s2'])->and($m['phase_ids'])->not->toContain($t['p2']);
    pv_asg($this, $w, $t['id'], $w['emps'][3]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']], $head['t'])->assertCreated();
});

it('F25 termination preview uses the selected termination date and matches execution', function () {
    $w = lc_world();
    lc_role($w['c'], PV_ALL, $w['hr']);
    $roles = DB::table('project_roles')->where('company_id', $w['c']->id)->pluck('id', 'code');
    $id = lc_call($this, $w['hrT'], 'POST', '/api/v1/projects', ['name' => 'EXP2', 'code' => 'EXP2'])->json('data.id');
    $pv = lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$id/transitions/preview", ['action' => 'activate'])->json('data');
    lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'activate', 'version' => $pv['version'], 'confirm' => true])->assertOk();
    $e = $w['eNone'];
    $aid = lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$id/assignments", ['assignments' => [['employee_id' => $e->id, 'project_role_id' => $roles['member'], 'starts_on' => now()->subDays(10)->toDateString()]]])->assertCreated()->json('data.created.0');
    DB::table('project_assignments')->where('id', $aid)->update(['ends_on' => now()->subDays(3)->toDateString()]);
    $back = now()->subDays(5)->toDateString();
    expect(lc_call($this, $w['hrT'], 'GET', "/api/v1/employees/{$e->id}/project-impact?action=terminate")->assertOk()->json('data.ending'))->toBe(0);
    expect(lc_call($this, $w['hrT'], 'GET', "/api/v1/employees/{$e->id}/project-impact?action=terminate&date=$back")->assertOk()->json('data.ending'))->toBe(1);
    lc_call($this, $w['hrT'], 'GET', "/api/v1/employees/{$e->id}/project-impact?action=terminate&date=nope")->assertStatus(422);
    lc_call($this, $w['saT'], 'POST', "/api/v1/employees/{$e->id}/terminate", lc_body($e, ['termination_date' => $back]))->assertOk();
    $row = DB::table('project_assignments')->find($aid);
    expect($row->status)->toBe('ended')->and($row->end_cause)->toBe('employee_terminated')->and($row->ends_on)->toBe($back);
});

it('F18 direct subproject closure records child counts and counts each assignment once', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V32');
    $phase = ['scope_type' => 'phase', 'phase_id' => $t['p1']];
    pv_first($this, $w, $t['id'], $w['emps'][1]['e']->id, 'member', $phase);
    pv_first($this, $w, $t['id'], $w['emps'][2]['e']->id, 'member', $phase + ['starts_on' => now()->addDay()->toDateString()]);
    pv_first($this, $w, $t['id'], $w['emps'][3]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']]);

    pv_scope($this, $w['t'], $t['id'], 'subproject', $t['s1'], 'complete');

    $events = DB::table('project_transitions')->where('project_id', $t['id'])->where('action', 'complete');
    $child = json_decode((clone $events)->where('scope_type', 'phase')->where('scope_id', $t['p1'])->value('summary'), true);
    $parent = json_decode($events->where('scope_type', 'subproject')->where('scope_id', $t['s1'])->value('summary'), true);
    expect($child)->toMatchArray(['ended' => 1, 'cancelled' => 1])
        ->and($parent)->toMatchArray(['ended' => 2, 'cancelled' => 1, 'child_phases' => 1])
        ->and(DB::table('audit_logs')->where('action', 'project.assignment.ended')->count())->toBe(3);
});
