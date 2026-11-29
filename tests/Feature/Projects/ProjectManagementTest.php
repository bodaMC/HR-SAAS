<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/../AccountLifecycle/Support.php';

const PM_ALL = ['projects.view.any', 'projects.history.view.any', 'projects.create', 'projects.edit.any', 'projects.status.any', 'projects.archive', 'projects.delete',
    'projects.managers.manage.any', 'projects.members.manage.any', 'projects.structure.manage.any', 'projects.roles.configure', 'projects.templates.configure'];

function pm_world(array $perms = PM_ALL, string $d = 'a.test'): array
{
    $c = Company::factory()->create();
    [$admin, $t] = lc_user($c, 'employee', ['email' => "pm-admin@$d"]);
    lc_role($c, $perms, $admin);
    $emps = [];
    foreach (range(1, 4) as $i) {
        [$u, $tok] = lc_user($c, 'employee', ['email' => "u$i@$d"]);
        $emps[$i] = ['e' => lc_emp($c, ['user_id' => $u->id, 'email' => "w$i@$d"]), 'u' => $u, 't' => $tok];
    }
    $roles = DB::table('project_roles')->where('company_id', $c->id)->pluck('id', 'code')->all();

    return compact('c', 'admin', 't', 'emps', 'roles');
}

function pm_project($test, array $w, array $extra = []): array
{
    return lc_call($test, $w['t'], 'POST', '/api/v1/projects', $extra + ['name' => 'Synthetic', 'code' => 'P'.random_int(1000, 99999)])->assertCreated()->json('data');
}

function pm_activate($test, array $w, int $id): void
{
    $pv = lc_call($test, $w['t'], 'POST', "/api/v1/projects/$id/transitions/preview", ['action' => 'activate'])->assertOk()->json('data');
    lc_call($test, $w['t'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'activate', 'version' => $pv['version'], 'confirm' => true])->assertOk();
}

function pm_assign($test, array $w, int $id, array $rows, ?string $token = null)
{
    return lc_call($test, $token ?? $w['t'], 'POST', "/api/v1/projects/$id/assignments", ['assignments' => $rows]);
}

it('creates drafts through the lifecycle, keeps is_active consistent and never mandates a unique name', function () {
    $w = pm_world();
    $a = pm_project($this, $w, ['code' => 'A1', 'name' => 'Same']);
    $b = pm_project($this, $w, ['code' => 'A2', 'name' => 'Same']);
    expect($a['status'])->toBe('draft')->and($a['is_active'])->toBeFalse();
    lc_call($this, $w['t'], 'POST', '/api/v1/projects', ['name' => 'X', 'code' => 'A1'])->assertUnprocessable();
    lc_call($this, $w['t'], 'POST', '/api/v1/projects', ['name' => 'X', 'code' => 'A3', 'is_active' => true])->assertUnprocessable();
    lc_call($this, $w['t'], 'POST', '/api/v1/projects', ['name' => 'X', 'code' => 'A4', 'status' => 'completed'])->assertUnprocessable();
    lc_call($this, $w['t'], 'POST', '/api/v1/projects', ['name' => 'X', 'code' => 'A5', 'start_date' => '2026-05-02', 'end_date' => '2026-05-01'])->assertUnprocessable();
    pm_activate($this, $w, $a['id']);
    expect(DB::table('projects')->where('id', $a['id'])->first())->status->toBe('active')->is_active->toBeTruthy();
});

it('previews and confirms transitions, rejects stale previews and invalid moves', function () {
    $w = pm_world();
    $p = pm_project($this, $w);
    $id = $p['id'];
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/preview", ['action' => 'complete'])->assertStatus(409)->assertJsonPath('code', 'transition_not_allowed');
    $pv = lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/preview", ['action' => 'activate'])->json('data');
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'activate', 'version' => $pv['version']])->assertUnprocessable();
    lc_call($this, $w['t'], 'PATCH', "/api/v1/projects/$id", ['description' => 'changed after preview'])->assertOk();
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'activate', 'version' => $pv['version'], 'confirm' => true])->assertStatus(409)->assertJsonPath('code', 'preview_stale');
    pm_activate($this, $w, $id);
    expect(DB::table('project_transitions')->where('project_id', $id)->count())->toBe(1);
});

