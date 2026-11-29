<?php

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

require_once __DIR__.'/../AccountLifecycle/Support.php';

it('keeps project edits separate from staffing, status, engineer selection and removal', function () {
    $company = Company::factory()->create();
    [$user, $token] = lc_user($company);
    lc_role($company, ['projects.create', 'projects.edit.any', 'projects.delete'], $user);
    $base = '/api/v1/projects';
    $project = lc_call($this, $token, 'POST', $base, [
        'name' => 'Synthetic', 'code' => 'S1', 'start_date' => '2026-10-01', 'end_date' => '2026-11-01',
    ])->assertCreated()->json('data');
    $uri = $base.'/'.$project['id'];
    lc_call($this, $token, 'PATCH', $uri, ['code' => 'S2'])->assertUnprocessable();
    lc_call($this, $token, 'PATCH', $uri, ['start_date' => '2026-12-01'])->assertUnprocessable();
    lc_call($this, $token, 'PATCH', $uri, ['is_active' => false])->assertUnprocessable();
    lc_call($this, $token, 'PATCH', $uri, ['description' => 'Updated'])->assertOk()->assertJsonPath('data.description', 'Updated');
    lc_call($this, $token, 'POST', "$uri/assign-employees")->assertForbidden();
    lc_call($this, $token, 'DELETE', $uri)->assertConflict();
    expect(DB::table('projects')->where('id', $project['id'])->first())
        ->project_engineer_id->toBeNull()->deleted_at->toBeNull();
});

it('denies every legacy project endpoint to an owner without explicit project permissions', function () {
    $company = Company::factory()->create();
    [, $token] = lc_user($company, 'owner');
    $id = DB::table('projects')->insertGetId([
        'uuid' => (string) Str::uuid(), 'company_id' => $company->id, 'name' => 'Synthetic', 'code' => 'S1',
    ]);
    $base = '/api/v1/projects';
    foreach ([['GET', $base], ['POST', $base], ['GET', "$base/$id"], ['PATCH', "$base/$id"],
        ['PUT', "$base/$id"], ['DELETE', "$base/$id"], ['POST', "$base/$id/assign-employees"]] as [$method, $uri]) {
        lc_call($this, $token, $method, $uri)->assertForbidden();
    }
});

it('limits explicit tenant project reads to the actor company and omits the employee roster', function () {
    $company = Company::factory()->create();
    [$user, $token] = lc_user($company);
    lc_role($company, ['projects.view.any'], $user);
    foreach ([$company, Company::factory()->create()] as $tenant) {
        $id = DB::table('projects')->insertGetId([
            'uuid' => (string) Str::uuid(), 'company_id' => $tenant->id, 'name' => 'Synthetic', 'code' => 'S1',
        ]);
    }
    lc_call($this, $token, 'GET', '/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonMissingPath('data.0.employees');
    lc_call($this, $token, 'GET', "/api/v1/projects/$id")->assertNotFound();
});
