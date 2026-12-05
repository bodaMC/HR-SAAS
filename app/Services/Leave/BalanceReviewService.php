<?php

namespace App\Services\Leave;

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\User;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Resolves review items. An item is never dismissed bare: it needs reconciliation, a successful re-run, or documented evidence. */
class BalanceReviewService
{
    /** Kinds that are resolved by documented HR evidence because no balance posting can be derived from them. */
    private const EVIDENCE_KINDS = ['legacy_pending_without_postings', 'policy_end_approved_after', 'entitlement_job_hire_date_missing', 'ramadan_calendar_change_impact', 'special_event_same_day_review'];

    /** Kinds that need documented review *and* a prerequisite that is checked here, because accounting may still be outstanding. */
    private const GUARDED_EVIDENCE_KINDS = ['qualification_correction_debt_review'];

    /**
     * V6 (V5-04/V5-05): imported opening history whose post-change effect cannot be established. Owner decision: HR may
     * still end the version or change the interval, and these items close only through one of two structured outcomes.
     */
    private const IMPORTED_HISTORY_KINDS = ['policy_end_opening_history_review', 'status_interval_opening_history_review'];

    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, int|string|null>|null  $outcome  structured outcome for guarded kinds
     */
    public function resolve(User $actor, int $id, ?string $evidence, ?array $outcome = null): BalanceReviewItem
    {
        return DB::transaction(function () use ($actor, $id, $evidence, $outcome) {
            $item = BalanceReviewItem::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($id);
            abort_if($item->status !== 'open', 409, 'This item is already resolved.');
            $note = null;
            if ($item->kind === 'entitlement_job_step_failed') {
                $note = $this->rerun($item);
            } elseif ($item->kind === 'entitlement_job_hire_date_missing') {
                $employee = Employee::where('company_id', $item->company_id)->findOrFail($item->employee_id);
                abort_if($employee->hire_date === null, 409, 'Set the hire date before resolving; the nightly job cannot process this employee without it.');
                $note = 'Hire date is now present.';
            } elseif ($item->kind === 'closed_year_reconciliation_pending') {
                // R13: the item closes only when the reconciliation it recorded actually succeeds now; a failed re-run keeps it open.
                $employee = Employee::where('company_id', $item->company_id)->findOrFail($item->employee_id);
                try {
                    app(BalanceAccountingService::class)->reconcileClosedYear($employee, (int) $item->year, notify: false);
                } catch (\Throwable $e) {
                    abort(409, 'The closed year still does not reconcile: '.$e->getMessage());
                }
                $note = 'Closed year '.(int) $item->year.' reconciled successfully.';
            } elseif (in_array($item->kind, self::GUARDED_EVIDENCE_KINDS, true)) {
                // R13 (owner decision, modified option B): a free-text note is not proof. Closure needs one of two
                // structured, audited outcomes, and the debt itself is never rewritten or waived here.
                $decision = is_array($outcome) ? ($outcome['outcome'] ?? null) : null;
                abort_unless(in_array($decision, ['corrected', 'verified_valid'], true), 422,
                    'A structured outcome is required: corrected (with a correction reference) or verified_valid (with the verified outstanding amount, its source movement and supporting evidence).');
                $movement = BalanceMovement::where('company_id', $item->company_id)->whereKey($item->detail['qualification_movement_id'] ?? 0)->first();
                abort_unless($movement && $movement->employee_id === $item->employee_id, 409, 'The qualification correction this item refers to no longer exists.');
                // Serialise with debt collection and cancellation for this employee, then read the debt as it stands now.
                Employee::where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->employee_id);
                $debts = self::affectedDebts($item, $movement);
                $outstanding = '0';
                foreach ($debts as $debt) {
                    $outstanding = bcadd($outstanding, $debt['net'], 12);
                }
                if ($decision === 'corrected') {
                    $correction = BalanceMovement::where('company_id', $item->company_id)->where('employee_id', $item->employee_id)->whereKey((int) ($outcome['correction_movement_id'] ?? 0))->first();
                    abort_unless($correction, 422, 'The correction reference must be a movement of this employee.');
                    abort_unless($correction->kind === 'annual_debt_refund', 422, 'The correction reference must be a refund of the collected debt.');
                    abort_unless(isset($debts[(int) ($correction->metadata['original_movement_id'] ?? 0)]), 422, 'The correction reference does not refund any debt this review covers.');
                    abort_unless($correction->id > $movement->id, 422, 'The correction reference predates the qualification correction and cannot correct it.');
                    abort_unless(bccomp($outstanding, '0', 12) === 0, 422, 'The correction is insufficient: '.$outstanding.' days of the reviewed debt are still outstanding.');
                    $note = 'Debt corrected by refund movement '.$correction->id.'.';
                    $structured = ['outcome' => 'corrected', 'correction_movement_id' => $correction->id];
                } else {
                    abort_unless(is_string($evidence) && mb_strlen(trim($evidence)) >= 10, 422, 'Supporting evidence of at least 10 characters is required.');
                    abort_unless((int) ($outcome['source_movement_id'] ?? 0) === (int) $movement->id, 422, 'The source movement must be the qualification correction this item refers to.');
                    $amount = (string) ($outcome['acknowledged_amount'] ?? '');
                    abort_unless(preg_match('/^\d{1,8}(\.\d{1,12})?$/', $amount) === 1, 422, 'A validated acknowledged amount is required.');
                    abort_unless(bccomp($outstanding, '0', 12) > 0 && bccomp($amount, $outstanding, 12) === 0, 422,
                        'The acknowledged amount must equal the verified outstanding debt ('.$outstanding.').');
                    $byYear = [];
                    foreach ($debts as $debt) {
                        $byYear[$debt['year']] = bcadd($byYear[$debt['year']] ?? '0', $debt['net'], 12);
                    }
                    $note = 'Valid debt of '.$outstanding.' acknowledged against qualification movement '.$movement->id.'. '.trim($evidence);
                    $structured = ['outcome' => 'verified_valid', 'acknowledged_amount' => $outstanding, 'source_movement_id' => $movement->id, 'outstanding_by_year' => $byYear];
                }
            } elseif (in_array($item->kind, self::IMPORTED_HISTORY_KINDS, true)) {
                $structured = $this->resolveImportedHistory($actor, $item, $outcome, $evidence);
                $note = $structured['note'];
                unset($structured['note']);
            } elseif (in_array($item->kind, self::EVIDENCE_KINDS, true)) {
                abort_unless(is_string($evidence) && mb_strlen(trim($evidence)) >= 10, 422, 'Documented evidence of at least 10 characters is required.');
                $note = trim($evidence);
            } else {
                // legacy_sick_settlement_correction and policy_correction_reconciliation only close through their own reconciliation operation.
                abort(409, 'This item is closed by its reconciliation operation, not by dismissal.');
            }
            $item->update(['status' => 'resolved', 'resolved_at' => now(), 'resolved_by' => $actor->id, 'resolution_note' => $note]);
            $after = ['status' => 'resolved', 'kind' => $item->kind];
            if (isset($structured)) {
                $after += $structured;
            }
            $this->audit->record('balance.review_item_resolved', $item, ['status' => 'open'], $after, $actor, $note);

            return $item;
        });
    }

    /**
     * @param  array<string, int|string|null>|null  $outcome
     * @return array<string, int|string>
     */
    private function resolveImportedHistory(User $actor, BalanceReviewItem $item, ?array $outcome, ?string $evidence): array
    {
        $decision = is_array($outcome) ? ($outcome['outcome'] ?? null) : null;
        abort_unless(in_array($decision, ['adjusted', 'verified_unaffected'], true), 422,
            'Choose an adjustment for this review or verify its imported entitlement with evidence.');
        $detail = is_array($item->detail) ? $item->detail : [];
        $year = (int) $item->year;
        $from = (string) ($detail['affected_from'] ?? '');
        $to = (string) ($detail['affected_to'] ?? '');
        $allocationId = (int) ($detail['allocation_id'] ?? 0);
        abort_unless($year > 0 && ($detail['bucket'] ?? null) === 'annual' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1, 409,
            'This item does not record the affected period, so it cannot be closed through a structured outcome.');
        abort_unless($allocationId > 0 && (int) ($outcome['allocation_id'] ?? 0) === $allocationId, 422, 'The exact recorded annual allocation is required.');
        abort_unless((string) ($outcome['affected_from'] ?? '') === $from && (string) ($outcome['affected_to'] ?? '') === $to, 422,
            'The affected period must be restated exactly: '.$from.' to '.$to.'.');
        $occurrence = (int) $item->occurrences;
        abort_unless((int) ($outcome['review_occurrence'] ?? ($decision === 'verified_unaffected' ? 1 : 0)) === $occurrence, 409,
            'The imported-history review changed. Reload it before resolving.');

        $employee = Employee::where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->employee_id);
        $annualType = LeaveType::where('company_id', $item->company_id)->accountingCategory('ANNUAL')->value('id');
        $allocation = LeaveAllocation::where('company_id', $item->company_id)->where('employee_id', $employee->id)
            ->where('year', $year)->where('leave_type_id', $annualType)->lockForUpdate()->find($allocationId);
        abort_unless($allocation, 422, 'The recorded annual allocation is no longer available.');

        $facts = ['outcome' => $decision, 'allocation_id' => $allocationId, 'affected_from' => $from, 'affected_to' => $to,
            'employee_id' => $employee->id, 'year' => $year, 'review_occurrence' => $occurrence];
        $text = Str::trim((string) $evidence);
        if ($decision === 'adjusted') {
            abort_if(isset($outcome['correction_movement_id']), 422, 'Post an adjustment from this review item.');
            $validated = validator(['amount' => $outcome['adjustment_amount'] ?? null, 'reason' => $text], [
                'amount' => ['required', BalanceAccountingService::ANNUAL_ADJUSTMENT_AMOUNT], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            ])->validate();
            abort_if(bccomp($validated['amount'], '0', 12) === 0, 422, 'The adjustment amount must be nonzero.');
            $coveredFrom = max($from, "$year-01-01");
            $coveredTo = min($to, "$year-12-31");
            abort_if($coveredFrom > $coveredTo, 409, 'The recorded review period does not intersect the allocation year.');

            // A policy end can leave a coverage gap. Its retained version identifies the related accounting history.
            $policy = app(BalancePolicyService::class)->resolve($item->company_id, $coveredFrom);
            if (! $policy) {
                $openingPolicy = BalanceMovement::where('company_id', $item->company_id)->where('employee_id', $employee->id)
                    ->where('leave_allocation_id', $allocationId)->where('kind', 'opening_balance')->whereIn('id', $detail['opening_movement_ids'] ?? [])
                    ->orderBy('id')->value('balance_policy_id');
                $policy = BalancePolicy::where('company_id', $item->company_id)->find($item->balance_policy_id ?? $openingPolicy);
            }
            abort_unless($policy, 409, 'An accounting policy is required for this review adjustment.');
            $movement = app(BalanceAccountingService::class)->adjustAnnual($employee, $actor, $year, $validated['amount'], $coveredFrom, $policy,
                "review-adjustment:{$item->id}:$occurrence", 'Reviewed adjustment of imported annual entitlement',
                ['review_item_id' => $item->id, 'review_occurrence' => $occurrence], $coveredFrom, $coveredTo);

            return $facts + ['correction_movement_id' => $movement->id, 'adjustment_amount' => $movement->amount, 'evidence' => $text,
                'note' => 'Imported history adjusted by movement '.$movement->id.'. '.$text];
        }

        $verified = (string) ($outcome['verified_allocation_days'] ?? '');
        abort_unless(preg_match('/^-?\d{1,8}(\.\d{1,12})?$/', $verified) === 1, 422, 'The verified allocation days are required.');
        abort_unless(bccomp((string) $allocation->allocated_days, $verified, 12) === 0, 422,
            'The verified allocation does not match the allocation on record ('.(string) $allocation->allocated_days.' days).');
        abort_unless(mb_strlen($text) >= 10, 422, 'Supporting evidence of at least 10 characters is required.');

        return $facts + ['verified_allocation_days' => (string) $allocation->allocated_days, 'evidence' => $text,
            'note' => 'Imported history verified unaffected for '.$from.' to '.$to.' against allocation '.$allocationId.' ('.$verified.' days). '.$text];
    }

    /**
     * The collected annual debts a qualification correction put under review, keyed by settlement id, each with its net
     * outstanding amount (the settlement less every refund linked to it). A debt belongs to the review when it was collected
     * before the correction (lower movement id) in the first affected year or later. The first affected year comes from the
     * item, or for older items without it from the qualification movement's own evidence, never from the item's year column.
     *
     * @return array<int, array{year:int, net:string}>
     */
    public static function affectedDebts(BalanceReviewItem $item, BalanceMovement $qualification): array
    {
        $query = BalanceMovement::where('company_id', $item->company_id)->where('employee_id', $item->employee_id)->where('kind', 'annual_debt_settlement')
            ->where('id', '<', $qualification->id)->orderBy('id');
        $recorded = $item->detail['settlement_ids'] ?? null;
        if (is_array($recorded) && $recorded !== []) {
            // The producer named the exact debts: nothing else is ever part of this review.
            $query->whereIn('id', array_map('intval', $recorded));
            $first = null;
        } else {
            $first = $item->detail['first_year'] ?? null;
            if ($first === null) {
                // Legacy item: rebuild only when the qualification movement and the item's own recorded debt count agree.
                $years = [(int) substr($qualification->effective_date->toDateString(), 0, 4)];
                if (isset($qualification->metadata['previous_effective_date'])) {
                    $years[] = (int) substr((string) $qualification->metadata['previous_effective_date'], 0, 4);
                }
                $first = min($years);
                $count = (clone $query)->where('metadata->year', '>=', (int) $first)->count();
                abort_unless(isset($item->detail['debt_settlements']) && (int) $item->detail['debt_settlements'] === $count && $count > 0, 422,
                    'The affected debt of this older review item cannot be reconstructed reliably; resolve it through the reconciliation operation instead of guessing.');
            }
            $query->where('metadata->year', '>=', (int) $first);
        }
        $debts = [];
        $settlements = $query->get();
        foreach ($settlements as $settlement) {
            $net = (string) $settlement->amount;
            foreach (BalanceMovement::where('company_id', $item->company_id)->where('employee_id', $item->employee_id)->where('kind', 'annual_debt_refund')
                ->where('metadata->original_movement_id', $settlement->id)->get() as $refund) {
                $net = bcadd($net, (string) $refund->amount, 12);
            }
            $debts[$settlement->id] = ['year' => (int) $settlement->metadata['year'], 'net' => $net];
        }

        return $debts;
    }

    /** Re-run the failed idempotent step. It must now succeed, otherwise the item stays open and nothing changes. */
    private function rerun(BalanceReviewItem $item): string
    {
        $employee = Employee::where('company_id', $item->company_id)->findOrFail($item->employee_id);
        $accounting = app(BalanceAccountingService::class);
        $today = OrgService::today($item->company_id);
        $year = (int) $item->year;
        match ($item->detail['step'] ?? null) {
            'grant' => $accounting->grantDue($employee, $year < (int) substr($today, 0, 4) ? "$year-12-31" : $today),
            'carryover' => $accounting->carryover($employee, $year),
            default => abort(409, 'Unknown step; resolve it through the reconciliation operation.'),
        };

        return 'Step re-run succeeded.';
    }
}
