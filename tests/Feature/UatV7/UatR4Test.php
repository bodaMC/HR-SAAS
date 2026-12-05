<?php

use App\Models\BalanceImportBatch;
use App\Models\BalanceImportRow;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\CompensatoryConversion;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Models\User;
use App\Services\Compensatory\CompensatoryConversionService;
use App\Services\Leave\BalanceImportService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

/**
 * R4 — the six release blockers from the independent acceptance review, each reproduced first and then proven fixed.
 *
 * These are the owner's mandatory corrections: the fingerprint is validated inside the posting transaction, an
 * operation key is bound to one canonical request, history follows the allocation's accounting year, the approved
 * conversion ratio is settable through the supported policy path, a legacy import reversal moves the live balance, and
 * batch cancellation skips rows that are already reversed.
 */
function r4_world(string $email, int $scheduleMinutes = 540, string $hours = '20'): array
{
    $w = lc_world($email);
    app(TenantContext::class)->set($w['c']);
    DB::table('work_schedules')->insert([
        'uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'R4 synthetic shift', 'kind' => 'standard',
        'is_default' => true, 'is_active' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => $scheduleMinutes,
        'start_time' => '08:30', 'effective_from' => now()->startOfYear()->toDateString(),
        'created_by' => User::where('company_id', $w['c']->id)->first()->id,
    ]);
    LeaveType::firstOrCreate(['code' => 'annual'], ['name' => 'Annual leave', 'is_active' => true]);
    CompensatoryBalance::create(['employee_id' => $w['eEmp']->id, 'total_earned_hours' => $hours, 'used_as_permission_hours' => 2,
        'converted_to_leave_hours' => 0, 'pending_permission_hours' => 0]);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $rules['compensatory_conversion_minutes'] = 540;
    $preset = PolicyPreset::factory()->create(['key' => 'r4', 'template_key' => 'misrconsult', 'rules' => $rules]);
    BalancePolicy::factory()->create(['company_id' => $w['c']->id, 'policy_preset_id' => $preset->id,
        'effective_from' => now()->startOfYear()->toDateString(), 'effective_to' => null, 'rules' => $rules]);
    app(TenantContext::class)->clear();

    return $w;
}

test('R4-A: a confirmation whose preview state changed cannot post', function () {
    $w = r4_world('r4stale.test');
    // This case needs a second connection to see the fixtures, so the test's wrapping transaction is committed first.
    // The harness creates a fresh database per file, so nothing leaks into another suite.
    if (DB::transactionLevel() > 0) {
        DB::commit();
    }
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $year = (int) now()->year;

    // What the HR screen previewed: 18.00 available hours, fingerprint taken then.
    $preview = $service->previewConversion($w['eEmp'], $year, 1);
    expect($preview['blocked'])->toBe([]);

    // A second PostgreSQL connection commits a change to the balance before the confirmation posts.
    $default = config('database.default');
    config(['database.connections.r4_second' => config("database.connections.$default")]);
    DB::purge('r4_second');
    DB::connection('r4_second')->table('compensatory_balances')
        ->where('company_id', $w['c']->id)->where('employee_id', $w['eEmp']->id)
        ->update(['used_as_permission_hours' => 18, 'updated_at' => now()]);

    $status = null;
    try {
        $service->convertDays($w['eEmp'], $year, $w['hr'], 1, (string) Str::uuid(), 'R4 stale preview confirmation', $preview['fingerprint']);
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $status = $e->getStatusCode();
    }

    expect($status)->toBe(409);
    expect(CompensatoryConversion::count())->toBe(0);
    expect(BalanceMovement::where('kind', 'compensatory_conversion')->count())->toBe(0);

    // The same confirmation with a preview taken after the change is refused too, because the balance no longer covers it.
    $after = $service->previewConversion($w['eEmp'], $year, 1);
    expect(array_column($after['blocked'], 'code'))->toContain('compensatory_balance_insufficient');
    app(TenantContext::class)->clear();
});

test('R4-B: an operation key is bound to one canonical request', function () {
    $w = r4_world('r4binding.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $year = (int) now()->year;
    $key = (string) Str::uuid();

    $first = $service->convertDays($w['eEmp'], $year, $w['hr'], 1, $key, 'R4 canonical request');
    $movements = BalanceMovement::where('kind', 'compensatory_conversion')->count();

    // An exact retry returns the original conversion and posts nothing.
    $again = $service->convertDays($w['eEmp'], $year, $w['hr'], 1, $key, 'R4 canonical request');
    expect($again[0]->id)->toBe($first[0]->id);
    expect(BalanceMovement::where('kind', 'compensatory_conversion')->count())->toBe($movements);
    expect(CompensatoryConversion::count())->toBe(1);

    $refusals = [];
    $attempt = function (callable $call) use (&$refusals) {
        try {
            $call();
            $refusals[] = 'accepted';
        } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $refusals[] = $e->getStatusCode();
        }
    };

    // Changed days: one day becomes two.
    $attempt(fn () => $service->convertDays($w['eEmp'], $year, $w['hr'], 2, $key, 'R4 canonical request'));
    // Changed year.
    $attempt(fn () => $service->convertDays($w['eEmp'], $year + 1, $w['hr'], 1, $key, 'R4 canonical request'));
    // Changed reason.
    $attempt(fn () => $service->convertDays($w['eEmp'], $year, $w['hr'], 1, $key, 'A different reason entirely'));
    // Changed employee.
    $attempt(fn () => $service->convertDays($w['eNone'], $year, $w['hr'], 1, $key, 'R4 canonical request'));

    expect($refusals)->toBe([409, 409, 409, 409]);
    expect(CompensatoryConversion::count())->toBe(1);
    expect(BalanceMovement::where('kind', 'compensatory_conversion')->count())->toBe($movements);
    app(TenantContext::class)->clear();
});

