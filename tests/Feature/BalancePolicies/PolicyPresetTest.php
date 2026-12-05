<?php

use App\Models\AuditLog;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\Company;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
});

function bp_preset($test, array $extra = []): int
{
    return lc_call($test, $test->w['hrT'], 'POST', '/api/v1/work-policies/balance/presets',
        $extra + ['key' => 'reference', 'name' => 'Reference rules', 'template_key' => 'misrconsult'])->assertCreated()->json('data.id');
}

function bp_apply($test, int $id, array $extra = [])
{
    return lc_call($test, $test->w['hrT'], 'POST', "/api/v1/work-policies/balance/presets/$id/apply",
        $extra + ['effective_from' => now()->toDateString(), 'reason' => 'Synthetic reviewed cutover', 'confirm' => true]);
}

test('P01 reference catalogue exposes every confirmed default and explicitly unresolved decisions without granting employees policy access', function () {
    lc_call($this, $this->w['empT'], 'GET', '/api/v1/work-policies/balance')->assertForbidden();
    $r = lc_call($this, $this->w['hrT'], 'GET', '/api/v1/work-policies/balance')->assertOk();
    $r->assertJsonPath('templates.misrconsult.rules.annual_first_year_days', '15')
        ->assertJsonPath('templates.misrconsult.rules.regular_minutes', 120)
        ->assertJsonPath('templates.misrconsult.rules.ramadan_mode', 'strict')
        ->assertJsonPath('templates.misrconsult.rules.insufficient_annual_mode', 'warning')
        // R01: the reference template now carries the owner-approved rules (D11/D13/D14/D15) instead of leaving them null.
        ->assertJsonPath('templates.misrconsult.rules.sick_grant_timing', 'annual_prorated')
        ->assertJsonPath('templates.misrconsult.rules.sick_settlement_order', 'before_carryover')
        ->assertJsonPath('templates.misrconsult.rules.special_day_basis', 'working')
        ->assertJsonPath('templates.misrconsult.rules.mixed_component_rule', 'per_source_minimum')
        ->assertJsonPath('templates.misrconsult.rules.overtime_minutes_basis', 'approved_unpaid_raw_minutes')
        ->assertJsonPath('templates.general.rules.annual_first_year_days', '0');
});

test('P01 preset application previews first and retries create no duplicate policy or balance', function () {
    $id = bp_preset($this);
    bp_apply($this, $id, ['confirm' => false])->assertOk()->assertJsonPath('data.preview', true);
    expect(BalancePolicy::withoutGlobalScopes()->count())->toBe(0);
    $first = bp_apply($this, $id)->assertOk()->json('data.policy.id');
    bp_apply($this, $id)->assertOk()->assertJsonPath('data.unchanged', true)->assertJsonPath('data.policy.id', $first);
    expect(BalancePolicy::withoutGlobalScopes()->count())->toBe(1)
        ->and(AuditLog::withoutGlobalScopes()->where('action', 'balance_policy.applied')->count())->toBe(1)
        ->and(LeaveAllocation::withoutGlobalScopes()->count())->toBe(0);
});

