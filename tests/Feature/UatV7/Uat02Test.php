<?php

use App\Models\BalanceImportBatch;
use App\Models\BalanceImportRow;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Services\Leave\BalanceImportService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

/** A staged, matched and applied row whose snapshot says it wrote 10 allocated days over a 0-day balance. */
function u02_applied(array $w, string $before = '0', string $after = '10'): array
{
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::firstOrCreate(['code' => 'annual'], ['name' => 'Annual leave', 'is_active' => true]);
    $allocation = LeaveAllocation::firstOrCreate(
        ['employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id, 'year' => now()->year],
        ['allocated_days' => $before, 'carried_over_days' => '0', 'converted_from_compensatory_days' => '0', 'used_days' => '0', 'pending_days' => '0'],
    );
    $allocation->update(['allocated_days' => $after]);
    $batch = BalanceImportBatch::create(['uuid' => (string) Str::uuid(), 'adapter' => 'misrconsult', 'content_hash' => hash('sha256', 'u02-batch-'.$w['c']->id),
        'as_of' => now()->toDateString(), 'covered_from' => now()->startOfYear()->toDateString(), 'covered_to' => now()->toDateString(),
        'year' => now()->year, 'mode' => 'opening', 'status' => 'applied', 'metadata' => [], 'created_by' => $w['hr']->id,
        'reason' => 'Synthetic import batch for the reversal test']);
    $row = BalanceImportRow::create(['uuid' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_identity' => 'U02-'.$w['c']->id, 'source_name' => 'Synthetic',
        'normalized_name' => 'synthetic', 'row_hash' => hash('sha256', 'u02-row-'.$w['c']->id), 'status' => 'applied', 'employee_uuid' => $w['eEmp']->uuid, 'applied_at' => now(),
        'amounts' => ['annual_available' => $after, 'annual_used' => '0', 'annual_pending' => '0', 'annual_carried' => '0'],
        'applied_snapshot' => ['annual' => ['allocated_days' => ['before' => $before, 'after' => $after]], 'counters' => [], 'sick_settlement' => null]]);
    app(TenantContext::class)->clear();

    return [$batch, $row, $allocation];
}

test('UAT-02: reversing an applied row restores exactly the balance it wrote', function () {
    $w = lc_world('u02a.test');
    [$batch, $row, $allocation] = u02_applied($w);

    app(TenantContext::class)->set($w['c']);
    $result = app(BalanceImportService::class)->reverseRow($w['hr'], (int) $row->id, 'Synthetic reversal of the opening import');
    app(TenantContext::class)->clear();

    expect($result['status'])->toBe('reversed');
    expect(bccomp((string) LeaveAllocation::find($allocation->id)->allocated_days, '0', 12))->toBe(0);
    expect(BalanceImportRow::find($row->id)->status)->toBe('reversed');
});

test('UAT-02: a reversal is refused when the balance moved after the import', function () {
    $w = lc_world('u02b.test');
    [$batch, $row, $allocation] = u02_applied($w);

    // Someone corrected the allocation afterwards; the import reversal must not erase that.
    app(TenantContext::class)->set($w['c']);
    $allocation->update(['allocated_days' => '12']);
    app(TenantContext::class)->clear();

    expect(fn () => app(BalanceImportService::class)->reverseRow($w['hr'], (int) $row->id, 'Synthetic reversal attempt'))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(BalanceImportRow::find($row->id)->status)->toBe('applied');
});

test('UAT-02: a batch with applied rows is only cancelled after confirming the reversal', function () {
    $w = lc_world('u02c.test');
    [$batch, $row] = u02_applied($w);

    // Without confirmation the cancellation is refused and nothing changes.
    expect(fn () => app(BalanceImportService::class)->cancelBatch($w['hr'], (int) $batch->id, ['reason' => 'Synthetic cancellation attempt']))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(BalanceImportBatch::find($batch->id)->status)->toBe('applied');

    app(TenantContext::class)->set($w['c']);
    $result = app(BalanceImportService::class)->cancelBatch($w['hr'], (int) $batch->id, ['reason' => 'Synthetic cancellation with reversal', 'reverse_applied' => true]);
    app(TenantContext::class)->clear();

    expect($result['cancelled'])->toBeTrue();
    expect($result['reversed'])->toHaveCount(1);
    expect(BalanceImportBatch::find($batch->id)->status)->toBe('cancelled');
});