it('assigns with seats, duplicate and inheritance rules and no allocation percentages', function () {
    $w = pm_world();
    $id = pm_project($this, $w)['id'];
    pm_activate($this, $w, $id);
    $r = $w['roles'];
    [$e1, $e2, $e3] = [$w['emps'][1]['e']->id, $w['emps'][2]['e']->id, $w['emps'][3]['e']->id];
    pm_assign($this, $w, $id, [['employee_id' => $e1, 'project_role_id' => $r['main_project_manager']]])->assertCreated();
    pm_assign($this, $w, $id, [['employee_id' => $e2, 'project_role_id' => $r['main_project_manager']]])->assertStatus(409)->assertJsonPath('code', 'main_manager_seat_taken');
    pm_assign($this, $w, $id, [['employee_id' => $e2, 'project_role_id' => $r['member']]])->assertCreated();
    pm_assign($this, $w, $id, [['employee_id' => $e2, 'project_role_id' => $r['member']]])->assertUnprocessable();
    pm_assign($this, $w, $id, [['employee_id' => $e3, 'project_role_id' => $r['member'], 'allocation_percent' => 50]])->assertUnprocessable();
    $sub = lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/subprojects", ['code' => 'S1', 'name' => 'Sub'])->assertCreated()->json('data.id');
    pm_assign($this, $w, $id, [['employee_id' => $e2, 'project_role_id' => $r['member'], 'scope_type' => 'subproject', 'subproject_id' => $sub]])->assertUnprocessable();
    // atomic bulk: one bad row rolls back the good one
    $n = DB::table('project_assignments')->count();
    pm_assign($this, $w, $id, [['employee_id' => $e3, 'project_role_id' => $r['member']], ['employee_id' => 999999, 'project_role_id' => $r['member']]])->assertUnprocessable();
    expect(DB::table('project_assignments')->count())->toBe($n);
    // vacant seat is allowed
    $asg = DB::table('project_assignments')->where('role_class', 'main_manager')->value('id');
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/assignments/$asg/end", [])->assertOk()->assertJsonPath('data.status', 'ended');
    lc_call($this, $w['t'], 'GET', "/api/v1/projects/$id/management")->assertOk()->assertJsonPath('data.vacant', true);
    pm_assign($this, $w, $id, [['employee_id' => $e2, 'project_role_id' => $r['main_project_manager']]])->assertCreated();
});

it('rejects cross-company employees, roles and wrong-parent scopes', function () {
    $w = pm_world();
    $o = pm_world(PM_ALL, 'b.test');
    $id = pm_project($this, $w)['id'];
    $other = pm_project($this, $w)['id'];
    pm_activate($this, $w, $id);
    pm_assign($this, $w, $id, [['employee_id' => $o['emps'][1]['e']->id, 'project_role_id' => $w['roles']['member']]])->assertUnprocessable();
    pm_assign($this, $w, $id, [['employee_id' => $w['emps'][1]['e']->id, 'project_role_id' => $o['roles']['member']]])->assertUnprocessable();
    $sub = lc_call($this, $w['t'], 'POST', "/api/v1/projects/$other/subprojects", ['code' => 'S1', 'name' => 'Sub'])->assertCreated()->json('data.id');
    pm_assign($this, $w, $id, [['employee_id' => $w['emps'][1]['e']->id, 'project_role_id' => $w['roles']['member'], 'scope_type' => 'subproject', 'subproject_id' => $sub]])->assertUnprocessable();
    lc_call($this, $o['t'], 'GET', "/api/v1/projects/$id")->assertNotFound();
    lc_call($this, $o['t'], 'POST', "/api/v1/projects/$id/assignments", ['assignments' => [['employee_id' => $o['emps'][1]['e']->id, 'project_role_id' => $o['roles']['member']]]])->assertNotFound();
});

