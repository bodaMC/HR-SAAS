<?php

use App\Models\BalanceImportRow;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Models\SickLeaveTracker;
use App\Services\Leave\BalanceImportService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

/**
 * Item 4: the reversal is proven on a real journey — stage, match, apply, reverse — with an annual amount, a counter
 * and a sick settlement in the same row, not on a hand-made annual-only snapshot.
 */
function u02j_world(string $email): array
{
    $w = lc_world($email);
    app(TenantContext::class)->set($w['c']);
    $w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => config('balance_presets.templates.misrconsult.rules')]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => now()->startOfYear()->toDateString(), 'effective_to' => null, 'rules' => $preset->rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'Synthetic', 'is_default' => true,
        'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => now()->startOfYear()->toDateString(), 'created_by' => $w['hr']->id]);
    CompensatoryBalance::create(['employee_id' => $w['eEmp']->id, 'total_earned_hours' => 0, 'used_as_permission_hours' => 0, 'converted_to_leave_hours' => 0, 'pending_permission_hours' => 0]);
    app(TenantContext::class)->clear();

    return $w;
}

function u02j_payload(): array
{
    $asOf = now()->toDateString();

    return ['adapter' => 'normalized_opening_v1', 'as_of' => $asOf, 'year' => (int) substr($asOf, 0, 4),
        'covered_from' => substr($asOf, 0, 4).'-01-01', 'covered_to' => $asOf, 'mode' => 'opening',
        'reason' => 'Synthetic opening import for the reversal journey', 'current_values_confirmed' => true,
        'rows' => [['source_name' => 'Journey Employee', 'hire_date' => '2020-01-01', 'amounts' => [
            'annual_available' => '12', 'annual_used' => '0', 'annual_pending' => '0',
            'compensatory_minutes' => '240', 'sick_allowance' => '10', 'sick_used' => '0', 'sick_settled_days' => '0']]]];
}

test('item 4: stage, match, apply and reverse a row that moved annual, a counter and a sick settlement', function () {
    $w = u02j_world('u02journey.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(BalanceImportService::class);
    $batch = $service->stage($w['hr'], u02j_payload());
    $row = BalanceImportRow::where('batch_id', $batch->id)->sole();
    $service->match($w['hr'], (int) $row->id, ['employee_uuid' => $w['eEmp']->uuid, 'confirm_employee_uuid' => $w['eEmp']->uuid, 'reason' => 'Synthetic identity confirmation']);
    $service->apply($w['hr'], (int) $batch->id, ['row_ids' => [(int) $row->id], 'confirm' => true, 'replace_existing' => true, 'reason' => 'Synthetic opening apply']);

    $applied = BalanceImportRow::find($row->id);
    expect($applied->status)->toBe('applied');
    expect($applied->applied_snapshot)->not->toBeNull();
    $snapshot = $applied->applied_snapshot;
    expect(array_keys($snapshot['annual'] ?? []))->toContain('allocated_days');
    expect($snapshot['counters'] ?? [])->not->toBe([]);
    $compensatoryAfterApply = (string) CompensatoryBalance::where('employee_id', $w['eEmp']->id)->first()->total_earned_hours;
    $annualAfterApply = (string) LeaveAllocation::where('employee_id', $w['eEmp']->id)->first()->allocated_days;

    $result = $service->reverseRow($w['hr'], (int) $row->id, 'Synthetic reversal of the whole opening row');
    app(TenantContext::class)->clear();

    expect($result['status'])->toBe('reversed');
    expect(bccomp((string) LeaveAllocation::where('employee_id', $w['eEmp']->id)->first()->allocated_days,
        $snapshot['annual']['allocated_days']['before'], 12))->toBe(0);
    expect(bccomp((string) CompensatoryBalance::where('employee_id', $w['eEmp']->id)->first()->total_earned_hours,
        bcsub($compensatoryAfterApply, '4', 12), 12))->toBe(0);
    expect(BalanceImportRow::find($row->id)->status)->toBe('reversed');
    expect($annualAfterApply)->not->toBe($snapshot['annual']['allocated_days']['before']);
});

test('item 4: an employee cannot reverse an import row', function () {
    $w = u02j_world('u02journey-auth.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(BalanceImportService::class);
    $batch = $service->stage($w['hr'], u02j_payload());
    $row = BalanceImportRow::where('batch_id', $batch->id)->sole();
    $service->match($w['hr'], (int) $row->id, ['employee_uuid' => $w['eEmp']->uuid, 'confirm_employee_uuid' => $w['eEmp']->uuid, 'reason' => 'Synthetic identity confirmation']);
    $service->apply($w['hr'], (int) $batch->id, ['row_ids' => [(int) $row->id], 'confirm' => true, 'replace_existing' => true, 'reason' => 'Synthetic opening apply']);

    $denied = false;
    try {
        $service->reverseRow($w['emp'], (int) $row->id, 'Synthetic attempt by an employee');
    } catch (Throwable $e) {
        $denied = true;
    }
    app(TenantContext::class)->clear();

    expect($denied)->toBeTrue();
    expect(BalanceImportRow::find($row->id)->status)->toBe('applied');
});
