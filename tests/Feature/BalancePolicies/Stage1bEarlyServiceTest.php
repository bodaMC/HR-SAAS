<?php

use App\Models\BalancePolicy;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\SickLeaveService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2026-07-01', 'termination_date' => null]);
    $this->annual = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $this->setMode = function (string $mode) {
        $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['early_service_mode' => $mode, 'early_service_months' => 3]);
        BalancePolicy::query()->delete();
        $preset = PolicyPreset::factory()->create(['rules' => $rules]);
        BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    };
    $this->codes = function (string $from, string $to) {
        app(TenantContext::class)->set($this->w['c']);
        $p = app(BalanceAccountingService::class)->leavePreview($this->w['eEmp'], $this->annual, $from, $to);

        return [array_column($p['warnings'], 'code'), array_column($p['blocked'], 'code')];
    };
});

test('D10 early service is decided by the leave dates against the window, in warning, strict and disabled modes', function () {
    ($this->setMode)('strict');
    expect(($this->codes)('2026-08-02', '2026-08-02')[1])->toContain('early_service')
        ->and(($this->codes)('2026-09-28', '2026-10-05')[1])->toContain('early_service')
        ->and(($this->codes)('2026-10-04', '2026-10-04')[1])->not->toContain('early_service');
    ($this->setMode)('warning');
    expect(($this->codes)('2026-08-02', '2026-08-02')[0])->toContain('early_service')->and(($this->codes)('2026-10-04', '2026-10-04')[0])->not->toContain('early_service');
    ($this->setMode)('disabled');
    [$w, $b] = ($this->codes)('2026-08-02', '2026-08-02');
    expect($w)->not->toContain('early_service')->and($b)->not->toContain('early_service');
});

test('D11 sick allowance for a July 1 hire is 3.5 days', function () {
    $rules = array_replace(config('balance_presets.templates.misrconsult.rules'), ['sick_grant_timing' => 'on_hire_prorated']);
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    expect(app(SickLeaveService::class)->allowance($this->w['eEmp'], 2026, $policy))->toBe('3.500000000000');
});
