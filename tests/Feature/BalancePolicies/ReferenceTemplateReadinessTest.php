<?php

use App\Models\BalancePolicy;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceCutoverService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->cutovers = app(BalanceCutoverService::class);
});

test('R01 the reference template carries every owner-approved rule instead of leaving it unresolved', function () {
    $r = lc_call($this, $this->w['hrT'], 'GET', '/api/v1/work-policies/balance')->assertOk();
    $tpl = $r->json('templates.misrconsult');
    // D11 sick, D13 special working days, D14 mixed minimum, D15 final service: decided by the owner, so the template must carry them.
    expect($tpl['rules']['sick_grant_timing'])->toBe('annual_prorated')
        ->and($tpl['rules']['sick_settlement_order'])->toBe('before_carryover')
        ->and($tpl['rules']['special_day_basis'])->toBe('working')
        ->and($tpl['rules']['mixed_component_rule'])->toBe('per_source_minimum')
        ->and($tpl['rules']['overtime_minutes_basis'])->toBe('approved_unpaid_raw_minutes')
        ->and($tpl['rules']['other_permission_min_minutes'])->toBe(30)
        ->and($tpl['rules']['regular_durations'])->toBe([60, 120]);
    expect(array_keys($r->json('open_decisions')))->toBe(['notify_admin_awards'])
        ->and($r->json('version'))->toBeGreaterThanOrEqual(2)
        ->and($tpl['version'])->toBe($r->json('version'));
});

test('R01 cutover activation names approved rules the effective policy still leaves unset and refuses to activate', function () {
    $full = config('balance_presets.templates.misrconsult.rules');
    $partial = array_replace($full, ['sick_grant_timing' => null, 'special_day_basis' => null, 'mixed_component_rule' => null]);
    $preset = PolicyPreset::factory()->create(['rules' => $partial]);
    $policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $partial]);

    $preview = $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision']);
    expect($preview['preview'])->toBeTrue()
        ->and($preview['missing_approved_rules'])->toEqualCanonicalizing(['sick_grant_timing', 'special_day_basis', 'mixed_component_rule']);

    $thrown = null;
    try {
        $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision', 'confirm' => true]);
    } catch (HttpException $e) {
        $thrown = $e;
    }
    expect($thrown)->not->toBeNull()->and($thrown->getStatusCode())->toBe(422)
        ->and($thrown->getMessage())->toContain('sick_grant_timing')->toContain('mixed_component_rule');
    expect(DB::table('balance_cutovers')->count())->toBe(0);

    // Reviewing the preset and upgrading the policy clears the gate: activation then proceeds normally.
    $policy->update(['rules' => $full]);
    app(TenantContext::class)->set($this->w['c']);
    $ok = $this->cutovers->activate($this->w['hr'], ['cutover_date' => '2026-01-01', 'reason' => 'Reviewed synthetic cutover decision', 'confirm' => true]);
    expect($ok['missing_approved_rules'])->toBe([])->and($ok['activated'])->toBeTrue();
});
