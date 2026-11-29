<?php

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

require_once __DIR__.'/../AccountLifecycle/Support.php';

function bf_seed(): array
{
    $c = Company::factory()->create();
    $e = lc_emp($c, ['email' => 'bf@a.test']);
    $mk = fn ($code, $active) => DB::table('projects')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $c->id, 'name' => $code, 'code' => $code, 'is_active' => $active, 'project_engineer_id' => $active ? $e->id : null, 'created_at' => now(), 'updated_at' => now()]);
    $a = $mk('L1', true);
    $i = $mk('L2', false);
    DB::table('employee_projects')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'project_id' => $a, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return compact('c', 'e', 'a', 'i');
}

it('dry-runs by default and changes nothing', function () {
    $s = bf_seed();
    $this->artisan('projects:backfill-legacy')->assertSuccessful();
    expect(DB::table('projects')->whereNotNull('status')->count())->toBe(0)->and(DB::table('project_assignments')->count())->toBe(0);
});

it('refuses to apply without an explicit cutover date and inactive mapping', function () {
    bf_seed();
    $this->artisan('projects:backfill-legacy --apply')->assertFailed();
    $this->artisan('projects:backfill-legacy --apply --cutover=2026-12-01')->assertFailed();
    expect(DB::table('projects')->whereNotNull('status')->count())->toBe(0);
});

it('applies with explicit input, invents no dates, keeps legacy links and is idempotent', function () {
    $s = bf_seed();
    $this->artisan('projects:backfill-legacy --apply --cutover=2026-12-01 --inactive-status=archived')->assertSuccessful();
    expect(DB::table('projects')->where('id', $s['a'])->first())->status->toBe('active')->is_active->toBeTruthy()->project_engineer_id->toBe($s['e']->id)->actual_end_date->toBeNull();
    expect(DB::table('projects')->where('id', $s['i'])->first())->status->toBe('archived')->is_active->toBeFalsy();
    $row = DB::table('project_assignments')->first();
    expect($row->starts_on)->toBe('2026-12-01')->and($row->source)->toBe('legacy')->and(DB::table('employee_projects')->count())->toBe(1);
    $this->artisan('projects:backfill-legacy --apply --cutover=2026-12-01 --inactive-status=archived')->assertSuccessful();
    expect(DB::table('project_assignments')->count())->toBe(1);
});