it('keeps permissions explicit: managers manage only their scope, never grant themselves, and an assignment alone grants nothing', function () {
    $w = pm_world();
    $id = pm_project($this, $w)['id'];
    pm_activate($this, $w, $id);
    $r = $w['roles'];
    $m = $w['emps'][1];
    $x = $w['emps'][2];
    pm_assign($this, $w, $id, [['employee_id' => $m['e']->id, 'project_role_id' => $r['additional_manager']]])->assertCreated();
    // manager without any projects.* permission: can see own project (participation) but nothing else
    lc_call($this, $m['t'], 'GET', "/api/v1/projects/$id")->assertOk()->assertJsonPath('data.abilities.manage_members', false);
    pm_assign($this, $w, $id, [['employee_id' => $x['e']->id, 'project_role_id' => $r['member']]], $m['t'])->assertForbidden();
    lc_call($this, $m['t'], 'PATCH', "/api/v1/projects/$id", ['description' => 'x'])->assertForbidden();
    lc_call($this, $m['t'], 'GET', "/api/v1/projects/$id/history")->assertForbidden();
    // explicit managed codes
    lc_role($w['c'], ['projects.view.managed', 'projects.members.manage.managed', 'projects.managers.manage.managed'], $m['u']);
    pm_assign($this, $w, $id, [['employee_id' => $x['e']->id, 'project_role_id' => $r['member']]], $m['t'])->assertCreated();
    pm_assign($this, $w, $id, [['employee_id' => $x['e']->id, 'project_role_id' => $r['main_project_manager']]], $m['t'])->assertForbidden();
    pm_assign($this, $w, $id, [['employee_id' => $m['e']->id, 'project_role_id' => $r['deputy_manager']]], $m['t'])->assertForbidden();
    // not-managed project: invisible and refused
    $p2 = pm_project($this, $w)['id'];
    pm_activate($this, $w, $p2);
    lc_call($this, $m['t'], 'GET', "/api/v1/projects/$p2")->assertNotFound();
    pm_assign($this, $w, $p2, [['employee_id' => $x['e']->id, 'project_role_id' => $r['member']]], $m['t'])->assertStatus(404);
});

it('shows a participant the team inside their own scope and never exposes rosters, numbers or notes', function () {
    $w = pm_world();
    $id = pm_project($this, $w, ['notes' => 'private note'])['id'];
    pm_activate($this, $w, $id);
    $r = $w['roles'];
    pm_assign($this, $w, $id, [['employee_id' => $w['emps'][1]['e']->id, 'project_role_id' => $r['main_project_manager'], 'notes' => 'asg note'],
        ['employee_id' => $w['emps'][2]['e']->id, 'project_role_id' => $r['member']], ['employee_id' => $w['emps'][3]['e']->id, 'project_role_id' => $r['member']]])->assertCreated();
    $team = lc_call($this, $w['emps'][2]['t'], 'GET', "/api/v1/projects/$id/team")->assertOk()->json('data');
    // Approved default (FINAL V2 F11): a project-wide participant sees the current team of the project, privacy-safe fields only.
    expect(collect($team)->pluck('employee.id')->all())->toEqualCanonicalizing([$w['emps'][1]['e']->id, $w['emps'][2]['e']->id, $w['emps'][3]['e']->id]);
    expect(array_keys($team[0]['employee']))->toEqualCanonicalizing(['id', 'name', 'department', 'job_title']);
    foreach (['GET /api/v1/projects', "GET /api/v1/projects/$id", "GET /api/v1/projects/$id/team", "GET /api/v1/projects/$id/matrix", "GET /api/v1/projects/$id/management"] as $call) {
        [$m, $u] = explode(' ', $call);
        $body = lc_call($this, $w['t'], $m, $u)->assertOk()->getContent();
        expect($body)->not->toContain('employee_number')->not->toContain('asg note')->not->toContain('"employees"');
    }
    expect(lc_call($this, $w['emps'][2]['t'], 'GET', "/api/v1/projects/$id")->getContent())->not->toContain('private note');
    lc_call($this, $w['emps'][2]['t'], 'GET', "/api/v1/projects/$id")->assertJsonPath('data.abilities.edit', false);
});

