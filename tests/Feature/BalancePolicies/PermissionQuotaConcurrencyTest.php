<?php

use App\Models\BalancePolicy;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\PolicyPreset;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(DatabaseTruncation::class);

test('D11 D16 independent PostgreSQL submissions cannot cross the pending quota lock', function () {
    $w = lc_world();
    app(TenantContext::class)->set($w['c']);
    $w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['ramadan_windows' => [['from' => '2026-02-15', 'to' => '2026-03-15']]]);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'QA shift', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $w['hr']->id]);
    $body = ['type' => 'normal', 'date' => '2026-02-10', 'start_time' => '09:00', 'end_time' => '11:00', 'duration_hours' => 2, 'duration_minutes' => 120];
    $primary = DB::getDefaultConnection();
    config(['database.connections.quota_competing' => config("database.connections.$primary")]);
    $competing = DB::connection('quota_competing');
    expect($competing->selectOne('select current_database() db')->db)->toBe(DB::connection()->getDatabaseName());
    $competing->statement("set lock_timeout='250ms'");
    $this->withoutExceptionHandling();
    try {
        DB::transaction(function () use ($w, $body, $primary) {
            lc_call($this, $w['empT'], 'POST', '/api/v1/permission-requests', $body)->assertCreated();
            DB::setDefaultConnection('quota_competing');
            try {
                lc_call($this, $w['empT'], 'POST', '/api/v1/permission-requests', array_replace($body, ['date' => '2026-03-17']));
                $this->fail('Competing reservation crossed the serialization lock.');
            } catch (QueryException $e) {
                expect($e->getCode())->toBe('55P03');
            } finally {
                DB::setDefaultConnection($primary);
            }
        });
    } finally {
        $this->withExceptionHandling();
        DB::setDefaultConnection($primary);
        DB::disconnect('quota_competing');
    }
    lc_call($this, $w['empT'], 'POST', '/api/v1/permission-requests', array_replace($body, ['date' => '2026-03-17']))->assertUnprocessable();
    expect(PermissionRequest::withoutGlobalScopes()->count())->toBe(1)->and(PermissionMonthlyBalance::withoutGlobalScopes()->sole()->normal_pending_hours)->toBe('2.000000000000');
});