test('owner UAT persists saved preset choices and applies a reviewed retrospective correction without rewriting grants', function () {
    $id = bp_preset($this, ['rules' => ['qualification_date_basis' => null, 'early_service_date_basis' => null]]);
    $effective = now()->startOfYear()->toDateString();
    $policy = bp_apply($this, $id, ['effective_from' => $effective, 'retrospective' => true])->assertOk()->json('data.policy.id');
    app(TenantContext::class)->set($this->w['c']);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual leave']);
    $employee = $this->w['eEmp'];
    $employee->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    app(BalanceAccountingService::class)->grantDue($employee, now()->toDateString());
    $grant = BalanceMovement::where('kind', 'annual_grant')->firstOrFail();
    $amount = $grant->amount;

    $presetUrl = "/api/v1/work-policies/balance/presets/$id";
    lc_call($this, $this->w['hrT'], 'PUT', $presetUrl, ['rules' => ['annual_carry_expiry_months' => 0]])
        ->assertUnprocessable()->assertJsonValidationErrors('rules.annual_carry_expiry_months');
    lc_call($this, $this->w['hrT'], 'PUT', $presetUrl, ['rules' => ['qualification_date_basis' => 'explicit_qualification_date',
        'early_service_date_basis' => 'requested_date', 'notify_admin_awards' => true]])->assertOk();
    $catalog = lc_call($this, $this->w['hrT'], 'GET', '/api/v1/work-policies/balance')->assertOk();
    $saved = collect($catalog->json('presets'))->firstWhere('id', $id)['rules'];
    expect($saved['qualification_date_basis'])->toBe('explicit_qualification_date')
        ->and($saved['early_service_date_basis'])->toBe('requested_date')->and($saved['notify_admin_awards'])->toBeTrue();

    $body = ['preset_id' => $id, 'retrospective' => true, 'reason' => 'Reviewed change to documented defaults'];
    $correct = "/api/v1/work-policies/balance/versions/$policy/correct";
    lc_call($this, $this->w['hrT'], 'POST', $correct, $body)->assertOk()->assertJsonPath('data.can_activate', true);
    lc_call($this, $this->w['hrT'], 'POST', $correct, $body + ['confirm' => true])->assertOk()
        ->assertJsonPath('data.policy.rules.notify_admin_awards', true);
    expect(BalancePolicy::withoutGlobalScopes()->whereNull('cancelled_at')->count())->toBe(1)
        ->and($grant->fresh()->balance_policy_id)->toBe($policy)->and($grant->fresh()->amount)->toBe($amount);
});

test('owner UAT distinguishes unlinked personal balances from employee lookup authorization', function () {
    lc_call($this, $this->w['saT'], 'GET', '/api/v1/balances')->assertOk()->assertJsonPath('year', (int) now()->year);
    $this->w['eSa']->forceFill(['user_id' => null])->save();
    lc_call($this, $this->w['saT'], 'GET', '/api/v1/balances')->assertOk()->assertJsonPath('no_employee', true)->assertJsonMissingPath('year');
    lc_call($this, $this->w['saT'], 'GET', '/api/v1/balances?employee_id='.$this->w['eEmp']->id)->assertOk();
    lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances?employee_id='.$this->w['eHr']->id)->assertForbidden();
});

test('P01 reviewed initialization is tenant explicit preview rolls back all writes and confirm retries once', function () {
    $args = ['company' => $this->w['c']->id, 'actor' => $this->w['hr']->id, '--from' => now()->toDateString(), '--reason' => 'Reviewed synthetic initialization'];
    $this->artisan('balances:initialize', $args)->assertSuccessful();
    expect(PolicyPreset::withoutGlobalScopes()->count())->toBe(0)->and(BalancePolicy::withoutGlobalScopes()->count())->toBe(0);
    $this->artisan('balances:initialize', $args + ['--confirm' => true])->assertSuccessful();
    $this->artisan('balances:initialize', $args + ['--confirm' => true])->assertSuccessful();
    expect(PolicyPreset::withoutGlobalScopes()->count())->toBe(1)->and(BalancePolicy::withoutGlobalScopes()->count())->toBe(1);
    $this->artisan('balances:initialize', array_replace($args, ['actor' => $this->w['emp']->id]))->assertFailed();
});

