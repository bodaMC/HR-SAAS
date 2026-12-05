<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

// R02: the diagnostic fixture had an employee whose only history was an imported opening balance with unknown
// rate attribution. A 21 -> 24 correction activated with zero impacted employees while the accounting engine
// itself then refused to reconcile ("opening_entitlement_rate_requires_review"). Activation must be blocked
// atomically, and history with known attribution must still reconcile exactly once.

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $base = config('balance_presets.templates.misrconsult.rules');
    $this->preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $base]);
    $this->correctionPreset = PolicyPreset::factory()->create(['key' => 'misrconsult24', 'template_key' => 'misrconsult',
        'rules' => array_replace($base, ['annual_standard_days' => '24', 'annual_first_year_days' => '24'])]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $this->preset->id, 'effective_from' => '2026-01-01', 'rules' => $base]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
});

function r02_correct($test, int $presetId, bool $confirm)
{
    return lc_call($test, $test->w['hrT'], 'POST', "/api/v1/work-policies/balance/versions/{$test->policy->id}/correct",
        ['preset_id' => $presetId, 'reason' => 'Synthetic approved rate correction', 'confirm' => $confirm, 'retrospective' => true]);
}

test('R02 a correction over opening-only history is blocked atomically with an explicit evidence requirement', function () {
    app(TenantContext::class)->set($this->w['c']);
    $allocation = app(BalanceAccountingService::class)->allocation($this->w['eEmp'], 2026);
    $allocation->update(['allocated_days' => '21']);
    BalanceMovement::create(['company_id' => $this->w['c']->id, 'employee_id' => $this->w['eEmp']->id, 'leave_allocation_id' => $allocation->id,
        'source_key' => 'opening:'.$this->w['eEmp']->id.':2026', 'kind' => 'opening_balance', 'bucket' => 'annual', 'unit' => 'days',
        'amount' => '21.000000000000', 'effective_date' => '2026-01-01', 'covered_from' => '2026-01-01', 'covered_to' => '2026-12-31',
        'metadata' => ['year' => 2026]]);

    // Preview enumerates the opening balance and refuses to promise activation.
    $preview = r02_correct($this, $this->correctionPreset->id, false)->assertOk()->json('data');
    expect($preview['preview'])->toBeTrue()
        ->and($preview['can_activate'])->toBeFalse()
        ->and($preview['impact']['opening_balances'])->toBe(1)
        ->and($preview['reconciliation']['blocked'])->toContain('opening_entitlement_rate_requires_review');

    // Confirmation is refused and nothing is activated or cancelled.
    $r = r02_correct($this, $this->correctionPreset->id, true);
    $r->assertStatus(409);
    expect($r->json('message'))->toContain('opening_entitlement_rate_requires_review');
    app(TenantContext::class)->set($this->w['c']);
    expect($this->policy->fresh()->cancelled_at)->toBeNull()
        ->and(BalancePolicy::where('company_id', $this->w['c']->id)->whereNotNull('previous_policy_id')->exists())->toBeFalse()
        ->and($allocation->fresh()->allocated_days)->toBe('21.000000000000');
});

test('R02 evidenced grant history reconciles exactly once and preserves the original grant', function () {
    app(BalanceAccountingService::class)->grantDue($this->w['eEmp'], '2026-12-31');
    app(TenantContext::class)->set($this->w['c']);
    $grant = BalanceMovement::where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eEmp']->id)
        ->where('kind', 'annual_grant')->sole();
    $originalBytes = [$grant->amount, $grant->covered_from->toDateString(), $grant->covered_to->toDateString(), $grant->metadata];

    $r = r02_correct($this, $this->correctionPreset->id, true)->assertOk()->json('data');
    expect($r['unchanged'])->toBeFalse()
        ->and($r['reconciliation']['blocked'])->toBe([])
        ->and($r['reconciliation']['adjustments'])->toBe(1);

    app(TenantContext::class)->set($this->w['c']);
    expect($this->policy->fresh()->cancelled_at)->not->toBeNull();
    $replacement = BalancePolicy::where('company_id', $this->w['c']->id)->where('previous_policy_id', $this->policy->id)->sole();
    expect($replacement->rules['annual_standard_days'])->toBe('24')
        ->and([$grant->fresh()->amount, $grant->fresh()->covered_from->toDateString(), $grant->fresh()->covered_to->toDateString(), $grant->fresh()->metadata])->toBe($originalBytes);

    $allocation = LeaveAllocation::where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eEmp']->id)->where('year', 2026)->sole();
    expect($allocation->allocated_days)->toBe('24.000000000000');

    // A repeated correction is reported as unchanged and never posts a second adjustment.
    $again = r02_correct($this, $this->correctionPreset->id, true)->assertOk()->json('data');
    expect($again['unchanged'])->toBeTrue();
    app(TenantContext::class)->set($this->w['c']);
    expect(BalanceMovement::where('employee_id', $this->w['eEmp']->id)->where('kind', 'policy_rate_adjustment')->count())->toBe(1)
        ->and($allocation->fresh()->allocated_days)->toBe('24.000000000000');
});
