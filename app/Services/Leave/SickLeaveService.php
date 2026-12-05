<?php

namespace App\Services\Leave;

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\SickLeaveTracker;
use App\Models\User;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use App\Services\Workflow\RequestBalancePostings;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SickLeaveService
{
    public const float POLICY_THRESHOLD_DAYS = 7.00;

    public const float EXCESS_DAY_PENALTY_FRACTION = 0.25;

    /** Exact max(0, $value - $threshold) on decimal strings. */
    private static function bcMax0(string $value, string $threshold): string
    {
        $delta = bcsub($value, $threshold, 12);

        return bccomp($delta, '0', 12) > 0 ? $delta : '0';
    }

    /** Half-up rounding of a non-negative decimal string to two decimals, without leaving exact arithmetic. */
    private static function bcRound2(string $value): string
    {
        if (bccomp($value, '0', 12) < 0) {
            return bcsub('0', self::bcRound2(bcsub('0', $value, 12)), 12);
        }

        return bcadd($value, '0.005', 2);
    }

    /**
     * Process approved sick days, updating the tracker and applying the 0.25-day penalty for excess days.
     */
    public function recordApprovedSickDays(Employee $employee, int $year, string|int|float $approvedDays, ?BalancePolicy $policy = null): array
    {
        $approvedDays = (string) $approvedDays;
        if ($policy) {
            return $this->recordDeferred($employee, $year, $approvedDays, $policy);
        }
        $postings = [];
        $tracker = SickLeaveTracker::lockForUpdate()->firstOrCreate(
            [
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'year' => $year,
            ],
            [
                'policy_threshold_days' => self::POLICY_THRESHOLD_DAYS,
                'used_sick_days' => 0.00,
                'excess_sick_days' => 0.00,
                'total_penalty_deduction_days' => 0.00,
            ]
        );

        $previousUsed = (string) $tracker->used_sick_days;
        $newUsed = bcadd($previousUsed, $approvedDays, 12);
        $tracker->used_sick_days = $newUsed;

        // Earlier requests can be reversed out of order. Preserve each surviving request's recorded charge.
        $threshold = bcadd('0', self::POLICY_THRESHOLD_DAYS, 12);
        $addedExcess = bcsub(self::bcMax0($newUsed, $threshold), self::bcMax0($previousUsed, $threshold), 12);
        if (bccomp($addedExcess, '0', 12) > 0) {
            $priorExcess = (string) $tracker->excess_sick_days;
            $tracker->excess_sick_days = bcadd($priorExcess, $addedExcess, 12);
            $addedPenalty = bcsub(self::bcRound2(bcmul((string) $tracker->excess_sick_days, (string) self::EXCESS_DAY_PENALTY_FRACTION, 12)),
                self::bcRound2(bcmul($priorExcess, (string) self::EXCESS_DAY_PENALTY_FRACTION, 12)), 12);
            $tracker->total_penalty_deduction_days = bcadd((string) $tracker->total_penalty_deduction_days, $addedPenalty, 12);

            if (bccomp($addedPenalty, '0', 12) > 0) {
                $annualAllocation = LeaveAllocation::where('employee_id', $employee->id)
                    ->where('year', $year)
                    ->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))
                    ->lockForUpdate()
                    ->first();
                if ($annualAllocation) {
                    $annualAllocation->used_days = bcadd((string) $annualAllocation->used_days, $addedPenalty, 12);
                    $postings[] = RequestBalancePostings::save($annualAllocation);
                }
            }
        }

        $postings[] = RequestBalancePostings::save($tracker);

        return $postings;
    }

    public function allowance(Employee $employee, int $year, BalancePolicy $policy): string
    {
        abort_unless($employee->hire_date, 422, 'A verified hire date is required.');
        if ($employee->hire_date->year > $year) {
            return '0.000000000000';
        }
        $rate = (string) $policy->rules['sick_annual_days'];
        if ($employee->hire_date->year < $year) {
            return bcadd($rate, '0', 12);
        }
        abort_unless($policy->rules['sick_grant_timing'], 409, 'Confirm sick grant timing before prorating a new hire allowance.');

        return app(AnnualLeaveEntitlementCalculator::class)->prorate($rate, $employee->hire_date->toDateString(), ($year + 1).'-01-01');
    }

    private function recordDeferred(Employee $employee, int $year, string $days, BalancePolicy $policy): array
    {
        return DB::transaction(function () use ($employee, $year, $days, $policy) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $tracker = SickLeaveTracker::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->lockForUpdate()->first();
            abort_if($tracker && ! $tracker->balance_policy_id && bccomp($tracker->used_sick_days, '0', 12) > 0, 409, 'Existing sick usage needs reviewed opening liability attribution.');
            $tracker ??= new SickLeaveTracker(['employee_id' => $employee->id, 'year' => $year, 'used_sick_days' => '0', 'excess_sick_days' => '0', 'total_penalty_deduction_days' => '0']);
            if (! $tracker->balance_policy_id) {
                $tracker->balance_policy_id = $policy->id;
                $tracker->policy_threshold_days = $this->allowance($employee, $year, $policy);
                $tracker->save();
            }
            $original = BalancePolicy::where('company_id', $employee->company_id)->findOrFail($tracker->balance_policy_id);
            abort_unless($original->rules['sick_excess_factor'] === $policy->rules['sick_excess_factor'] && $original->rules['sick_annual_days'] === $policy->rules['sick_annual_days'], 409, 'A changed sick allowance requires a reviewed annual reconciliation.');
            $tracker->used_sick_days = bcadd($tracker->used_sick_days, $days, 12);
            $posting = RequestBalancePostings::save($tracker);
            $this->syncDeferred($tracker);

            return [$posting];
        });
    }

    public function syncDeferred(SickLeaveTracker $tracker, bool $notify = true): void
    {
        if (! $tracker->balance_policy_id) {
            return;
        }
        $policy = BalancePolicy::where('company_id', $tracker->company_id)->findOrFail($tracker->balance_policy_id);
        $excess = bcsub($tracker->used_sick_days, $tracker->policy_threshold_days, 12);
        $tracker->excess_sick_days = bccomp($excess, '0', 12) > 0 ? $excess : '0';
        $tracker->total_penalty_deduction_days = bcround(bcmul($tracker->excess_sick_days, (string) $policy->rules['sick_excess_factor'], 18), 12);
        $tracker->save();
        if (BalanceMovement::where('company_id', $tracker->company_id)->where('kind', 'sick_year_end_settlement')->where('metadata->tracker_id', $tracker->id)->exists()) {
            $this->settleYear(Employee::where('company_id', $tracker->company_id)->findOrFail($tracker->employee_id), $tracker->year, notify: $notify);
        }
    }

    /**
     * D03: evidenced correction of an imported sick settlement that exceeds the recomputed liability.
     * The original import markers stay. One atomic compensating entry reduces the settled marker, and the evidenced split is
     * returned to the annual balance and/or reversed as a payroll obligation. The split is supplied, never inferred.
     */
    public function correctImportedSettlement(Employee $employee, int $year, string $annualRestore, string $payrollReverse, string $evidence, User $actor, bool $confirm = false, ?string $previewFingerprint = null): array
    {
        abort_unless(preg_match('/^\d{1,8}(\.\d{1,12})?$/', $annualRestore) && preg_match('/^\d{1,8}(\.\d{1,12})?$/', $payrollReverse), 422, 'Amounts must be non-negative decimals.');
        abort_unless(mb_strlen(trim($evidence)) >= 10, 422, 'Evidence of the original attribution is required.');

        return DB::transaction(function () use ($employee, $year, $annualRestore, $payrollReverse, $evidence, $actor, $confirm, $previewFingerprint) {
            abort_unless($actor->company_id === $employee->company_id, 403);
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $tracker = SickLeaveTracker::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->lockForUpdate()->firstOrFail();
            $policy = BalancePolicy::where('company_id', $employee->company_id)->findOrFail($tracker->balance_policy_id);
            $settled = '0';
            foreach (BalanceMovement::where('company_id', $employee->company_id)->where('kind', 'opening_sick_settlement')->where('metadata->tracker_id', $tracker->id)->get() as $entry) {
                $settled = bcadd($settled, $entry->amount, 12);
            }
            $excess = bcsub($settled, $tracker->total_penalty_deduction_days, 12);
            $movements = $this->correctionMovements($employee);
            $years = $this->correctionYears($year, $movements);
            $before = $this->correctionSnapshot($employee, $years, $movements);
            $closed = OrgService::today($employee->company_id) > "$year-12-31";
            $state = $this->correctionState($employee, $years, $before, $movements, $closed, $annualRestore, $payrollReverse);
            $fingerprint = substr(hash('sha256', json_encode($state, JSON_THROW_ON_ERROR)), 0, 32);
            if (bccomp($excess, '0', 12) <= 0) {
                return ['preview' => ! $confirm, 'applied' => false, 'reason' => 'nothing_to_correct', 'preview_fingerprint' => $fingerprint];
            }
            // Check the observed state first, including when a new settlement changes the valid split.
            if ($confirm && $closed) {
                abort_unless(is_string($previewFingerprint) && hash_equals($fingerprint, $previewFingerprint), 409,
                    'The sick settlement or the balances it settles changed since this preview. Preview it again before confirming.');
            }
            abort_unless(bccomp(bcadd($annualRestore, $payrollReverse, 12), $excess, 12) === 0, 422, "The evidenced split must equal the over-settled amount ($excess days).");
            if ($confirm) {
                abort_unless($closed, 409, 'Sick liability settles only after the calendar year closes.');
                $marker = $this->applyCorrection($employee, $year, $tracker, $policy, $settled, $excess, $annualRestore, $payrollReverse, $evidence, $actor);
                $after = $this->correctionSnapshot($employee, $years, $this->correctionMovements($employee));

                return ['applied' => true, 'movement_id' => $marker->id, 'annual_restored' => $annualRestore, 'payroll_reversed' => $payrollReverse,
                    'year' => $year, 'carryover_year' => $year + 1, 'consequences' => $this->correctionConsequences($year, $payrollReverse, $before, $after),
                    'affected_years' => $this->affectedYears($before, $after), 'preview_fingerprint' => $fingerprint];
            }

            $blocks = $closed ? [] : ['sick_year_open'];
            $after = [];
            DB::beginTransaction();
            try {
                $this->applyCorrection($employee, $year, $tracker, $policy, $settled, $excess, $annualRestore, $payrollReverse, $evidence, $actor, ! $closed);
                $after = $this->correctionSnapshot($employee, $years, $this->correctionMovements($employee));
            } catch (HttpException $e) {
                $blocks[] = $e->getMessage();
            } finally {
                DB::rollBack();
            }
            $consequences = $this->correctionConsequences($year, $payrollReverse, $before, $after);

            return ['preview' => true, 'applied' => false, 'year' => $year, 'carryover_year' => $year + 1,
                'settled_days' => $settled, 'excess_days' => $excess, 'annual_restore_days' => $annualRestore, 'payroll_reverse_days' => $payrollReverse,
                'penalty_days' => (string) $tracker->total_penalty_deduction_days, 'used_sick_days' => (string) $tracker->used_sick_days,
                'annual' => ['before' => $before[$year]['annual'], 'after' => $consequences['annual'], 'restore_days' => $annualRestore],
                'payroll' => $consequences['payroll'], 'settlement' => $consequences['settlement'],
                'carryover' => ['before' => $before[$year + 1]['annual'], 'after' => $consequences['next_year']],
                'affected_years' => $this->affectedYears($before, $after),
                'closed_year' => $closed, 'blocks' => array_values(array_unique($blocks)), 'can_apply' => $blocks === [], 'preview_fingerprint' => $fingerprint];
        });
    }

    private function correctionMovements(Employee $employee): Collection
    {
        return BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereIn('kind', ['annual_carryover', 'annual_carryover_adjustment', 'opening_sick_settlement', 'sick_year_end_settlement', 'sick_payroll_reversal', 'sick_payroll_obligation'])
            ->orderBy('id')->get(['id', 'kind', 'amount', 'metadata']);
    }

    /** The carryover service can follow consecutive existing source-year postings. */
    private function correctionYears(int $year, Collection $movements): array
    {
        $carryovers = $movements->where('kind', 'annual_carryover')->keyBy('metadata.source_year');
        $last = $year + 1;
        while ($carryovers->has($last - 1) && $carryovers->has($last)) {
            $last++;
        }

        return range($year, $last);
    }

    private function correctionSnapshot(Employee $employee, array $years, Collection $movements): array
    {
        $annualType = LeaveType::where('company_id', $employee->company_id)->accountingCategory('ANNUAL')->value('id');
        $allocations = LeaveAllocation::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->where('leave_type_id', $annualType)->whereIn('year', $years)->get()->keyBy('year');
        $settlements = $movements->where('kind', 'sick_year_end_settlement')->keyBy('metadata.year');
        $payroll = $movements->whereIn('kind', ['sick_payroll_obligation', 'sick_payroll_reversal'])->groupBy('metadata.year');

        $snapshot = [];
        foreach ($years as $year) {
            $annual = $allocations->get($year);
            $settlement = $settlements->get($year);
            $snapshot[$year] = [
                'annual' => $annual ? $annual->only(['id', 'allocated_days', 'used_days', 'pending_days', 'carried_over_days', 'converted_from_compensatory_days'])
                    + ['remaining_days' => $annual->remainingExact()] : null,
                'settlement' => $settlement ? array_intersect_key($settlement->metadata, array_flip(['revision', 'annual_amount', 'payroll_amount', 'liability'])) : null,
                'payroll_days' => $payroll->get($year, collect())->reduce(fn (string $total, BalanceMovement $movement) => bcadd($total, $movement->amount, 12), '0.000000000000'),
            ];
        }

        return $snapshot;
    }

    /** Capture the posting dependencies while the company and employee locks are held. */
    private function correctionState(Employee $employee, array $years, array $snapshot, Collection $movements, bool $closed, string $annualRestore, string $payrollReverse): array
    {
        $trackers = SickLeaveTracker::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereIn('year', $years)
            ->orderBy('year')->get(['id', 'year', 'balance_policy_id', 'used_sick_days', 'policy_threshold_days', 'total_penalty_deduction_days']);
        $trackerPolicies = BalancePolicy::where('company_id', $employee->company_id)->whereIn('id', $trackers->pluck('balance_policy_id')->filter())
            ->orderBy('id')->get(['id', 'rules']);
        $policies = app(BalancePolicyService::class);
        $destinations = [];
        foreach (array_slice($years, 1) as $year) {
            $version = $policies->resolve($employee->company_id, "$year-01-01");
            $destinations[$year] = $version ? [$version->id, $version->rules['annual_carry_limit_days'], $version->rules['annual_carry_expiry_months']] : null;
        }
        $reviews = BalanceReviewItem::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereIn('year', $years)
            ->where('kind', 'legacy_sick_settlement_correction')->orderBy('id')->get(['id', 'year', 'status']);
        $trackerIds = $trackers->pluck('id')->all();
        $ledger = $movements->filter(fn (BalanceMovement $movement) => in_array((int) ($movement->metadata['year'] ?? $movement->metadata['source_year'] ?? 0), $years, true)
            || in_array((int) ($movement->metadata['tracker_id'] ?? 0), $trackerIds, true));

        return [
            'company' => $employee->company_id, 'employee' => $employee->id, 'closed' => $closed, 'split' => [$annualRestore, $payrollReverse],
            'balances' => $snapshot, 'ledger' => $ledger->values(), 'trackers' => $trackers, 'tracker_policies' => $trackerPolicies,
            'destination_policies' => $destinations, 'reviews' => $reviews,
        ];
    }

    private function affectedYears(array $before, array $after): array
    {
        $rows = [];
        foreach ($before as $year => $original) {
            if (! isset($after[$year])) {
                continue;
            }
            $updated = $after[$year];
            $rows[] = ['year' => $year,
                'annual' => ['before' => $original['annual'], 'after' => $updated['annual']],
                'payroll' => ['period' => "$year-12", 'before' => $original['payroll_days'], 'after' => $updated['payroll_days'],
                    'posted_days' => bcsub($updated['payroll_days'], $original['payroll_days'], 12)],
                'settlement' => ['before' => $original['settlement'], 'after' => $updated['settlement']]];
        }

        return $rows;
    }

    private function correctionConsequences(int $year, string $payrollReverse, array $before, array $after): array
    {
        $target = $after[$year] ?? null;

        return [
            'annual' => $target['annual'] ?? null,
            'next_year' => $after[$year + 1]['annual'] ?? null,
            'payroll' => $target ? ['period' => "$year-12", 'reversed_days' => $payrollReverse,
                'settlement_obligation_days' => (string) ($target['settlement']['payroll_amount'] ?? '0'),
                'posted_days' => bcsub($target['payroll_days'], $before[$year]['payroll_days'], 12)] : null,
            'settlement' => $target['settlement'] ?? null,
        ];
    }

    /** The same posting path serves confirmation and preview inside a rolled-back savepoint. */
    private function applyCorrection(Employee $employee, int $year, SickLeaveTracker $tracker, BalancePolicy $policy, string $settled, string $excess,
        string $annualRestore, string $payrollReverse, string $evidence, User $actor, bool $projectOpenYear = false): BalanceMovement
    {
        $key = "sick-opening-correct:{$tracker->id}:".substr(hash('sha256', $settled.'|'.$annualRestore.'|'.$payrollReverse), 0, 24);
        $metadata = ['tracker_id' => $tracker->id, 'year' => $year, 'correction' => true, 'annual_restored' => $annualRestore, 'payroll_reversed' => $payrollReverse, 'evidence' => $evidence];
        $marker = BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy->id, 'source_key' => $key, 'kind' => 'opening_sick_settlement', 'bucket' => 'sick', 'unit' => 'days', 'amount' => bcsub('0', $excess, 12),
            'effective_date' => "$year-12-31", 'created_by' => $actor->id, 'reason' => 'Evidenced correction of imported sick settlement', 'metadata' => $metadata]);
        if (bccomp($annualRestore, '0', 12) > 0) {
            app(BalanceAccountingService::class)->postAnnual($employee, $year, 'used_days', bcsub('0', $annualRestore, 12), $key.':annual', 'sick_settlement_reversal', "$year-12-31", $policy, ['correction_of' => $marker->id, 'tracker_id' => $tracker->id], $actor, 'Evidenced correction of imported sick settlement', notify: false);
        }
        if (bccomp($payrollReverse, '0', 12) > 0) {
            app(BalanceObligationService::class)->post($employee, $key.':payroll', 'sick_payroll_reversal', 'deduction', 'days', bcsub('0', $payrollReverse, 12), "$year-12-31", ['year' => $year, 'tracker_id' => $tracker->id, 'correction_of' => $marker->id], $policy, $actor, 'Evidenced correction of imported sick settlement');
        }
        BalanceReviewItem::resolveKey($employee->company_id, "sick-opening:{$tracker->id}", $actor->id, 'Corrected with evidence: movement '.$marker->id);
        app(AuditLogger::class)->record('balance.sick_settlement_corrected', $marker, null, ['employee_uuid' => $employee->uuid, 'year' => $year, 'annual_restored' => $annualRestore, 'payroll_reversed' => $payrollReverse], $actor, $evidence);
        $this->settleYear($employee, $year, notify: false, final: $projectOpenYear);

        return $marker;
    }

    /** Reconcile a closed year through compensating entries, retaining each original settlement. */
    /** Durable, deduplicated review item for an imported settlement that exceeds the recomputed liability. */
    public function recordLegacyCorrectionItem(Employee $employee, int $year): void
    {
        $tracker = SickLeaveTracker::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->first();
        if (! $tracker || ! $tracker->balance_policy_id) {
            return;
        }
        $settled = '0';
        foreach (BalanceMovement::where('company_id', $employee->company_id)->where('kind', 'opening_sick_settlement')->where('metadata->tracker_id', $tracker->id)->get() as $entry) {
            $settled = bcadd($settled, $entry->amount, 12);
        }
        if (bccomp(bcsub($tracker->total_penalty_deduction_days, $settled, 12), '0', 12) < 0) {
            BalanceReviewItem::raise($employee->company_id, 'legacy_sick_settlement_correction', "sick-opening:{$tracker->id}", ['year' => $year, 'tracker_id' => $tracker->id], $employee->id, $year, $tracker->balance_policy_id);
        }
    }

    public function settleYear(Employee $employee, int $year, bool $notify = true, bool $final = false): ?BalanceMovement
    {
        return DB::transaction(function () use ($employee, $year, $notify, $final) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $tracker = SickLeaveTracker::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->lockForUpdate()->first();
            if (! $tracker || ! $tracker->balance_policy_id) {
                return null;
            }
            // D15: a confirmed final service date settles that year at once, on the pro-rated entitlement; otherwise only a closed year settles.
            abort_unless($final || OrgService::today($employee->company_id) > "$year-12-31", 409, 'Sick liability settles only after the calendar year closes.');
            $policy = BalancePolicy::where('company_id', $employee->company_id)->findOrFail($tracker->balance_policy_id);
            $openingSettled = '0';
            foreach (BalanceMovement::where('company_id', $employee->company_id)->where('kind', 'opening_sick_settlement')->where('metadata->tracker_id', $tracker->id)->get() as $entry) {
                $openingSettled = bcadd($openingSettled, $entry->amount, 12);
            }
            $liability = bcsub($tracker->total_penalty_deduction_days, $openingSettled, 12);
            if (bccomp($liability, '0', 12) < 0) {
                // D03/F4: imported settled liability exceeds the recomputed liability and its annual/payroll split is unknown.
                // Do not invent a split and do not halt the employee: record an actionable item and leave this year's settlement pending.
                BalanceReviewItem::raise($employee->company_id, 'legacy_sick_settlement_correction', "sick-opening:{$tracker->id}", ['year' => $year, 'tracker_id' => $tracker->id], $employee->id, $year, $policy->id);

                return null;
            }
            abort_unless($policy->rules['sick_settlement_order'] === 'before_carryover' || bccomp($liability, '0', 12) === 0, 409, 'Confirm year-end sick settlement order.');
            $last = BalanceMovement::where('company_id', $employee->company_id)->where('kind', 'sick_year_end_settlement')->where('metadata->tracker_id', $tracker->id)->orderByDesc('id')->first();
            $accounting = app(BalanceAccountingService::class);
            $annual = $accounting->allocation($employee, $year);
            $basis = bcadd($annual->remainingExact(), $last?->metadata['annual_amount'] ?? '0', 12);
            $basis = bccomp($basis, '0', 12) > 0 ? $basis : '0';
            $funded = bccomp($basis, $liability, 12) < 0 ? $basis : $liability;
            $revision = substr(hash('sha256', implode('|', [$tracker->used_sick_days, $tracker->policy_threshold_days, $liability, $funded])), 0, 24);
            $key = "sick-settle:{$tracker->id}:$revision";
            if ($last && $last->metadata['revision'] === $revision) {
                return $last;
            }
            // Include predecessor identity so a correction back to an earlier total is a new compensating event.
            $key .= ':'.($last?->id ?? 0);
            $obligations = app(BalanceObligationService::class);
            $metadata = ['year' => $year, 'tracker_id' => $tracker->id, 'payroll_period' => "$year-12"];
            if ($last) {
                $accounting->postAnnual($employee, $year, 'used_days', bcsub('0', $last->metadata['annual_amount'], 12), $key.':restore', 'sick_settlement_reversal', "$year-12-31", $policy, ['original_movement_id' => $last->id]);
                $obligations->post($employee, $key.':payroll-reverse', 'sick_payroll_reversal', 'deduction', 'days', bcsub('0', $last->metadata['payroll_amount'], 12), "$year-12-31", $metadata + ['original_movement_id' => $last->id], $policy);
            }
            $annual = $accounting->allocation($employee, $year);
            $available = $annual->remainingExact();
            if (bccomp($available, '0', 12) < 0) {
                $available = '0';
            }
            $debit = bccomp($available, $liability, 12) < 0 ? $available : $liability;
            $payroll = bcsub($liability, $debit, 12);
            $accounting->postAnnual($employee, $year, 'used_days', $debit, $key.':annual', 'sick_annual_settlement', "$year-12-31", $policy, $metadata);
            $obligations->post($employee, $key.':payroll', 'sick_payroll_obligation', 'deduction', 'days', $payroll, "$year-12-31", $metadata, $policy);
            $marker = $accounting->postAnnual($employee, $year, 'allocated_days', '0', $key, 'sick_year_end_settlement', "$year-12-31", $policy,
                $metadata + ['revision' => $revision, 'annual_amount' => $debit, 'payroll_amount' => $payroll, 'liability' => $liability, 'annual_basis' => $basis], notify: $notify);
            if (BalanceMovement::where('company_id', $employee->company_id)->where('kind', 'annual_carryover')->where('metadata->source_year', $year)->where('employee_id', $employee->id)->exists()) {
                $accounting->carryover($employee, $year, notify: $notify);
            }

            return $marker;
        });
    }
}
