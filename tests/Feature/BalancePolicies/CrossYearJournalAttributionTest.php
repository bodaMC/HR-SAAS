<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

// R10: a 29 December - 5 January request consumed 3 days in 2026 and 4 days in 2027, but both journal rows were
// dated in 2026, so the 2027 history omitted its charge even though the counters were right. Each share must be
// attributed to its own calendar year while the request keeps one identity.

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $this->w['eNone']->update(['department_id' => $this->w['eEmp']->department_id]);
    $this->annual = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => config('balance_presets.templates.misrconsult.rules')]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $preset->rules]);
    DB::table('work_schedules')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id, 'name' => 'Synthetic', 'is_default' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30', 'effective_from' => '2026-01-01', 'created_by' => $this->w['hr']->id]);
    $this->acc = app(BalanceAccountingService::class);
    $this->acc->grantDue($this->w['eEmp'], '2026-12-31');
    $this->acc->grantDue($this->w['eEmp'], '2027-01-02');
    $this->alloc = function (int $year) {
        app(TenantContext::class)->set($this->w['c']);

        return LeaveAllocation::where('employee_id', $this->w['eEmp']->id)->where('year', $year)->sole()->fresh();
    };
});

test('R10 a cross-year request journals each share in its own year and history agrees with both counters', function () {
    $created = lc_call($this, $this->w['empT'], 'POST', '/api/v1/leave-requests', [
        'leave_type_id' => $this->annual->id, 'start_date' => '2026-12-29', 'end_date' => '2027-01-05',
        'substitute_employee_id' => $this->w['eNone']->id, 'reason' => 'Synthetic cross-year attribution',
    ])->assertCreated();
    app(TenantContext::class)->set($this->w['c']);
    $request = LeaveRequest::findOrFail($created->json('data.id'));
    foreach ($request->workflow->steps as $step) {
        lc_call($this, $this->w['saT'], 'POST', "/api/v1/leave-requests/$request->id/approve", ['exceptional' => true, 'step_id' => $step->id])->assertOk();
    }
    app(TenantContext::class)->set($this->w['c']);
    expect(($this->alloc)(2026)->used_days)->toBe('3.000000000000')->and(($this->alloc)(2027)->used_days)->toBe('4.000000000000');

    $rows = BalanceMovement::where('company_id', $this->w['c']->id)->where('employee_id', $this->w['eEmp']->id)
        ->where('kind', 'request_approved')->where('bucket', 'annual')->orderBy('effective_date')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->metadata['year'])->toBe(2026)->and($rows[0]->effective_date->toDateString())->toBe('2026-12-29')
        ->and($rows[0]->amount)->toBe('-3.000000000000')
        ->and($rows[1]->metadata['year'])->toBe(2027)->and($rows[1]->effective_date->toDateString())->toBe('2027-01-01')
        ->and($rows[1]->amount)->toBe('-4.000000000000')
        // One request identity across both years.
        ->and($rows[1]->metadata['request_id'])->toBe($request->id);

    // The 2027 history lists the 2027 share; the 2026 history lists only the 2026 share.
    $history2027 = lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances?year=2027&employee_id='.$this->w['eEmp']->id)->assertOk()->json('movements');
    $approved2027 = array_values(array_filter($history2027, fn ($m) => $m['kind'] === 'request_approved'));
    expect($approved2027)->toHaveCount(1)->and($approved2027[0]['amount'])->toBe('-4.000000000000')->and($approved2027[0]['date'])->toBe('2027-01-01');
    $history2026 = lc_call($this, $this->w['hrT'], 'GET', '/api/v1/balances?year=2026&employee_id='.$this->w['eEmp']->id)->assertOk()->json('movements');
    $approved2026 = array_values(array_filter($history2026, fn ($m) => $m['kind'] === 'request_approved'));
    expect($approved2026)->toHaveCount(1)->and($approved2026[0]['amount'])->toBe('-3.000000000000');

    // Reversal restores both counters exactly and keeps each year's attribution.
    lc_call($this, $this->w['hrT'], 'POST', "/api/v1/leave-requests/$request->id/cancel", ['reason' => 'Reviewed attribution reversal'])->assertOk();
    expect(($this->alloc)(2026)->used_days)->toBe('0.000000000000')->and(($this->alloc)(2027)->used_days)->toBe('0.000000000000');
    app(TenantContext::class)->set($this->w['c']);
    $released = BalanceMovement::where('employee_id', $this->w['eEmp']->id)->where('kind', 'like', 'request_released_%')->get();
    expect($released->pluck('metadata')->pluck('year')->unique()->sort()->values()->all())->toBe([2026, 2027]);
});
