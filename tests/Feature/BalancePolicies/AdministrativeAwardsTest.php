<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\Notification;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceObligationService;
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
    $rules = config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    $this->policy = BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->svc = app(BalanceObligationService::class);
});

test('D23 D24 authorized HR records time deductions and fixed rewards without salary and corrects them by compensating history', function () {
    $base = ['effective_date' => '2026-12-02', 'payroll_period' => '2026-12', 'reason' => 'Synthetic authorized administrative decision', 'source_key' => (string) Str::uuid()];
    $deduction = $this->svc->administrative($this->w['eEmp'], $this->w['hr'], $base + ['kind' => 'admin_deduction', 'unit' => 'days', 'amount' => '1.5']);
    $this->svc->administrative($this->w['eEmp'], $this->w['hr'], $base + ['kind' => 'admin_deduction', 'unit' => 'days', 'amount' => '1.5']);
    $reward = $this->svc->administrative($this->w['eEmp'], $this->w['hr'], array_replace($base, ['source_key' => (string) Str::uuid()]) + ['kind' => 'admin_reward', 'unit' => 'currency', 'currency' => 'EGP', 'amount' => '100', 'approval_reference' => 'Synthetic management decision QA-only']);
    $this->svc->cancelAdministrative($reward, $this->w['hr'], 'Synthetic corrected management decision');
    $this->svc->cancelAdministrative($reward, $this->w['hr'], 'Synthetic corrected management decision');
    expect($deduction->amount)->toBe('1.500000000000')->and(BalanceMovement::where('bucket', 'reward')->sum('amount'))->toEqual(0)
        ->and(BalanceMovement::where('kind', 'administrative_reversal')->count())->toBe(1)->and(Notification::count())->toBe(0);
    lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances?year=2026')->assertOk()->assertJsonMissingPath('salary')->assertJsonMissingPath('base_salary');
});

test('D23 employee writes currency penalties and missing reward approval proof are denied', function () {
    $base = ['kind' => 'admin_deduction', 'unit' => 'days', 'amount' => '1.5', 'effective_date' => '2026-12-02', 'payroll_period' => '2026-12', 'reason' => 'Synthetic decision', 'source_key' => (string) Str::uuid()];
    expect(fn () => $this->svc->administrative($this->w['eEmp'], $this->w['emp'], $base))->toThrow(HttpException::class);
    expect(fn () => $this->svc->administrative($this->w['eEmp'], $this->w['hr'], array_replace($base, ['unit' => 'currency', 'currency' => 'EGP'])))->toThrow(HttpException::class);
    expect(fn () => $this->svc->administrative($this->w['eEmp'], $this->w['hr'], array_replace($base, ['kind' => 'admin_reward', 'unit' => 'currency', 'currency' => 'EGP'])))->toThrow(ValidationException::class);
    expect(BalanceMovement::count())->toBe(0);
});

test('D28 new-award notices remain opt-in and are delivered only once to the affected employee', function () {
    $rules = $this->policy->rules;
    $rules['notify_admin_awards'] = true;
    $this->policy->update(['rules' => $rules]);
    $body = ['kind' => 'admin_reward', 'unit' => 'currency', 'currency' => 'EGP', 'amount' => '100', 'approval_reference' => 'Synthetic management approval QA-only', 'effective_date' => '2026-12-02', 'payroll_period' => '2026-12', 'reason' => 'Synthetic opted-in new-award notice', 'source_key' => (string) Str::uuid()];
    $this->svc->administrative($this->w['eEmp'], $this->w['hr'], $body);
    $this->svc->administrative($this->w['eEmp'], $this->w['hr'], $body);
    expect(Notification::count())->toBe(1)->and(Notification::sole()->user_id)->toBe($this->w['emp']->id)->and(Notification::sole()->data['kind'])->toBe('admin_reward');
});

test('D07 employee sees the movement reason while the internal note stays administrator-only', function () {
    $base = ['effective_date' => '2026-12-02', 'payroll_period' => '2026-12', 'reason' => 'Synthetic authorized administrative decision', 'source_key' => (string) Str::uuid()];
    $movement = $this->svc->administrative($this->w['eEmp'], $this->w['hr'], $base + ['kind' => 'admin_deduction', 'unit' => 'days', 'amount' => '1', 'internal_note' => 'Synthetic confidential supervisor remark']);
    expect($movement->internal_note)->toBe('Synthetic confidential supervisor remark');
    $adminView = lc_call($this, $this->w['hrT'], 'GET', "/api/v1/balances?employee_id={$this->w['eEmp']->id}&year=2026")->assertOk();
    $movementRow = collect($adminView->json('movements'))->firstWhere('id', $movement->id);
    expect($movementRow['internal_note'])->toBe('Synthetic confidential supervisor remark')->and($movementRow['reason'])->toBe('Synthetic authorized administrative decision');
    $employeeView = lc_call($this, $this->w['empT'], 'GET', '/api/v1/balances?year=2026')->assertOk();
    $ownRow = collect($employeeView->json('movements'))->firstWhere('id', $movement->id);
    expect($ownRow['reason'])->toBe('Synthetic authorized administrative decision')->and($ownRow['internal_note'])->toBeNull()
        ->and(json_encode($employeeView->json()))->not->toContain('confidential supervisor remark');
    expect(Notification::count())->toBe(0);
});