it('closes with preview, ends assignments, requires a children decision, and reopens selectively', function () {
    $w = pm_world();
    $id = pm_project($this, $w)['id'];
    pm_activate($this, $w, $id);
    $r = $w['roles'];
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/subprojects", ['code' => 'SP1', 'name' => 'Building'])->assertCreated();
    pm_assign($this, $w, $id, [['employee_id' => $w['emps'][1]['e']->id, 'project_role_id' => $r['main_project_manager']], ['employee_id' => $w['emps'][2]['e']->id, 'project_role_id' => $r['member']],
        ['employee_id' => $w['emps'][3]['e']->id, 'project_role_id' => $r['member'], 'starts_on' => now()->addDays(10)->toDateString()]])->assertCreated();
    $pv = lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/preview", ['action' => 'complete'])->assertOk()->json('data');
    expect($pv['ending_assignment_ids'])->toHaveCount(2)->and($pv['cancelling_assignment_ids'])->toHaveCount(1)->and($pv['children_decision_required'])->toBeTrue();
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'complete', 'version' => $pv['version'], 'confirm' => true])->assertUnprocessable();
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'complete', 'version' => $pv['version'], 'confirm' => true, 'children_decision' => 'complete'])->assertOk();
    expect(DB::table('projects')->where('id', $id)->first())->status->toBe('completed')->is_active->toBeFalsy();
    expect(DB::table('project_assignments')->where('project_id', $id)->where('status', 'active')->count())->toBe(0);
    expect(DB::table('project_assignments')->where('project_id', $id)->where('status', 'cancelled')->count())->toBe(1);
    pm_assign($this, $w, $id, [['employee_id' => $w['emps'][4]['e']->id, 'project_role_id' => $r['member']]])->assertStatus(409);
    lc_call($this, $w['t'], 'PATCH', "/api/v1/projects/$id", ['description' => 'x'])->assertStatus(409);
    $rp = lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/preview", ['action' => 'reopen'])->assertOk()->json('data');
    expect($rp['restorable'])->toHaveCount(2);
    $keep = DB::table('project_assignments')->where('project_id', $id)->where('role_class', 'main_manager')->value('id');
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/transitions/confirm", ['action' => 'reopen', 'version' => $rp['version'], 'confirm' => true, 'restore_assignment_ids' => [$keep]])->assertOk();
    expect(DB::table('project_assignments')->where('project_id', $id)->where('status', 'active')->count())->toBe(1);
    expect(DB::table('project_assignments')->where('project_id', $id)->where('source', 'reopen')->value('previous_assignment_id'))->toBe($keep);
    expect(DB::table('project_assignments')->where('project_id', $id)->count())->toBe(4);
});

it('ends project assignments when an employee is terminated and keeps leave references', function () {
    $w = lc_world();
    $c = $w['c'];
    lc_role($c, PM_ALL, $w['hr']);
    $roles = DB::table('project_roles')->where('company_id', $c->id)->pluck('id', 'code');
    $pid = lc_call($this, $w['hrT'], 'POST', '/api/v1/projects', ['name' => 'T', 'code' => 'T1'])->json('data.id');
    pm_activate($this, ['t' => $w['hrT']], $pid);
    lc_call($this, $w['hrT'], 'POST', "/api/v1/projects/$pid/assignments", ['assignments' => [['employee_id' => $w['eNone']->id, 'project_role_id' => $roles['member']]]])->assertCreated();
    lc_call($this, $w['saT'], 'POST', "/api/v1/employees/{$w['eNone']->id}/terminate", lc_body($w['eNone']))->assertOk();
    $row = DB::table('project_assignments')->where('employee_id', $w['eNone']->id)->first();
    expect($row->status)->toBeIn(['ended', 'cancelled'])->and($row->end_cause)->toBe('employee_terminated');
});

it('removes only unused drafts, keeps the code reserved and guards legacy DELETE', function () {
    $w = pm_world();
    $a = pm_project($this, $w, ['code' => 'D1'])['id'];
    $b = pm_project($this, $w, ['code' => 'D2'])['id'];
    pm_activate($this, $w, $b);
    lc_call($this, $w['t'], 'DELETE', "/api/v1/projects/$a")->assertStatus(409)->assertJsonPath('code', 'project_removal_preview_required')->assertJsonPath('preview.deletable', true);
    $pvB = lc_call($this, $w['t'], 'POST', "/api/v1/projects/$b/removal/preview")->assertOk()->json('data');
    lc_call($this, $w['t'], 'DELETE', "/api/v1/projects/$b", ['confirm' => true, 'version' => $pvB['version']])->assertStatus(409)->assertJsonPath('code', 'project_not_deletable');
    lc_call($this, $w['t'], 'DELETE', "/api/v1/projects/$a", ['confirm' => true])->assertUnprocessable();
    lc_call($this, $w['t'], 'DELETE', "/api/v1/projects/$a", ['confirm' => true, 'version' => 'stale'])->assertStatus(409)->assertJsonPath('code', 'preview_stale');
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$a/removal/confirm", ['confirm' => true])->assertUnprocessable();
    $pvA = lc_call($this, $w['t'], 'POST', "/api/v1/projects/$a/removal/preview")->assertOk()->json('data');
    lc_call($this, $w['t'], 'DELETE', "/api/v1/projects/$a", ['confirm' => true, 'version' => $pvA['version']])->assertOk();
    expect(DB::table('projects')->where('id', $a)->value('deleted_at'))->not->toBeNull();
    lc_call($this, $w['t'], 'POST', '/api/v1/projects', ['name' => 'Again', 'code' => 'D1'])->assertUnprocessable();
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$b/assign-employees", ['assignments' => [['employee_id' => $w['emps'][1]['e']->id]]])->assertStatus(409)->assertJsonPath('code', 'effective_dated_assignment_required');
    expect(DB::table('employee_projects')->count())->toBe(0);
    foreach (['PUT', 'PATCH'] as $m) {
        lc_call($this, $w['t'], $m, "/api/v1/projects/$b", ['status' => 'completed'])->assertUnprocessable();
    }
});

