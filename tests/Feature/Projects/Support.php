<?php

/** Shared synthetic-data helpers for the Phase 3.5 finding tests. */

use App\Models\Company;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../AccountLifecycle/Support.php';

const PV_ALL = ['projects.view.any', 'projects.history.view.any', 'projects.create', 'projects.edit.any', 'projects.status.any', 'projects.archive', 'projects.delete',
    'projects.managers.manage.any', 'projects.members.manage.any', 'projects.structure.manage.any', 'projects.roles.configure', 'projects.templates.configure'];

function pv_world(array $perms = PV_ALL, int $n = 6): array
{
    $c = Company::factory()->create();
    [$admin, $t] = lc_user($c, 'employee', ['email' => 'pv-admin@a.test']);
    lc_role($c, $perms, $admin);
    $adminEmp = lc_emp($c, ['user_id' => $admin->id, 'email' => 'pv-admin-w@a.test']);
    $emps = [];
    foreach (range(1, $n) as $i) {
        [$u, $tok] = lc_user($c, 'employee', ['email' => "pv$i@a.test"]);
        $emps[$i] = ['e' => lc_emp($c, ['user_id' => $u->id, 'email' => "pvw$i@a.test"]), 'u' => $u, 't' => $tok];
    }
    $roles = DB::table('project_roles')->where('company_id', $c->id)->pluck('id', 'code')->all();

    return compact('c', 'admin', 't', 'adminEmp', 'emps', 'roles');
}

function pv_call($test, $token, string $method, string $uri, array $data = [])
{
    return lc_call($test, $token, $method, "/api/v1$uri", $data);
}

function pv_project($test, array $w, string $code = 'V1', bool $activate = true): int
{
    $id = pv_call($test, $w['t'], 'POST', '/projects', ['name' => 'Synthetic '.$code, 'code' => $code])->assertCreated()->json('data.id');
    if ($activate) {
        pv_move($test, $w['t'], $id, 'activate');
    }

    return $id;
}

function pv_move($test, string $token, int $id, string $action, array $extra = [], int $expect = 200): array
{
    $pv = pv_call($test, $token, 'POST', "/projects/$id/transitions/preview", ['action' => $action])->assertOk()->json('data');
    pv_call($test, $token, 'POST', "/projects/$id/transitions/confirm", ['action' => $action, 'version' => $pv['version'], 'confirm' => true] + $extra)->assertStatus($expect);

    return $pv;
}

function pv_asg($test, array $w, int $id, int $emp, string $role, array $extra = [], ?string $token = null)
{
    return pv_call($test, $token ?? $w['t'], 'POST', "/projects/$id/assignments", ['assignments' => [['employee_id' => $emp, 'project_role_id' => $w['roles'][$role]] + $extra]]);
}

function pv_first($test, array $w, int $id, int $emp, string $role, array $extra = []): int
{
    // Phases are discontinued for new assignments (the API refuses them), so a scenario that needs a phase-scoped row inserts it directly like legacy data.
    if (($extra['scope_type'] ?? null) === 'phase') {
        return p3_raw_asg($w, $id, $emp, $role, $role, ['scope_type' => 'phase', 'phase_id' => $extra['phase_id']], $extra['starts_on'] ?? null, $extra['ends_on'] ?? null);
    }

    return pv_asg($test, $w, $id, $emp, $role, $extra)->assertCreated()->json('data.created.0');
}

function pv_scope($test, string $token, int $id, string $kind, int $scope, string $action, array $extra = [], int $expect = 200): array
{
    $pv = pv_call($test, $token, 'POST', "/projects/$id/scopes/$kind/$scope/transitions/preview", ['action' => $action])->assertOk()->json('data');
    pv_call($test, $token, 'POST', "/projects/$id/scopes/$kind/$scope/transitions/confirm", ['action' => $action, 'version' => $pv['version'], 'confirm' => true] + $extra)->assertStatus($expect);

    return $pv;
}

function p3_raw_asg(array $w, int $id, int $emp, string $roleCode, string $class, array $scope = ['scope_type' => 'project'], ?string $from = null, ?string $to = null): int
{
    return DB::table('project_assignments')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'project_id' => $id, 'employee_id' => $emp, 'project_role_id' => $w['roles'][$roleCode],
        'role_class' => $class, 'starts_on' => $from ?? now()->subDays(3)->toDateString(), 'ends_on' => $to, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()] + $scope);
}

function p3_tree($test, array $w, string $code): array
{
    $id = pv_project($test, $w, $code);
    $s1 = pv_call($test, $w['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S1', 'name' => 'One'])->assertCreated()->json('data.id');
    $s2 = pv_call($test, $w['t'], 'POST', "/projects/$id/subprojects", ['code' => 'S2', 'name' => 'Two'])->assertCreated()->json('data.id');
    $p1 = pv_call($test, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'P1', 'name' => 'P in one', 'subproject_id' => $s1])->assertCreated()->json('data.id');
    $p2 = pv_call($test, $w['t'], 'POST', "/projects/$id/phases", ['code' => 'P2', 'name' => 'P in two', 'subproject_id' => $s2])->assertCreated()->json('data.id');

    return compact('id', 's1', 's2', 'p1', 'p2');
}