test('P01 upgrades add missing defaults and preserve conflicts and historical snapshots', function () {
    $id = bp_preset($this, ['rules' => ['annual_standard_days' => '24']]);
    $policy = bp_apply($this, $id)->assertOk()->json('data.policy.id');
    config(['balance_presets.version' => 2, 'balance_presets.templates.misrconsult.rules.annual_first_year_days' => '14',
        'balance_presets.templates.misrconsult.rules.annual_standard_days' => '25']);
    $url = "/api/v1/work-policies/balance/presets/$id/upgrade";
    lc_call($this, $this->w['hrT'], 'POST', $url)->assertOk()->assertJsonPath('data.changes.annual_first_year_days.after', '14')
        ->assertJsonPath('data.preserved_conflicts.0', 'annual_standard_days');
    expect(PolicyPreset::withoutGlobalScopes()->findOrFail($id)->rules['annual_first_year_days'])->toBe('15');
    lc_call($this, $this->w['hrT'], 'POST', $url, ['confirm' => true])->assertOk();
    lc_call($this, $this->w['hrT'], 'POST', $url, ['confirm' => true])->assertOk();
    $preset = PolicyPreset::withoutGlobalScopes()->findOrFail($id);
    expect($preset->rules['annual_first_year_days'])->toBe('14')->and($preset->rules['annual_standard_days'])->toBe('24')
        ->and(BalancePolicy::withoutGlobalScopes()->findOrFail($policy)->rules['annual_first_year_days'])->toBe('15')
        ->and(PolicyPreset::withoutGlobalScopes()->count())->toBe(1);
});

test('P01 tenant copies can be customized or disabled without changing templates or another tenant', function () {
    $id = bp_preset($this);
    $copy = bp_preset($this, ['key' => 'custom', 'duplicate_id' => $id, 'rules' => ['casual_cap_days' => '9']]);
    lc_call($this, $this->w['hrT'], 'PUT', "/api/v1/work-policies/balance/presets/$copy", ['is_active' => false])->assertOk();
    bp_apply($this, $copy)->assertConflict();
    expect(PolicyPreset::withoutGlobalScopes()->findOrFail($id)->rules['casual_cap_days'])->toBe('7')
        ->and(config('balance_presets.templates.misrconsult.rules.casual_cap_days'))->toBe('7');
    [, $foreign] = lc_user(Company::factory()->create(), 'sysadmin');
    lc_call($this, $foreign, 'PUT', "/api/v1/work-policies/balance/presets/$id", ['name' => 'Foreign edit'])->assertNotFound();
    lc_call($this, $foreign, 'GET', '/api/v1/work-policies/balance')->assertOk()->assertJsonCount(0, 'presets');
});

test('D31 policy versions resolve historically and cancellation restores only the version they trimmed', function () {
    $id = bp_preset($this);
    $today = now()->toDateString();
    $future = now()->addMonth()->toDateString();
    $first = bp_apply($this, $id)->assertOk()->json('data.policy.id');
    lc_call($this, $this->w['hrT'], 'PUT', "/api/v1/work-policies/balance/presets/$id", ['rules' => ['annual_standard_days' => '28']])->assertOk();
    $second = bp_apply($this, $id, ['effective_from' => $future])->assertOk()->json('data.policy.id');
    $svc = app(BalancePolicyService::class);
    expect($svc->resolve($this->w['c']->id, $today)->rules['annual_standard_days'])->toBe('21')
        ->and($svc->resolve($this->w['c']->id, $future)->rules['annual_standard_days'])->toBe('28');
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/work-policies/balance/versions/$first/cancel", ['reason' => 'Cannot erase an effective version'])->assertConflict();
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/work-policies/balance/versions/$second/cancel", ['reason' => 'Withdraw planned change'])->assertOk();
    expect($svc->resolve($this->w['c']->id, $future)->id)->toBe($first);
});

test('D31 retrospective configuration requires explicit correction authority and preview does not rewrite requests', function () {
    $id = bp_preset($this);
    bp_apply($this, $id, ['effective_from' => now()->subMonth()->toDateString(), 'confirm' => false])->assertForbidden();
    bp_apply($this, $id, ['effective_from' => now()->subMonth()->toDateString(), 'confirm' => false, 'retrospective' => true])->assertOk()->assertJsonPath('data.preview', true);
    expect(BalancePolicy::withoutGlobalScopes()->count())->toBe(0);
});