test('R4-C: history follows the allocation accounting year, and reversal works across the year boundary', function () {
    $w = r4_world('r4crossyear.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $posted = (int) now()->year;
    $next = $posted + 1;

    // Posted now, into next year's allocation, which is the case the review reproduced.
    $conversions = $service->convertDays($w['eEmp'], $next, $w['hr'], 1, (string) Str::uuid(), 'R4 cross-year conversion');
    $conversionId = (int) $conversions[0]->id;

    $nextHistory = $service->history($w['eEmp'], $next);
    $postedHistory = $service->history($w['eEmp'], $posted);

    expect($nextHistory)->toHaveCount(1);
    expect($nextHistory[0]['id'])->toBe($conversionId);
    expect($nextHistory[0]['year'])->toBe($next);
    expect($nextHistory[0]['can_reverse'])->toBeTrue();
    expect($postedHistory)->toBe([]);

    // And the reversal from the correct year moves that allocation back.
    $allocation = LeaveAllocation::where('employee_id', $w['eEmp']->id)->where('year', $next)->firstOrFail();
    $before = (string) $allocation->converted_from_compensatory_days;
    $service->reverseConversion($w['eEmp'], $conversionId, $w['hr'], 'R4 cross-year reversal');
    app(TenantContext::class)->clear();

    expect(bccomp((string) LeaveAllocation::where('employee_id', $w['eEmp']->id)->where('year', $next)->first()->converted_from_compensatory_days,
        bcsub($before, '1', 12), 12))->toBe(0);
});

test('R4-D: the approved 540-minute ratio is settable through the preset and policy path, whatever the schedule says', function () {
    $w = lc_world('r4policy.test');
    app(TenantContext::class)->set($w['c']);
    DB::table('work_schedules')->insert([
        'uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'name' => 'R4 390-minute shift', 'kind' => 'standard',
        'is_default' => true, 'is_active' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 390,
        'start_time' => '08:30', 'effective_from' => now()->startOfYear()->toDateString(),
        'created_by' => User::where('company_id', $w['c']->id)->first()->id,
    ]);
    LeaveType::firstOrCreate(['code' => 'annual'], ['name' => 'Annual leave', 'is_active' => true]);
    CompensatoryBalance::create(['employee_id' => $w['eEmp']->id, 'total_earned_hours' => '20', 'used_as_permission_hours' => 0,
        'converted_to_leave_hours' => 0, 'pending_permission_hours' => 0]);
    app(TenantContext::class)->clear();

    $rules = config('balance_presets.templates.misrconsult.rules');
    $rules['compensatory_conversion_minutes'] = 540;

    // The supported path: save the preset over HTTP, then apply it, both as the tenant administrator.
    $created = $this->withToken($w['saT'])->postJson('/api/v1/work-policies/balance/presets', [
        'key' => 'r4_540', 'name' => 'R4 approved ratio', 'template_key' => 'misrconsult', 'rules' => $rules,
    ]);
    $created->assertStatus(201);
    $presetId = (int) $created->json('data.id');

    $applied = $this->withToken($w['saT'])->postJson("/api/v1/work-policies/balance/presets/$presetId/apply", [
        'effective_from' => now()->toDateString(), 'reason' => 'R4 approved conversion ratio 540 minutes', 'confirm' => true,
    ]);
    $applied->assertStatus(200);

    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $ratio = $service->ratio($w['eEmp']);
    $conversions = $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 1, (string) Str::uuid(), 'R4 ratio through the supported path');
    app(TenantContext::class)->clear();

    // 540 minutes per day even though the schedule says 390, and the conversion records the ratio it used.
    expect($ratio['minutes'])->toBe(540);
    expect($ratio['source'])->toBe('policy');
    expect(bccomp((string) $conversions[0]->hours_converted, '9', 12))->toBe(0);
    expect(bccomp((string) $conversions[0]->daily_work_hours_snapshot, '9', 12))->toBe(0);
});

