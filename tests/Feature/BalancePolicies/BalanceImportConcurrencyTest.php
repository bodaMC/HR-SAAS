<?php

use App\Models\BalanceImportBatch;
use App\Models\BalanceImportRow;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceImportService;
use App\Services\Leave\WorkedTimeCreditService;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(DatabaseTruncation::class);

test('D17 D26 independent PostgreSQL imports and worked-time disposition retries cannot double credit', function () {
    $w = lc_world();
    app(TenantContext::class)->set($w['c']);
    $w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['overtime_minutes_basis' => 'approved_unpaid_raw_minutes']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $import = ['adapter' => 'normalized_opening_v1', 'as_of' => '2026-12-02', 'year' => 2026, 'covered_from' => '2026-01-01', 'covered_to' => '2026-12-31', 'mode' => 'opening', 'current_values_confirmed' => true, 'reason' => 'Synthetic concurrent import source review',
        'rows' => [['source_name' => 'Synthetic Concurrent Person', 'amounts' => ['annual_available' => '3', 'annual_used' => '0', 'annual_pending' => '0']]]];
    $worked = ['target' => 'compensatory', 'worked_minutes' => 240, 'source_reference' => 'SYNTHETIC-CONCURRENT-WORK', 'confirmed_unpaid' => true, 'evidence' => 'Verified unique unpaid worked-time source', 'effective_date' => '2026-12-02', 'reason' => 'Choose source disposition once', 'confirm' => true];
    $primary = DB::getDefaultConnection();
    config(['database.connections.balance_competing' => config("database.connections.$primary")]);
    $other = DB::connection('balance_competing');
    expect($other->selectOne('select current_database() db')->db)->toBe(DB::connection()->getDatabaseName());
    $other->statement("set lock_timeout='250ms'");
    foreach (['import', 'work'] as $kind) {
        try {
            DB::transaction(function () use ($w, $import, $worked, $primary, $kind) {
                if ($kind === 'import') {
                    app(BalanceImportService::class)->stage($w['hr'], $import);
                } else {
                    app(WorkedTimeCreditService::class)->credit($w['eEmp'], $w['hr'], $worked);
                }
                DB::setDefaultConnection('balance_competing');
                try {
                    if ($kind === 'import') {
                        app(BalanceImportService::class)->stage($w['hr'], $import);
                    } else {
                        app(WorkedTimeCreditService::class)->credit($w['eEmp'], $w['hr'], array_replace($worked, ['target' => 'overtime']));
                    }
                    $this->fail('Competing source crossed the serialization lock.');
                } catch (QueryException $e) {
                    expect($e->getCode())->toBe('55P03');
                } finally {
                    DB::setDefaultConnection($primary);
                }
            });
        } finally {
            DB::setDefaultConnection($primary);
        }
    }
    DB::disconnect('balance_competing');
    app(BalanceImportService::class)->stage($w['hr'], $import);
    app(WorkedTimeCreditService::class)->credit($w['eEmp'], $w['hr'], $worked);
    expect(BalanceImportBatch::count())->toBe(1)->and(BalanceImportRow::count())->toBe(1)->and(BalanceMovement::where('kind', 'worked_time_credit')->count())->toBe(1)->and(CompensatoryBalance::sole()->total_earned_hours)->toBe('4.000000000000');
    expect(fn () => app(WorkedTimeCreditService::class)->credit($w['eEmp'], $w['hr'], array_replace($worked, ['target' => 'overtime'])))->toThrow(HttpException::class);
});
