<?php

use App\Models\BalancePolicy;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Models\User;
use App\Services\Leave\AnnualLeaveEntitlementCalculator;
use App\Services\Leave\BalanceAccountingService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

/**
 * UAT-13 — future annual entitlement and misleading insufficient-balance warnings.
 *
 * The owner's report: an approved January 2027 request produced a temporary negative balance while the system showed an
 * upcoming grant of 21 days from 1 January 2027. These tests record what the ledger actually does, so the register can
 * state an outcome instead of a guess. They change no business rule: the check still uses the posted allocation of the
 * requested year, and nothing posts a future grant early.
 */
function u13_world(string $email, string $mode = 'warning'): array
{
    $w = lc_world($email);
    app(TenantContext::class)->set($w['c']);

    $rules = config('balance_presets.templates.misrconsult.rules');
    $rules['insufficient_annual_mode'] = $mode;
    DB::table('work_schedules')->insert([
        'uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'Synthetic standard shift', 'kind' => 'standard',
        'is_default' => true, 'is_active' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30',
        'effective_from' => now()->startOfYear()->toDateString(), 'created_by' => User::where('company_id', $w['c']->id)->first()->id,
    ]);
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $rules]);
    BalancePolicy::factory()->create([
        'company_id' => $w['c']->id, 'policy_preset_id' => $preset->id,
        'effective_from' => now()->startOfYear()->toDateString(), 'effective_to' => null, 'rules' => $rules,
    ]);

    $type = LeaveType::firstOrCreate(['code' => 'annual'], ['name' => 'Annual leave', 'is_active' => true]);
    app(TenantContext::class)->clear();

    return $w + ['type' => $type];
}

function u13_allocation(array $w, int $year, string $days): LeaveAllocation
{
    app(TenantContext::class)->set($w['c']);
    $row = LeaveAllocation::create([
        'company_id' => $w['c']->id, 'employee_id' => $w['eEmp']->id, 'leave_type_id' => $w['type']->id,
        'year' => $year, 'allocated_days' => $days,
    ]);
    app(TenantContext::class)->clear();

    return $row;
}

test('UAT-13: a request dated in the next year is measured against that year\'s posted allocation, not its computable entitlement', function () {
    $w = u13_world('u13future.test');
    $next = (int) now()->year + 1;

    // The grant the system can already compute for the next year, which is what the employee sees as an upcoming grant.
    $entitlement = app(AnnualLeaveEntitlementCalculator::class)->calculate($w['eEmp'], $next);
    expect((float) $entitlement['allocated_days'])->toBeGreaterThan(0);

    // This year's allocation exists; next year's grant has not been posted.
    u13_allocation($w, (int) now()->year, '21');

    app(TenantContext::class)->set($w['c']);
    $preview = app(BalanceAccountingService::class)->leavePreview($w['eEmp'], $w['type'], "$next-01-05", "$next-01-05");
    app(TenantContext::class)->clear();

    $codes = array_column($preview['warnings'], 'code');
    $warning = collect($preview['warnings'])->firstWhere('code', 'insufficient_annual');

    // The recorded behaviour: the posted allocation of the requested year is the only basis, and it is empty.
    expect($codes)->toContain('insufficient_annual');
    expect($warning['remaining'])->toBe('0');
    expect($warning['requested'])->toBe('1');
    expect($warning['future_grants'])->not->toBeEmpty()
        ->and($warning['future_grants'][0]['from'])->toBe("$next-01-01")
        ->and((float) $warning['projected_remaining'])->toBeGreaterThan(0);
    // Nothing was posted for the future year by reading the balance.
    expect(LeaveAllocation::where('employee_id', $w['eEmp']->id)->where('year', $next)->count())->toBe(0);
});

test('UAT-13 cross-year preview includes the January grant in the January balance projection without posting it', function () {
    $w = u13_world('u13-cross-year.test');
    $year = (int) now()->year;
    $next = $year + 1;
    app(TenantContext::class)->set($w['c']);
    $preview = app(BalanceAccountingService::class)->leavePreview($w['eEmp'], $w['type'], "$year-12-31", "$next-01-05");
    $warning = collect($preview['warnings'])->first(fn ($row) => $row['code'] === 'insufficient_annual' && ($row['year'] ?? null) === $next);
    expect($warning['future_grants'])->not->toBeEmpty()
        ->and($warning['future_grants'][0]['from'])->toBe("$next-01-01")
        ->and((float) $warning['projected_remaining'])->toBeGreaterThan(0)
        ->and(LeaveAllocation::where('employee_id', $w['eEmp']->id)->where('year', $next)->count())->toBe(0);
    app(TenantContext::class)->clear();
});

test('UAT-13: the same request stops warning once the next year\'s grant is posted', function () {
    $w = u13_world('u13posted.test');
    $next = (int) now()->year + 1;
    u13_allocation($w, (int) now()->year, '21');
    u13_allocation($w, $next, '21');

    app(TenantContext::class)->set($w['c']);
    $preview = app(BalanceAccountingService::class)->leavePreview($w['eEmp'], $w['type'], "$next-01-05", "$next-01-05");
    app(TenantContext::class)->clear();

    expect(array_column($preview['warnings'], 'code'))->not->toContain('insufficient_annual');
});

test('UAT-13: the employee-facing insufficient-balance message names no grant, no date and no projected balance', function () {
    $message = __('approvals.annual_balance_insufficient');

    // Recorded as the presentation gap the owner reported: the message states only that the balance is not enough.
    expect($message)->toBe('Your annual leave balance is not enough for these dates.');
    expect($message)->not->toContain('2027');
    expect($message)->not->toContain('entitlement');
    expect($message)->not->toContain('projected');
});
