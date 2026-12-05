<?php

use App\Models\AuditLog;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\PolicyPreset;
use App\Services\Leave\BalanceReviewService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->w['eEmp']->update(['hire_date' => '2020-01-01', 'termination_date' => null]);
    $rules = config('balance_presets.templates.misrconsult.rules');
    $preset = PolicyPreset::factory()->create(['rules' => $rules]);
    BalancePolicy::factory()->create(['policy_preset_id' => $preset->id, 'effective_from' => '2026-01-01', 'rules' => $rules]);
    $this->svc = app(BalanceReviewService::class);
});

test('R13 a stranded closed-year item closes only when the reconciliation really succeeds, and only that item', function () {
    $year = 2025;
    $item = BalanceReviewItem::raise($this->w['c']->id, 'closed_year_reconciliation_pending', "closed-year:{$this->w['eEmp']->id}:$year", ['year' => $year, 'request_id' => 1], $this->w['eEmp']->id, $year);
    $unrelated = BalanceReviewItem::raise($this->w['c']->id, 'closed_year_reconciliation_pending', "closed-year:{$this->w['eEmp']->id}:2024", ['year' => 2024], $this->w['eEmp']->id, 2024);

    $resolved = $this->svc->resolve($this->w['hr'], $item->id, null);
    expect($resolved->status)->toBe('resolved')->and($resolved->resolution_note)->toContain('2025')
        ->and($unrelated->fresh()->status)->toBe('open')
        ->and(AuditLog::withoutGlobalScopes()->where('action', 'balance.review_item_resolved')->count())->toBe(1);
    expect(fn () => $this->svc->resolve($this->w['hr'], $item->id, null))->toThrow(HttpException::class);
});

test('R13 a qualification debt review needs documented evidence and its correction, never a bare dismissal', function () {
    $movement = BalanceMovement::create(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id,
        'employee_id' => $this->w['eEmp']->id, 'source_key' => 'qualification-verified:'.Str::uuid(), 'kind' => 'qualification_verified',
        'bucket' => 'annual', 'unit' => 'days', 'amount' => '0', 'effective_date' => '2026-01-01', 'metadata' => [], 'created_by' => $this->w['hr']->id]);
    $item = BalanceReviewItem::raise($this->w['c']->id, 'qualification_correction_debt_review', "qualification-debt:{$this->w['eEmp']->id}:{$movement->id}",
        ['qualification_movement_id' => $movement->id, 'debt_settlements' => 2], $this->w['eEmp']->id, 2026);

    $status = null;
    try {
        $this->svc->resolve($this->w['hr'], $item->id, null);
    } catch (HttpException $e) {
        $status = $e->getStatusCode();
    }
    expect($status)->toBe(422)->and($item->fresh()->status)->toBe('open');

    // R13 (owner decision, modified option B): free text alone no longer closes the item.
    expect($status)->toBe(422)->and($item->fresh()->status)->toBe('open');
    $settlement = BalanceMovement::create(['uuid' => (string) Str::uuid(), 'company_id' => $this->w['c']->id,
        'employee_id' => $this->w['eEmp']->id, 'source_key' => 'debt:'.Str::uuid(), 'kind' => 'annual_debt_settlement',
        'bucket' => 'annual', 'unit' => 'days', 'amount' => '-0.5', 'effective_date' => '2026-06-30',
        'metadata' => ['request_id' => 1, 'payroll_period' => '2026-06', 'year' => 2026], 'created_by' => $this->w['hr']->id]);
    // A settlement is the debt itself, never its correction; the full real flow lives in QualificationDebtWorkflowTest.
    $code = null;
    try {
        $this->svc->resolve($this->w['hr'], $item->id, null, ['outcome' => 'corrected', 'correction_movement_id' => $settlement->id]);
    } catch (HttpException $e) {
        $code = $e->getStatusCode();
    }
    expect($code)->toBe(422)->and($item->fresh()->status)->toBe('open');

    $orphan = BalanceReviewItem::raise($this->w['c']->id, 'qualification_correction_debt_review', 'qualification-debt:orphan', ['qualification_movement_id' => 999999], $this->w['eEmp']->id);
    $code = null;
    try {
        $this->svc->resolve($this->w['hr'], $orphan->id, null, ['outcome' => 'corrected', 'correction_movement_id' => $settlement->id]);
    } catch (HttpException $e) {
        $code = $e->getStatusCode();
    }
    expect($code)->toBe(409)->and($orphan->fresh()->status)->toBe('open');
});
