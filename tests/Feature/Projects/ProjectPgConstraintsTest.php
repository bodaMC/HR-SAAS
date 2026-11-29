<?php

use App\Models\Company;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

require_once __DIR__.'/../AccountLifecycle/Support.php';

/** PostgreSQL-only: the database itself refuses what the service already refuses, so a race cannot slip a bad row in. Skipped (not passed) on SQLite. */
function pgc_row(array $o): array
{
    return $o + ['uuid' => (string) Str::uuid(), 'role_class' => 'member', 'scope_type' => 'project', 'starts_on' => '2026-12-01', 'status' => 'active', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()];
}

function pgc_world(): array
{
    $c = Company::factory()->create();
    $e1 = lc_emp($c, ['email' => 'p1@a.test']);
    $e2 = lc_emp($c, ['email' => 'p2@a.test']);
    $pid = DB::table('projects')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $c->id, 'name' => 'P', 'code' => 'P', 'status' => 'active', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $role = fn ($code) => DB::table('project_roles')->where('company_id', $c->id)->where('code', $code)->value('id');

    return [$c, $e1, $e2, $pid, $role];
}

it('refuses a second main manager, a duplicate overlap, bad dates and wrong shapes at the database', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL constraints');
    }
    [$c, $e1, $e2, $pid, $role] = pgc_world();
    $base = ['company_id' => $c->id, 'project_id' => $pid];
    $ins = fn (array $o) => fn () => DB::transaction(fn () => DB::table('project_assignments')->insert(pgc_row($base + $o)));
    $ins(['employee_id' => $e1->id, 'project_role_id' => $role('main_project_manager'), 'role_class' => 'main_manager'])();
    expect($ins(['employee_id' => $e2->id, 'project_role_id' => $role('main_project_manager'), 'role_class' => 'main_manager']))->toThrow(QueryException::class);
    $ins(['employee_id' => $e2->id, 'project_role_id' => $role('member')])();
    expect($ins(['employee_id' => $e2->id, 'project_role_id' => $role('member'), 'starts_on' => '2026-12-10']))->toThrow(QueryException::class);
    expect($ins(['employee_id' => $e1->id, 'project_role_id' => $role('member'), 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-01']))->toThrow(QueryException::class);
    expect($ins(['employee_id' => $e1->id, 'project_role_id' => $role('member'), 'scope_type' => 'phase']))->toThrow(QueryException::class);
    expect($ins(['employee_id' => $e1->id, 'project_role_id' => $role('main_project_manager'), 'role_class' => 'main_manager', 'scope_type' => 'subproject', 'starts_on' => '2027-06-01']))->toThrow(QueryException::class);
    // two acting managers for one scope
    $ins(['employee_id' => $e1->id, 'project_role_id' => $role('acting_manager'), 'role_class' => 'acting_manager'])();
    expect($ins(['employee_id' => $e2->id, 'project_role_id' => $role('acting_manager'), 'role_class' => 'acting_manager']))->toThrow(QueryException::class);
    // a non-overlapping later main manager is allowed
    DB::table('project_assignments')->where('role_class', 'main_manager')->update(['ends_on' => '2026-12-31', 'status' => 'ended']);
    $ins(['employee_id' => $e2->id, 'project_role_id' => $role('main_project_manager'), 'role_class' => 'main_manager', 'starts_on' => '2027-01-01'])();
    expect(DB::table('project_assignments')->where('role_class', 'main_manager')->count())->toBe(2);
});

it('refuses cross-company links at the database', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL constraints');
    }
    [$c, $e1, , $pid, $role] = pgc_world();
    $o = Company::factory()->create();
    $oe = lc_emp($o, ['email' => 'o@a.test']);
    $row = pgc_row(['company_id' => $c->id, 'project_id' => $pid, 'employee_id' => $oe->id, 'project_role_id' => $role('member')]);
    expect(fn () => DB::transaction(fn () => DB::table('project_assignments')->insert($row)))->toThrow(QueryException::class);
});