it('rolls everything back when the audit record cannot be written', function () {
    $w = pm_world();
    $id = pm_project($this, $w)['id'];
    pm_activate($this, $w, $id);
    $this->app->instance(AuditLogger::class, new class extends AuditLogger
    {
        public function log(string $action, ?Model $auditable = null, ?array $oldValues = null, ?array $newValues = null, ?User $user = null, ?string $reason = null, ?string $visibility = null): ?AuditLog
        {
            return null;
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => pm_assign($this, $w, $id, [['employee_id' => $w['emps'][1]['e']->id, 'project_role_id' => $w['roles']['member']]]))->toThrow(RuntimeException::class);
    expect(DB::table('project_assignments')->count())->toBe(0);
});

it('applies phase templates, one subproject level only, and role class locks', function () {
    $w = pm_world();
    $id = pm_project($this, $w)['id'];
    $tid = lc_call($this, $w['t'], 'POST', '/api/v1/project-phase-templates', ['code' => 'T', 'name' => 'Std', 'items' => [['code' => 'A', 'name' => 'A'], ['code' => 'B', 'name' => 'B']]])->assertCreated()->json('data.id');
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/apply-template", ['template_id' => $tid])->assertCreated()->assertJsonPath('data.phases_created', 2);
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/apply-template", ['template_id' => $tid])->assertUnprocessable();
    lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/subprojects", ['code' => 'S', 'name' => 'S'])->assertCreated();
    expect(lc_call($this, $w['t'], 'POST', "/api/v1/projects/$id/subprojects", ['code' => 'S', 'name' => 'S']))->status()->toBe(422);
    $ph = lc_call($this, $w['t'], 'GET', "/api/v1/projects/$id/structure")->json('data.phases.0.id');
    lc_call($this, $w['t'], 'PATCH', "/api/v1/projects/$id/phases/$ph", ['planned_start' => '2026-05-02', 'planned_end' => '2026-05-01'])->assertUnprocessable();
    pm_activate($this, $w, $id);
    pm_assign($this, $w, $id, [['employee_id' => $w['emps'][1]['e']->id, 'project_role_id' => $w['roles']['member']]])->assertCreated();
    lc_call($this, $w['t'], 'PATCH', '/api/v1/project-roles/'.$w['roles']['member'], ['functional_class' => 'coordinator'])->assertStatus(409);
});

it('gives new tenants the default roles and does not widen HR or custom roles', function () {
    $w = lc_world();
    expect(DB::table('project_roles')->where('company_id', $w['c']->id)->count())->toBe(8);
    expect(PermissionResolver::has($w['hr'], 'projects.view.any'))->toBeFalse();
    lc_call($this, $w['hrT'], 'GET', '/api/v1/projects')->assertOk()->assertJsonPath('data', []);
});

it('reconcile adds the new project codes to the System Super Admin only, never to HR or custom roles', function () {
    $w = lc_world();
    $cid = $w['c']->id;
    $codes = fn (string $key) => DB::table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->where('r.company_id', $cid)->where('r.key', $key)->where('rp.permission', 'like', 'projects.%')->pluck('rp.permission')->all();
    $custom = lc_role($w['c'], ['projects.view.any'], $w['emp']);
    $hrBefore = $codes('hr');
    DB::table('role_permissions')->whereIn('permission', ['projects.history.view.any', 'projects.roles.configure'])->delete();
    $this->artisan('rbac:reconcile-roles --dry-run')->assertSuccessful();
    expect(DB::table('role_permissions')->where('permission', 'projects.roles.configure')->count())->toBe(0);
    $this->artisan('rbac:reconcile-roles')->assertSuccessful();
    $sa = DB::table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->where('r.company_id', $cid)->where('r.key', 'system_super_admin')->where('rp.permission', 'projects.roles.configure')->count();
    expect($sa)->toBe(1)->and($codes('hr'))->toEqual($hrBefore)->and(DB::table('role_permissions')->where('role_id', $custom)->pluck('permission')->all())->toBe(['projects.view.any']);
});