test('R4-E: a legacy reversal refuses when the allocation it was applied to cannot be established', function () {
    $w = lc_world('r4legacygone.test');
    app(TenantContext::class)->set($w['c']);
    $batch = BalanceImportBatch::create(['uuid' => (string) Str::uuid(), 'adapter' => 'normalized_opening_v1',
        'content_hash' => hash('sha256', 'r4gone-'.$w['c']->id), 'as_of' => now()->toDateString(),
        'covered_from' => now()->startOfYear()->toDateString(), 'covered_to' => now()->toDateString(), 'year' => now()->year,
        'mode' => 'opening', 'status' => 'applied', 'metadata' => [], 'created_by' => $w['hr']->id, 'reason' => 'Synthetic legacy batch without an allocation']);
    $row = BalanceImportRow::create(['uuid' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_identity' => 'R4G-'.$w['c']->id,
        'source_name' => 'Synthetic Gone', 'normalized_name' => 'synthetic gone', 'row_hash' => hash('sha256', 'r4gone-row-'.$w['c']->id),
        'status' => 'applied', 'employee_uuid' => $w['eEmp']->uuid, 'applied_at' => now()->subDay(),
        'amounts' => ['annual_available' => '10', 'annual_used' => '0', 'annual_pending' => '0'], 'applied_snapshot' => null]);
    BalanceMovement::create(['employee_id' => $w['eEmp']->id, 'source_key' => "import:{$row->id}:allocated_days", 'kind' => 'opening_balance',
        'bucket' => 'annual', 'unit' => 'days', 'amount' => '10', 'effective_date' => now()->toDateString(),
        'created_by' => $w['hr']->id, 'reason' => 'Opening import', 'metadata' => []]);

    $status = null;
    try {
        app(BalanceImportService::class)->reverseRow($w['hr'], (int) $row->id, 'R4 attempt to reverse without an allocation');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $status = $e->getStatusCode();
    }
    app(TenantContext::class)->clear();

    expect($status)->toBe(409);
    expect(BalanceImportRow::find($row->id)->status)->toBe('applied');
});

test('R4-F: cancelling a mixed-state batch skips rows already reversed and keeps their history', function () {
    $w = r4_world('r4cancel.test');
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::where('company_id', $w['c']->id)->where('code', 'annual')->firstOrFail();
    LeaveAllocation::firstOrCreate(['employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id, 'year' => now()->year],
        ['allocated_days' => '0', 'carried_over_days' => '0', 'converted_from_compensatory_days' => '0', 'used_days' => '0', 'pending_days' => '0']);

    $batch = BalanceImportBatch::create(['uuid' => (string) Str::uuid(), 'adapter' => 'normalized_opening_v1',
        'content_hash' => hash('sha256', 'r4cancel-'.$w['c']->id), 'as_of' => now()->toDateString(),
        'covered_from' => now()->startOfYear()->toDateString(), 'covered_to' => now()->toDateString(), 'year' => now()->year,
        'mode' => 'opening', 'status' => 'applied', 'metadata' => [], 'created_by' => $w['hr']->id, 'reason' => 'Synthetic mixed batch']);
    $make = function (string $tag, string $status, ?string $appliedAt) use ($w, $batch) {
        return BalanceImportRow::create(['uuid' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_identity' => $tag.'-'.$w['c']->id,
            'source_name' => 'Synthetic '.$tag, 'normalized_name' => 'synthetic '.strtolower($tag),
            'row_hash' => hash('sha256', 'r4cancel-'.$tag.'-'.$w['c']->id), 'status' => $status, 'employee_uuid' => $w['eEmp']->uuid,
            'applied_at' => $appliedAt, 'amounts' => ['annual_available' => '1', 'annual_used' => '0', 'annual_pending' => '0'],
            'applied_snapshot' => ['annual' => ['allocated_days' => ['before' => '0', 'after' => '1']], 'counters' => []]]);
    };
    $reversed = $make('Reversed', 'reversed', now()->subDay()->toDateTimeString());
    $applied = $make('Applied', 'applied', now()->subDay()->toDateTimeString());
    $unapplied = $make('Unapplied', 'matched', null);
    LeaveAllocation::where('employee_id', $w['eEmp']->id)->where('year', now()->year)->update(['allocated_days' => '1']);

    $result = app(BalanceImportService::class)->cancelBatch($w['hr'], (int) $batch->id,
        ['reason' => 'R4 mixed batch cancellation', 'reverse_applied' => true]);
    app(TenantContext::class)->clear();

    expect($result['cancelled'])->toBeTrue();
    expect($result['reversed'])->toHaveCount(1);
    expect(BalanceImportRow::find($applied->id)->status)->toBe('reversed');
    expect(BalanceImportRow::find($unapplied->id)->status)->toBe('cancelled');
    // The row that was already reversed keeps its history and is not reversed twice.
    expect(BalanceImportRow::find($reversed->id)->status)->toBe('reversed');
    expect(BalanceImportBatch::find($batch->id)->status)->toBe('cancelled');
});
