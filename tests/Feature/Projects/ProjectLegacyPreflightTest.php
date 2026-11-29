<?php

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('accepts an empty legacy project baseline', function () {
    $this->artisan('projects:legacy-preflight')->assertSuccessful();
});

it('reports an inactive project without changing its legacy data', function () {
    $id = DB::table('projects')->insertGetId([
        'company_id' => Company::factory()->create()->id,
        'uuid' => (string) Str::uuid(),
        'name' => 'Synthetic project',
        'code' => 'TEST',
        'is_active' => false,
    ]);
    $before = DB::table('projects')->find($id);
    expect($before->status)->toBeNull()
        ->and($before->actual_end_date)->toBeNull();

    $this->artisan('projects:legacy-preflight')
        ->expectsOutputToContain('"inactive_unarchived_projects":1')
        ->assertFailed();

    expect(DB::table('projects')->find($id))->toEqual($before);
});
