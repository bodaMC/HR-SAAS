<?php

use App\Models\BalanceImportBatch;
use App\Models\BalanceImportRow;
use App\Models\BalanceMovement;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Services\Leave\BalanceImportService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

function u02b_stage_payload(string $asOf): array
{
    return ['adapter' => 'normalized_opening_v1', 'as_of' => $asOf, 'year' => (int) substr($asOf, 0, 4),
        'covered_from' => substr($asOf, 0, 4).'-01-01', 'covered_to' => $asOf, 'mode' => 'opening',
        'reason' => 'Synthetic re-staging after a cancellation', 'current_values_confirmed' => true,
        'rows' => [['source_name' => 'Synthetic One', 'amounts' => ['annual_available' => '10', 'annual_used' => '0', 'annual_pending' => '0']]]];
}

test('UAT-02: cancelling a batch does not block the corrected file from being staged again', function () {
    $w = lc_world('u02restage.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(BalanceImportService::class);
    $asOf = now()->toDateString();

    $first = $service->stage($w['hr'], u02b_stage_payload($asOf));
    $service->cancelBatch($w['hr'], (int) $first->id, ['reason' => 'Cancelled so the corrected file can be staged']);
    $second = $service->stage($w['hr'], u02b_stage_payload($asOf));
    app(TenantContext::class)->clear();

    expect($second->id)->not->toBe($first->id);
    expect($second->status)->not->toBe('cancelled');
    expect(BalanceImportBatch::find($first->id)->status)->toBe('cancelled');
    $live = BalanceImportRow::where('batch_id', $second->id)->count();
    expect($live)->toBe(1);
    expect((int) BalanceImportRow::where('batch_id', $second->id)->first()->id)
        ->not->toBe((int) BalanceImportRow::where('batch_id', $first->id)->first()->id);
});

test('UAT-02: a row applied before snapshots existed is reversed from the postings it actually wrote', function () {
    $w = lc_world('u02legacy.test');
    app(TenantContext::class)->set($w['c']);
    $type = LeaveType::firstOrCreate(['code' => 'annual'], ['name' => 'Annual leave', 'is_active' => true]);
    $allocation = LeaveAllocation::firstOrCreate(
        ['employee_id' => $w['eEmp']->id, 'leave_type_id' => $type->id, 'year' => now()->year],
        ['allocated_days' => '0', 'carried_over_days' => '0', 'converted_from_compensatory_days' => '0', 'used_days' => '0', 'pending_days' => '0'],
    );
    $batch = BalanceImportBatch::create(['uuid' => (string) Str::uuid(), 'adapter' => 'normalized_opening_v1', 'content_hash' => hash('sha256', 'u02legacy-'.$w['c']->id),
        'as_of' => now()->toDateString(), 'covered_from' => now()->startOfYear()->toDateString(), 'covered_to' => now()->toDateString(),
        'year' => now()->year, 'mode' => 'opening', 'status' => 'applied', 'metadata' => [], 'created_by' => $w['hr']->id, 'reason' => 'Synthetic legacy batch']);
    $row = BalanceImportRow::create(['uuid' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_identity' => 'U02L-'.$w['c']->id,
        'source_name' => 'Synthetic Legacy', 'normalized_name' => 'synthetic legacy', 'row_hash' => hash('sha256', 'u02legacy-row-'.$w['c']->id),
        'status' => 'applied', 'employee_uuid' => $w['eEmp']->uuid, 'applied_at' => now()->subDay(),
        'amounts' => ['annual_available' => '10', 'annual_used' => '0', 'annual_pending' => '0'], 'applied_snapshot' => null]);
    // The posting the import actually wrote, which is the only evidence that exists for this old row.
    BalanceMovement::create(['employee_id' => $w['eEmp']->id, 'source_key' => "import:{$row->id}:allocated_days", 'kind' => 'opening_balance',
        'bucket' => 'annual', 'unit' => 'days', 'amount' => '10', 'effective_date' => now()->toDateString(), 'created_by' => $w['hr']->id, 'reason' => 'Opening import', 'metadata' => []]);
    $allocation->update(['allocated_days' => '10']);
    // R4 finding 5: the reversal now posts through the accounting service, so an effective policy has to exist.
    $preset = \App\Models\PolicyPreset::factory()->create(['key' => 'u02legacy', 'template_key' => 'misrconsult',
        'rules' => config('balance_presets.templates.misrconsult.rules')]);
    \App\Models\BalancePolicy::factory()->create(['company_id' => $w['c']->id, 'policy_preset_id' => $preset->id,
        'effective_from' => now()->startOfYear()->toDateString(), 'effective_to' => null,
        'rules' => config('balance_presets.templates.misrconsult.rules')]);

    $result = app(BalanceImportService::class)->reverseRow($w['hr'], (int) $row->id, 'Synthetic correction of the old import');
    app(TenantContext::class)->clear();

    expect($result['derived_from_ledger'] ?? false)->toBeTrue();
    expect(BalanceImportRow::find($row->id)->status)->toBe('reversed');
    $compensating = BalanceMovement::where('source_key', "import-legacy-reverse:{$row->id}:allocated_days")->first();
    expect($compensating)->not->toBeNull();
    expect(bccomp((string) $compensating->amount, '-10', 12))->toBe(0);
    // The live allocation actually moved: the defect the review reproduced was a movement with an unchanged balance.
    expect(bccomp((string) LeaveAllocation::find($allocation->id)->allocated_days, '0', 12))->toBe(0);
});

test('UAT-02: an old row that moved a counter is refused and sent to the reviewed correction', function () {
    $w = lc_world('u02legacyc.test');
    app(TenantContext::class)->set($w['c']);
    $batch = BalanceImportBatch::create(['uuid' => (string) Str::uuid(), 'adapter' => 'normalized_opening_v1', 'content_hash' => hash('sha256', 'u02lc-'.$w['c']->id),
        'as_of' => now()->toDateString(), 'covered_from' => now()->startOfYear()->toDateString(), 'covered_to' => now()->toDateString(),
        'year' => now()->year, 'mode' => 'opening', 'status' => 'applied', 'metadata' => [], 'created_by' => $w['hr']->id, 'reason' => 'Synthetic legacy counter batch']);
    $row = BalanceImportRow::create(['uuid' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_identity' => 'U02LC-'.$w['c']->id,
        'source_name' => 'Synthetic Legacy Counter', 'normalized_name' => 'synthetic legacy counter', 'row_hash' => hash('sha256', 'u02lc-row-'.$w['c']->id),
        'status' => 'applied', 'employee_uuid' => $w['eEmp']->uuid, 'applied_at' => now()->subDay(),
        'amounts' => ['annual_available' => '10', 'annual_used' => '0', 'annual_pending' => '0', 'compensatory_minutes' => '120'], 'applied_snapshot' => null]);

    $threw = null;
    try {
        app(BalanceImportService::class)->reverseRow($w['hr'], (int) $row->id, 'Synthetic attempt to reverse a counter row');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $threw = $e->getStatusCode();
    }
    app(TenantContext::class)->clear();

    expect($threw)->toBe(409);
    expect(BalanceImportRow::find($row->id)->status)->toBe('applied');
    expect(BalanceMovement::where('source_key', 'like', "import-legacy-reverse:{$row->id}:%")->count())->toBe(0);
});
