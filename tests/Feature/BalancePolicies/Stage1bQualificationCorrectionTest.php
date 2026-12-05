<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceAccountingService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->year = (int) now()->year;
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'insurance_years' => '0']);
    LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual']);
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => config('balance_presets.templates.misrconsult.rules')]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => $this->year.'-01-01', 'rules' => $preset->rules]);
    $this->acc = app(BalanceAccountingService::class);
    $this->input = fn (string $date) => ['effective_date' => $date, 'kind' => 'insurance', 'verified_years' => '10', 'evidence' => 'Verified aggregate service certificate reference QA-01', 'reason' => 'Reviewed qualification date', 'source_key' => (string) Str::uuid()];
    $this->allocated = fn () => $this->acc->allocation($this->w['eEmp'], $this->year)->allocated_days;
});

test('D09 F6 a wrong qualification date is corrected both ways with exact compensating entries and kept history', function () {
    $e = $this->w['eEmp'];
    $this->acc->grantDue($e, $this->year.'-12-31');
    $this->acc->qualify($e, $this->w['hr'], ($this->input)($this->year.'-07-01'));
    $this->acc->grantDue($e, $this->year.'-12-31');
    expect(($this->allocated)())->toBe('25.500000000000');
    $first = BalanceMovement::where('kind', 'qualification_verified')->sole();

    // Later date: the unearned difference is taken back. Preview changes nothing.
    $later = ($this->input)($this->year.'-10-01');
    $preview = $this->acc->correctQualification($e, $this->w['hr'], $later);
    expect($preview['preview'])->toBeTrue()->and($preview['rows'])->not->toBeEmpty()->and($preview['can_apply'])->toBeTrue()
        ->and(($this->allocated)())->toBe('25.500000000000')->and(BalanceMovement::where('kind', 'qualification_verified')->count())->toBe(1);
    $done = $this->acc->correctQualification($e, $this->w['hr'], $later + ['confirm' => true]);
    expect($done['unchanged'])->toBeFalse()->and(($this->allocated)())->toBe('23.250000000000')
        ->and(BalanceMovement::where('kind', 'qualification_verified')->count())->toBe(2)
        ->and($first->fresh()->effective_date->toDateString())->toBe($this->year.'-07-01');
    // Retrying the same correction is a no-op.
    expect($this->acc->correctQualification($e, $this->w['hr'], $later + ['confirm' => true])['unchanged'])->toBeTrue()->and(($this->allocated)())->toBe('23.250000000000');

    // Earlier date: the missing difference is credited. Late proof uses the evidenced date.
    $this->acc->correctQualification($e, $this->w['hr'], ($this->input)($this->year.'-04-01') + ['confirm' => true]);
    expect(($this->allocated)())->toBe('27.750000000000');
    // Grants stay one record; later routine grant runs add nothing.
    $this->acc->grantDue($e, $this->year.'-12-31');
    expect(($this->allocated)())->toBe('27.750000000000')->and(BalanceMovement::where('kind', 'annual_grant')->count())->toBe(1);
});

test('D09 F6 correction needs an existing verification, evidence, balances.manage and a date meeting the threshold', function () {
    $e = $this->w['eEmp'];
    $this->acc->grantDue($e, $this->year.'-12-31');
    expect(fn () => $this->acc->correctQualification($e, $this->w['hr'], ($this->input)($this->year.'-10-01') + ['confirm' => true]))->toThrow(HttpException::class);
    $this->acc->qualify($e, $this->w['hr'], ($this->input)($this->year.'-07-01'));
    expect(fn () => $this->acc->correctQualification($e, $this->w['hr'], ['evidence' => 'short'] + ($this->input)($this->year.'-10-01') + ['confirm' => true]))->toThrow(ValidationException::class);
    expect(fn () => $this->acc->correctQualification($e, $this->w['hr'], ['verified_years' => '3'] + ($this->input)($this->year.'-10-01') + ['confirm' => true]))->toThrow(HttpException::class);
    lc_call($this, $this->w['empT'], 'POST', '/api/v1/balances/qualification-corrections', ['employee_id' => $e->id] + ($this->input)($this->year.'-10-01') + ['confirm' => true])->assertForbidden();
    lc_call($this, $this->w['hrT'], 'POST', '/api/v1/balances/qualification-corrections', ['employee_id' => $e->id] + ($this->input)($this->year.'-10-01'))->assertOk()->assertJsonPath('data.preview', true);
});