test('D31 correction creates a replacement snapshot and ending the version never enables legacy grants after cutover', function () {
    $id = bp_preset($this);
    $old = bp_apply($this, $id)->assertOk()->json('data.policy.id');
    lc_call($this, $this->w['hrT'], 'PUT', "/api/v1/work-policies/balance/presets/$id", ['rules' => ['annual_standard_days' => '24']])->assertOk();
    $url = "/api/v1/work-policies/balance/versions/$old/correct";
    $body = ['preset_id' => $id, 'reason' => 'Reviewed correction preserving original snapshots'];
    lc_call($this, $this->w['hrT'], 'POST', $url, $body)->assertOk()->assertJsonPath('data.preview', true);
    expect(BalancePolicy::withoutGlobalScopes()->findOrFail($old)->cancelled_at)->toBeNull();
    $new = lc_call($this, $this->w['hrT'], 'POST', $url, $body + ['confirm' => true])->assertOk()->json('data.policy.id');
    lc_call($this, $this->w['hrT'], 'POST', $url, $body + ['confirm' => true])->assertOk()->assertJsonPath('data.policy.id', $new);
    expect(BalancePolicy::withoutGlobalScopes()->findOrFail($old)->rules['annual_standard_days'])->toBe('21')->and(app(BalancePolicyService::class)->resolve($this->w['c']->id, now()->toDateString())->rules['annual_standard_days'])->toBe('24');
    $end = now()->addDays(2)->toDateString();
    $url = "/api/v1/work-policies/balance/versions/$new/end";
    lc_call($this, $this->w['hrT'], 'POST', $url, ['effective_to' => $end, 'reason' => 'End the current configuration safely', 'confirm' => false])->assertOk()->assertJsonPath('data.coverage_gap', true);
    lc_call($this, $this->w['hrT'], 'POST', $url, ['effective_to' => $end, 'reason' => 'End the current configuration safely', 'confirm' => true])->assertConflict();
    lc_call($this, $this->w['hrT'], 'POST', $url, ['effective_to' => $end, 'reason' => 'End the current configuration safely', 'confirm' => true, 'acknowledge_coverage_gap' => true])->assertOk();
    $after = now()->addDays(3)->toDateString();
    expect(app(BalancePolicyService::class)->resolve($this->w['c']->id, $after))->toBeNull()->and(app(BalancePolicyService::class)->requiresPolicy($this->w['c']->id, $after))->toBeTrue();
    $employee = $this->w['eEmp'];
    $employee->update(['hire_date' => '2020-01-01']);
    expect(fn () => app(BalanceAccountingService::class)->grantDue($employee, $after))->toThrow(HttpException::class);
});

test('P01 preset inputs reject unknown rules invalid modes negative grants and inverted authoritative windows', function (array $rules) {
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/work-policies/balance/presets',
        ['key' => 'invalid', 'name' => 'Invalid rules', 'template_key' => 'misrconsult', 'rules' => $rules])->assertUnprocessable();
    expect(PolicyPreset::withoutGlobalScopes()->count())->toBe(0);
})->with([
    [['tenant_id_override' => 99]], [['annual_first_year_days' => -1]], [['ramadan_mode' => 'skip_approval']],
    [['ramadan_windows' => [['from' => '2026-03-20', 'to' => '2026-02-18']]]], [['special_grants' => ['marriage' => 1000]]],
    [['annual_carry_expiry_months' => 6]], [['compensatory_expiry_months' => 3]],
]);

test('D18 D31 HR can establish a bounded reviewed historical period without replacing its current successor', function () {
    $id = bp_preset($this);
    $current = bp_apply($this, $id)->assertOk()->json('data.policy.id');
    $from = now()->subMonths(2)->toDateString();
    $to = now()->subDay()->toDateString();
    bp_apply($this, $id, ['effective_from' => $from, 'retrospective' => true])->assertUnprocessable();
    $old = bp_apply($this, $id, ['effective_from' => $from, 'effective_to' => $to, 'retrospective' => true])->assertOk()->json('data.policy.id');
    expect(app(BalancePolicyService::class)->resolve($this->w['c']->id, $to)->id)->toBe($old)->and(app(BalancePolicyService::class)->resolve($this->w['c']->id, now()->toDateString())->id)->toBe($current)
        ->and(BalancePolicy::withoutGlobalScopes()->findOrFail($current)->effective_to)->toBeNull();
});
