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

// R04: the diagnostic fixture had two consecutive same-rate policy versions (January-June and July-December)
// and no earlier grant. Processing in December posted only 10.5 because only the version in force on the
// as-of date was enumerated. A missed run must recover every due span, once.

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $this->preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => config('balance_presets.templates.misrconsult.rules')]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $this->acc = app(BalanceAccountingService::class);
    $this->allocation = fn () => LeaveAllocation::where('company_id', $this->w['c']->id)
        ->where('employee_id', $this->w['eEmp']->id)->where('year', 2026)->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))->sole()->fresh();
    $this->grants = fn () => BalanceMovement::where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eEmp']->id)
        ->where('kind', 'annual_grant')->orderBy('covered_from')->get();
});

function r04_policy(array $w, PolicyPreset $preset, string $from, ?string $to, array $ruleOverrides = []): BalancePolicy
{
    app(TenantContext::class)->set($w['c']);

    return BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => $from, 'effective_to' => $to,
        'rules' => array_replace($preset->rules, $ruleOverrides)]);
}

test('R04 two same-rate versions with a missed run grant the full 21 days exactly once', function () {
    r04_policy($this->w, $this->preset, '2026-01-01', '2026-06-30');
    r04_policy($this->w, $this->preset, '2026-07-01', null);

    $posted = $this->acc->grantDue($this->w['eEmp'], '2026-12-15');
    expect(count($posted))->toBe(2);
    expect(($this->allocation)()->allocated_days)->toBe('21.000000000000');
    $grants = ($this->grants)();
    expect($grants)->toHaveCount(2)
        ->and($grants[0]->amount)->toBe('10.500000000000')->and($grants[0]->covered_from->toDateString())->toBe('2026-01-01')->and($grants[0]->covered_to->toDateString())->toBe('2026-06-30')
        ->and($grants[1]->amount)->toBe('10.500000000000')->and($grants[1]->covered_from->toDateString())->toBe('2026-07-01')->and($grants[1]->covered_to->toDateString())->toBe('2026-12-31');

    // A repeated catch-up run must not duplicate any span.
    $again = $this->acc->grantDue($this->w['eEmp'], '2026-12-15');
    expect($again)->toBe([])->and(($this->allocation)()->allocated_days)->toBe('21.000000000000')->and(($this->grants)())->toHaveCount(2);
});

test('R04 versions with different rates each grant their own exact share', function () {
    r04_policy($this->w, $this->preset, '2026-01-01', '2026-06-30', ['annual_standard_days' => '30', 'annual_first_year_days' => '30']);
    r04_policy($this->w, $this->preset, '2026-07-01', null);

    $this->acc->grantDue($this->w['eEmp'], '2026-12-15');
    expect(($this->allocation)()->allocated_days)->toBe('25.500000000000');
    $grants = ($this->grants)();
    expect($grants)->toHaveCount(2)
        ->and($grants[0]->amount)->toBe('15.000000000000')
        ->and($grants[1]->amount)->toBe('10.500000000000');

    $this->acc->grantDue($this->w['eEmp'], '2026-12-15');
    expect(($this->allocation)()->allocated_days)->toBe('25.500000000000')->and(($this->grants)())->toHaveCount(2);
});

test('R04 an existing opening coverage subtracts from the earlier version instead of granting it again', function () {
    $v1 = r04_policy($this->w, $this->preset, '2026-01-01', '2026-06-30');
    r04_policy($this->w, $this->preset, '2026-07-01', null);
    app(TenantContext::class)->set($this->w['c']);
    $allocation = $this->acc->allocation($this->w['eEmp'], 2026);
    $allocation->update(['allocated_days' => '10.5']);
    BalanceMovement::create(['company_id' => $this->w['c']->id, 'employee_id' => $this->w['eEmp']->id, 'leave_allocation_id' => $allocation->id,
        'source_key' => 'opening:'.$this->w['eEmp']->id.':2026', 'balance_policy_id' => $v1->id,
        'kind' => 'opening_balance', 'bucket' => 'annual', 'unit' => 'days', 'amount' => '10.500000000000',
        'effective_date' => '2026-01-01', 'covered_from' => '2026-01-01', 'covered_to' => '2026-06-30', 'metadata' => ['year' => 2026]]);

    $this->acc->grantDue($this->w['eEmp'], '2026-12-15');
    expect(($this->allocation)()->allocated_days)->toBe('21.000000000000');
    $grants = ($this->grants)();
    expect($grants)->toHaveCount(1)->and($grants[0]->covered_from->toDateString())->toBe('2026-07-01')->and($grants[0]->amount)->toBe('10.500000000000');
});
