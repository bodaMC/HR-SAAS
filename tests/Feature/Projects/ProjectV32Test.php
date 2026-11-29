<?php

/** V3.2 corrections: phases discontinued for new work, validation codes, unused subproject removal, lifecycle without phase blockers. Synthetic data only. */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

it('V32 a new assignment to a phase is refused, nested errors carry stable codes, and the project and subproject scopes still work', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V32A');
    $id = $t['id'];
    $r = pv_asg($this, $w, $id, $w['emps'][1]['e']->id, 'member', ['scope_type' => 'phase', 'phase_id' => $t['p1']])->assertUnprocessable();
    expect($r->json('errors'))->toHaveKey('assignments.0.scope_type')->and($r->json('codes')['assignments.0.scope_type'])->toContain('phases_discontinued');
    expect(DB::table('project_assignments')->where('project_id', $id)->count())->toBe(0);
    pv_asg($this, $w, $id, $w['emps'][1]['e']->id, 'member')->assertCreated();
    pv_asg($this, $w, $id, $w['emps'][2]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']])->assertCreated();
});

it('V32 every backend denial code has an English and Arabic message', function () {
    $src = collect(File::allFiles(app_path('Projects')))->map(fn ($f) => file_get_contents($f->getPathname()))->implode("\n");
    preg_match_all("/deny\(\d+, '([a-z_]+)'/", $src, $m);
    $codes = array_unique($m[1]);
    foreach (['en', 'ar'] as $l) {
        $lang = trans('projects', [], $l);
        $missing = array_filter($codes, fn ($c) => ! isset($lang[$c]));
        expect(array_values($missing))->toBe([], "missing $l: ".implode(',', $missing));
    }
});

it('V32 closing a project with only open phases needs no decision and closes them', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V32B');
    $id = $t['id'];
    DB::table('project_subprojects')->where('project_id', $id)->update(['status' => 'completed']);
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/preview", ['action' => 'complete'])->assertOk()->json('data');
    expect($pv['children_decision_required'])->toBeFalse();
    pv_call($this, $w['t'], 'POST', "/projects/$id/transitions/confirm", ['action' => 'complete', 'version' => $pv['version'], 'confirm' => true])->assertOk();
    expect(DB::table('project_phases')->where('project_id', $id)->whereIn('status', ['planned', 'active', 'on_hold'])->count())->toBe(0);
});

it('V32 an unused subproject is removed with its empty hidden phases, a used one is blocked with reasons', function () {
    $w = pv_world();
    $t = p3_tree($this, $w, 'V32C');
    $id = $t['id'];
    pv_asg($this, $w, $id, $w['emps'][1]['e']->id, 'member', ['scope_type' => 'subproject', 'subproject_id' => $t['s1']])->assertCreated();
    $r = pv_call($this, $w['t'], 'DELETE', "/projects/$id/subprojects/{$t['s1']}")->assertStatus(409);
    expect($r->json('code'))->toBe('scope_in_use')->and($r->json('blockers'))->toContain('has_assignments');
    pv_call($this, $w['t'], 'DELETE', "/projects/$id/subprojects/{$t['s2']}")->assertSuccessful();
    expect(DB::table('project_subprojects')->where('id', $t['s2'])->exists())->toBeFalse()->and(DB::table('project_phases')->where('id', $t['p2'])->exists())->toBeFalse();
});

it('V32 an unused draft with empty subprojects can be removed, one with assignments cannot', function () {
    $w = pv_world();
    $id = pv_project($this, $w, 'V32D', false);
    pv_call($this, $w['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S1', 'name' => 'One'])->assertCreated();
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/removal/preview", [])->assertOk()->json('data');
    expect($pv['blockers'])->toBe([])->and($pv['deletable'])->toBeTrue();
    pv_asg($this, $w, $id, $w['emps'][1]['e']->id, 'member')->assertCreated();
    $pv = pv_call($this, $w['t'], 'POST', "/projects/$id/removal/preview", [])->assertOk()->json('data');
    expect($pv['deletable'])->toBeFalse()->and($pv['blockers'])->toContain('has_assignments');
});
