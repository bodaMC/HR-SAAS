<?php

namespace App\Services\Leave;

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\CasualLeaveTracker;
use App\Models\Company;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\EmployeeStatusInterval;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\SickLeaveTracker;
use App\Models\User;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use App\Services\Notification\WorkflowNotificationService;
use App\Services\Workflow\RequestBalancePostings;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use App\WorkPolicies\WorkPolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BalanceAccountingService
{
    public const ANNUAL_ADJUSTMENT_AMOUNT = 'regex:/^-?\d{1,8}(\.\d{1,12})?$/';

    public function __construct(private AnnualLeaveEntitlementCalculator $calculator, private BalancePolicyService $policies, private WorkPolicyService $work, private AuditLogger $audit) {}

    public function allocation(Employee $employee, int $year): LeaveAllocation
    {
        abort_unless(app(TenantContext::class)->id() === $employee->company_id, 403);
        $type = LeaveType::where('company_id', $employee->company_id)->accountingCategory('ANNUAL')->firstOrFail();

        return LeaveAllocation::firstOrCreate(['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year], [
            'allocated_days' => '0', 'carried_over_days' => '0', 'used_days' => '0', 'pending_days' => '0', 'converted_from_compensatory_days' => '0',
        ]);
    }

    /**
     * R11 (owner decision, option C): evidence text is normalized before it is compared or stored, so case, spacing,
     * punctuation and invisible characters cannot make one event look like another. Different text is never proof of a
     * different event; a second same-day claim with different evidence is held for explicit HR verification instead.
     */
    public static function normalizeEvidence(?string $evidence): ?string
    {
        if ($evidence === null) {
            return null;
        }
        $text = preg_replace('/[\x{200B}-\x{200F}\x{2060}\x{FEFF}\x{00AD}]/u', '', $evidence) ?? $evidence;
        $text = mb_strtolower(\Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text);
        $text = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '');

        return $text === '' ? null : $text;
    }

    /** A claim without evidence is ambiguous and blocks; otherwise only the same normalized evidence is the same event. */
    private function sameEventAlreadyClaimed(Employee $employee, LeaveType $type, string $eventDate, ?string $evidenceReference): bool
    {
        $mine = self::normalizeEvidence($evidenceReference);
        foreach (LeaveRequest::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('leave_type_id', $type->id)
            ->where('special_event_date', $eventDate)->whereIn('status', ['pending', 'approved'])->pluck('evidence_reference') as $existing) {
            $theirs = self::normalizeEvidence($existing);
            if ($mine === null || $theirs === null || $mine === $theirs) {
                return true;
            }
        }

        return false;
    }

    /** Used by preview and submission; reads only and never creates an allocation. */
    public function leavePreview(Employee $employee, LeaveType $type, string $from, string $to, ?string $eventDate = null, ?string $evidenceReference = null): ?array
    {
        $policy = $this->policies->resolve($employee->company_id, $from);
        if (! $policy) {
            abort_if($this->policies->requiresPolicy($employee->company_id, $from), 409, 'An effective balance policy is required after cutover.');

            return null;
        }
        abort_unless($type->company_id === $employee->company_id, 404);
        // D12: chargeable days are computed over the whole request, then allocated to each calendar year.
        $byYear = app(LeaveDayCalculator::class)->daysByYear($type, $from, $to, $employee->company, $employee);
        $days = (float) array_sum(array_map('floatval', $byYear));
        $rules = $policy->rules;
        $warnings = [];
        $blocked = [];
        foreach (array_keys($byYear) as $y) {
            if ($y !== (int) substr($from, 0, 4) && ! $this->policies->resolve($employee->company_id, "$y-01-01") && $this->policies->requiresPolicy($employee->company_id, "$y-01-01")) {
                $blocked[] = ['code' => 'policy_required_for_year', 'year' => $y];
            }
        }
        if ($type->special_event_key) {
            if (! $eventDate) {
                $blocked[] = ['code' => 'special_event_date_required'];
            } elseif ($this->sameEventAlreadyClaimed($employee, $type, $eventDate, $evidenceReference)) {
                $blocked[] = ['code' => 'special_event_already_claimed'];
            }
            if ($type->special_event_key === 'child_birth' && $eventDate && ! in_array($eventDate, [$from, CarbonImmutable::parse($from)->subDay()->toDateString()], true)) {
                $blocked[] = ['code' => 'birth_event_date_invalid'];
            }
            $grant = $rules['special_grants'][$type->special_event_key] ?? 0;
            if ($grant <= 0 || $days > $grant) {
                $blocked[] = ['code' => 'special_grant_exceeded'];
            }
        }
        $check = function (string $code, string $mode, array $detail = []) use (&$warnings, &$blocked) {
            if ($mode === 'strict') {
                $blocked[] = ['code' => $code] + $detail;
            } elseif ($mode === 'warning') {
                $warnings[] = ['code' => $code] + $detail;
            }
        };
        $code = $type->accountingCode();
        if (in_array($code, ['ANNUAL', 'CASUAL', 'SICK'], true) || $type->special_event_key) {
            $basis = $this->work->effectiveFor($employee->company_id, $employee->id, $from)['payment_basis'];
            if (! in_array($basis, $rules['eligible_payment_bases'], true)) {
                $blocked[] = ['code' => 'payment_basis_ineligible'];
            }
            $transitions = DB::table('employee_work_settings')->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('effective_from', '>', $from)->where('effective_from', '<=', $to)->get();
            if ($transitions->contains(fn ($setting) => ! in_array($setting->payment_basis, $rules['eligible_payment_bases'], true))) {
                $blocked[] = ['code' => 'payment_basis_transition_requires_review'];
            }
            // D10: the leave dates decide, never the submission date. Any requested day inside the early-service window triggers the configured action.
            if (in_array($code, ['ANNUAL', 'CASUAL'], true) && $employee->hire_date && $from < CarbonImmutable::parse($employee->hire_date)->addMonthsNoOverflow((int) $rules['early_service_months'])->toDateString()) {
                $check('early_service', $rules['early_service_mode']);
            }
        }
        $annual = ! $type->special_event_key && (in_array($code, ['ANNUAL', 'CASUAL'], true) || $type->deducts_from_annual_balance);
        foreach ($byYear as $y => $yearDays) {
            // Each calendar year is checked against its own allocation, tracker and the policy effective at its start.
            $yearRules = $y === (int) substr($from, 0, 4) ? $rules : ($this->policies->resolve($employee->company_id, "$y-01-01")?->rules ?? $rules);
            $yearDays = (string) (float) $yearDays;
            $allocation = $annual ? LeaveAllocation::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $y)->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))->first() : null;
            if ($annual && bccomp($yearDays, $allocation?->remainingExact() ?? '0', 12) > 0) {
                $detail = ['remaining' => $allocation?->remainingExact() ?? '0', 'requested' => $yearDays];
                $today = OrgService::today($employee->company_id);
                if ($employee->hire_date && $y > (int) substr($today, 0, 4)) {
                    $segmentFrom = max($from, "$y-01-01");
                    $grants = array_values(array_filter($this->futureGrants($employee, (int) $y, $today), fn ($grant) => $grant['from'] <= $segmentFrom));
                    $projected = $detail['remaining'];
                    foreach ($grants as $grant) {
                        if ($grant['amount'] === null || ($grant['requires_review'] ?? false)) {
                            $projected = null;
                            break;
                        }
                        $projected = bcadd($projected, $grant['amount'], 12);
                    }
                    $detail += ['future_grants' => $grants, 'projected_remaining' => $projected === null ? null : bcsub($projected, $yearDays, 12)];
                }
                $check('insufficient_annual', $yearRules['insufficient_annual_mode'], $detail + (count($byYear) > 1 ? ['year' => $y] : []));
            }
            if ($code === 'CASUAL') {
                $tracker = CasualLeaveTracker::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $y)->first();
                $total = bcadd(bcadd((string) ($tracker?->used_quota_days ?? '0'), (string) ($tracker?->pending_quota_days ?? '0'), 12), $yearDays, 12);
                if (bccomp($total, (string) $yearRules['casual_cap_days'], 12) > 0) {
                    $check('casual_limit', $yearRules['casual_cap_mode'], ['usage' => $total, 'cap' => $yearRules['casual_cap_days'], 'previous_exceptions' => LeaveRequest::where('employee_id', $employee->id)->where('status', 'approved')->whereJsonContains('policy_exceptions', ['code' => 'casual_limit'])->count()] + (count($byYear) > 1 ? ['year' => $y] : []));
                }
            }
        }
        if ($code === 'CASUAL') {
            foreach ([[$from, -1], [$to, 1]] as [$date, $direction]) {
                $day = CarbonImmutable::parse($date);
                for ($i = 0; $i < 366; $i++) {
                    $day = $day->addDays($direction);
                    $context = $this->work->effectiveFor($employee->company_id, $employee->id, $day->toDateString());
                    if ($context['is_public_holiday']) {
                        $check('holiday_adjacency', $rules['holiday_adjacency_mode']);
                        break;
                    }
                    if ($context['is_working_day']) {
                        break;
                    }
                }
            }
        }

        return ['balance_policy_id' => $policy->id, 'deducted_days' => $days, 'by_year' => $byYear, 'warnings' => $warnings, 'blocked' => $blocked];
    }

    /** Journal and authoritative allocation change are one transaction, serialized by employee. */
    public function postAnnual(Employee $employee, int $year, string $field, string $amount, string $key, string $kind, string $date, ?BalancePolicy $policy = null, array $metadata = [], ?User $actor = null, ?string $reason = null, ?string $from = null, ?string $to = null, bool $notify = true): BalanceMovement
    {
        abort_unless(in_array($field, ['allocated_days', 'carried_over_days', 'used_days', 'pending_days'], true), 422);
        abort_unless(app(TenantContext::class)->id() === $employee->company_id && (! $policy || $policy->company_id === $employee->company_id) && (! $actor || $actor->company_id === $employee->company_id), 403);

        return DB::transaction(function () use ($employee, $year, $field, $amount, $key, $kind, $date, $policy, $metadata, $actor, $reason, $from, $to, $notify) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $amount = bcround($amount, 12);
            $prior = BalanceMovement::where('company_id', $employee->company_id)->where('source_key', $key)->first();
            if ($prior) {
                abort_unless($prior->employee_id === $employee->id && $prior->kind === $kind && $prior->metadata['field'] === $field
                    && $prior->effective_date->toDateString() === $date && $prior->metadata['year'] === $year
                    && $prior->covered_from?->toDateString() === $from && $prior->covered_to?->toDateString() === $to
                    && bccomp($prior->amount, in_array($field, ['used_days', 'pending_days'], true) ? bcsub('0', $amount, 12) : $amount, 12) === 0, 409, 'An idempotency key already describes a different operation.');
                foreach ($metadata as $name => $value) {
                    abort_unless(($prior->metadata[$name] ?? null) === $value, 409, 'The original posting explanation cannot be changed by a retry.');
                }

                return $prior;
            }
            $row = $this->allocation($employee, $year);
            $row = LeaveAllocation::whereKey($row->id)->lockForUpdate()->firstOrFail();
            $before = (string) $row->$field;
            $row->$field = bcadd($before, $amount, 12);
            abort_if(in_array($field, ['used_days', 'pending_days'], true) && bccomp($row->$field, '0', 12) < 0, 409, 'A correction cannot erase unrelated consumption.');
            $row->save();
            $movement = BalanceMovement::create(['employee_id' => $employee->id, 'leave_allocation_id' => $row->id, 'balance_policy_id' => $policy?->id,
                'source_key' => $key, 'kind' => $kind, 'bucket' => 'annual', 'unit' => 'days', 'amount' => in_array($field, ['used_days', 'pending_days'], true) ? bcsub('0', $amount, 12) : $amount,
                'effective_date' => $date, 'covered_from' => $from, 'covered_to' => $to, 'created_by' => $actor?->id, 'reason' => $reason,
                'metadata' => $metadata + ['field' => $field, 'counter_before' => $before, 'counter_after' => $row->$field, 'year' => $year]]);
            $this->audit->log('balance.'.$kind, $movement, ['counter' => $before], ['counter' => $row->$field, 'movement_id' => $movement->id], $actor, $reason)
                ?? throw new \RuntimeException('Balance changes require an audit record.');
            if ($notify) {
                app(WorkflowNotificationService::class)->notifyBalanceMovement($movement);
            }

            return $movement;
        });
    }

    /** Commit a supported annual entitlement adjustment and its dependent reconciliation together. */
    public function adjustAnnual(Employee $employee, User $actor, int $year, string $amount, string $date, BalancePolicy $policy, string $key, string $reason, array $metadata = [], ?string $from = null, ?string $to = null): BalanceMovement
    {
        return DB::transaction(function () use ($employee, $actor, $year, $amount, $date, $policy, $key, $reason, $metadata, $from, $to) {
            $movement = $this->postAnnual($employee, $year, 'allocated_days', $amount, $key, 'manual_adjustment', $date, $policy, $metadata, $actor, $reason, $from, $to);
            $this->reconcileClosedYear($employee, $year, notify: false);

            return $movement;
        });
    }

    /** Explicit catch-up for due segments only; never issue the anniversary segment early. */
    public function grantDue(Employee $employee, string $asOf): array
    {
        return DB::transaction(function () use ($employee, $asOf) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $policy = $this->policies->resolve($employee->company_id, $asOf);
            if (! $policy || $employee->hire_date?->toDateString() > $asOf) {
                abort_if(! $policy && $this->policies->requiresPolicy($employee->company_id, $asOf), 409, 'Resolve the policy coverage gap after cutover.');

                return [];
            }
            $basis = $this->work->effectiveFor($employee->company_id, $employee->id, $asOf)['payment_basis'];
            if (! in_array($basis, $policy->rules['eligible_payment_bases'], true)) {
                $review = $this->reconcileRates($employee, $asOf);
                abort_if($review['rows'] !== [] || $review['blocked'] !== [], 409, 'Review the existing advance after a payment-basis transition.');

                return [];
            }
            $year = CarbonImmutable::parse($asOf)->year;
            $existing = LeaveAllocation::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))->first();
            abort_if($existing && bccomp($existing->allocated_days, '0', 12) !== 0 && ! BalanceMovement::where('employee_id', $employee->id)->where('leave_allocation_id', $existing->id)->whereIn('kind', ['annual_grant', 'opening_balance'])->exists(), 409, 'An existing allocation requires a reviewed opening coverage before automatic grants.');
            $posted = [];
            $qualification = $this->activeQualification($employee);
            $qualifiedFrom = $qualification && $qualification->effective_date->toDateString() <= $asOf ? $qualification->effective_date->toDateString() : null;
            // R04: a missed run must recover every due span of the year, including spans governed by an earlier
            // policy version, not only the version in force on the as-of date. Coverage subtraction below keeps
            // already-posted spans from being granted twice.
            $versions = $this->policies->effectiveVersions($employee->company_id, "$year-01-01", $asOf);
            if ($versions->isEmpty()) {
                $versions = collect([$policy]);
            }
            foreach ($versions as $version) {
                foreach ($this->calculator->segments($employee, $year, $version->rules, $version->effective_from->toDateString(), $version->effective_to?->toDateString(), $qualifiedFrom) as $segment) {
                    if ($segment['from'] > $asOf) {
                        continue;
                    }
                    $to = CarbonImmutable::parse($segment['until'])->subDay()->toDateString();
                    $coverage = BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereIn('kind', ['annual_grant', 'opening_balance'])
                        ->where('covered_from', '<=', $to)->where('covered_to', '>=', $segment['from'])->orderBy('covered_from')->get();
                    $gaps = [[$segment['from'], $segment['until']]];
                    foreach ($coverage as $covered) {
                        $start = $covered->covered_from->toDateString();
                        $until = CarbonImmutable::parse($covered->covered_to)->addDay()->toDateString();
                        $next = [];
                        foreach ($gaps as [$gapFrom, $gapUntil]) {
                            if ($until <= $gapFrom || $start >= $gapUntil) {
                                $next[] = [$gapFrom, $gapUntil];

                                continue;
                            }
                            if ($gapFrom < $start) {
                                $next[] = [$gapFrom, $start];
                            }
                            if ($until < $gapUntil) {
                                $next[] = [$until, $gapUntil];
                            }
                        }
                        $gaps = $next;
                    }
                    $eligibleGaps = [];
                    foreach ($gaps as [$start,$end]) {
                        $boundaries = [$start, $end];
                        foreach (DB::table('employee_work_settings')->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('effective_from', '<', $end)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $start))->get(['effective_from', 'effective_to']) as $setting) {
                            foreach ([$setting->effective_from, $setting->effective_to ? CarbonImmutable::parse($setting->effective_to)->addDay()->toDateString() : null] as $boundary) {
                                if ($boundary && $boundary > $start && $boundary < $end) {
                                    $boundaries[] = $boundary;
                                }
                            }
                        }
                        $spans = $this->nonEarningSpans($employee, $version->rules, $start, $end);
                        $boundaries = array_merge($boundaries, $this->spanBoundaries($spans, $start, $end));
                        $boundaries = array_values(array_unique($boundaries));
                        sort($boundaries);
                        for ($i = 0; $i < count($boundaries) - 1; $i++) {
                            if (in_array($this->work->effectiveFor($employee->company_id, $employee->id, $boundaries[$i])['payment_basis'], $version->rules['eligible_payment_bases'], true) && ! $this->inSpans($spans, $boundaries[$i])) {
                                $eligibleGaps[] = [$boundaries[$i], $boundaries[$i + 1]];
                            }
                        }
                    }
                    foreach ($eligibleGaps as [$gapFrom, $gapUntil]) {
                        if ($gapFrom > $asOf) {
                            continue;
                        }
                        $gapTo = CarbonImmutable::parse($gapUntil)->subDay()->toDateString();
                        $posted[] = $this->postAnnual($employee, $year, 'allocated_days', $this->calculator->prorate($segment['rate'], $gapFrom, $gapUntil), "annual:{$employee->id}:$gapFrom:$gapTo", 'annual_grant', $gapFrom, $version,
                            ['annual_rate' => $segment['rate'], 'proration' => 'calendar_month_fractions', 'storage_scale' => 12], from: $gapFrom, to: $gapTo);
                    }
                }
            }
            if ($qualification && $qualifiedFrom !== null && $qualifiedFrom <= $asOf) {
                $grants = BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('kind', 'annual_grant')->where('covered_to', '>=', $qualifiedFrom)->where('covered_from', '<=', $asOf)->get();
                foreach ($grants as $grant) {
                    if (BalanceMovement::where('employee_id', $employee->id)->where('kind', 'qualification_adjustment')->where('metadata->original_grant_id', $grant->id)->where('metadata->qualification_id', $qualification->id)->exists()) {
                        continue;
                    }
                    $from = max($qualifiedFrom, $grant->covered_from->toDateString());
                    $until = CarbonImmutable::parse($grant->covered_to)->addDay()->toDateString();
                    $qualifiedPolicy = $this->policies->resolve($employee->company_id, $from);
                    if (! $qualifiedPolicy) {
                        continue;
                    }
                    $adjustments = BalanceMovement::where('employee_id', $employee->id)->whereIn('kind', ['qualification_adjustment', 'policy_rate_adjustment'])->where('metadata->original_grant_id', $grant->id)->get();
                    $boundaries = [$from, $until];
                    foreach ($adjustments as $entry) {
                        foreach ([$entry->covered_from->toDateString(), $entry->covered_to->copy()->addDay()->toDateString()] as $boundary) {
                            if ($boundary > $from && $boundary < $until) {
                                $boundaries[] = $boundary;
                            }
                        }
                    }
                    foreach (BalancePolicy::where('company_id', $employee->company_id)->whereNull('cancelled_at')->whereBetween('effective_from', [$from, $until])->pluck('effective_from') as $boundary) {
                        $boundary = CarbonImmutable::parse($boundary)->toDateString();
                        if ($boundary > $from && $boundary < $until) {
                            $boundaries[] = $boundary;
                        }
                    }
                    $boundaries = array_values(array_unique($boundaries));
                    sort($boundaries);
                    for ($i = 0; $i < count($boundaries) - 1; $i++) {
                        [$start,$end] = [$boundaries[$i], $boundaries[$i + 1]];
                        $effective = $this->policies->resolve($employee->company_id, $start);
                        if (! $effective || $effective->id !== $qualifiedPolicy->id || ! in_array($this->work->effectiveFor($employee->company_id, $employee->id, $start)['payment_basis'], $effective->rules['eligible_payment_bases'], true)) {
                            continue;
                        }
                        $priorRate = (string) $grant->metadata['annual_rate'];
                        foreach ($adjustments as $entry) {
                            if ($entry->covered_from->toDateString() <= $start && $entry->covered_to->toDateString() >= $start) {
                                $priorRate = bcadd($priorRate, bcsub((string) $entry->metadata['new_rate'], (string) $entry->metadata['prior_rate'], 12), 12);
                            }
                        }
                        $rate = (string) $effective->rules['annual_qualified_days'];
                        $difference = bcsub($rate, $priorRate, 12);
                        if (bccomp($difference, '0', 12) <= 0) {
                            continue;
                        }
                        $to = CarbonImmutable::parse($end)->subDay()->toDateString();
                        $posted[] = $this->postAnnual($employee, $grant->metadata['year'], 'allocated_days', $this->calculator->prorate($difference, $start, $end), "qualify:{$qualification->id}:{$grant->id}:$start:$to", 'qualification_adjustment', $start, $effective,
                            ['original_grant_id' => $grant->id, 'qualification_id' => $qualification->id, 'prior_rate' => $priorRate, 'new_rate' => $rate], from: $start, to: $to);
                    }
                }
            }
            $review = $this->reconcileRates($employee, $asOf);
            abort_if($review['rows'] !== [] || $review['blocked'] !== [], 409, 'Review effective policy rate differences before processing further grants.');
            CasualLeaveTracker::firstOrCreate(['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'year' => $year], ['max_quota_days' => $policy->rules['casual_cap_days']]);
            if ($employee->hire_date && ($employee->hire_date->year < $year || $policy->rules['sick_grant_timing'])) {
                SickLeaveTracker::firstOrCreate(['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'year' => $year], ['balance_policy_id' => $policy->id, 'policy_threshold_days' => app(SickLeaveService::class)->allowance($employee, $year, $policy)]);
            }

            return $posted;
        });
    }

    /** Preview changed advance grants; original consumption and request policy snapshots are never rewritten. */
    public function reconcileRates(Employee $employee, string $asOf, bool $confirm = false, ?User $actor = null, ?string $reason = null): array
    {
        return DB::transaction(function () use ($employee, $asOf, $confirm, $actor, $reason) {
            if ($confirm) {
                abort_unless($actor && mb_strlen(trim($reason ?? '')) >= 5, 422);
                $actor = $this->policies->authorize($actor, 'balances.manage', true);
                abort_unless($employee->company_id === $actor->company_id, 404);
            }
            abort_unless(app(TenantContext::class)->id() === $employee->company_id, 403);
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $year = (int) substr($asOf, 0, 4);
            $rows = [];
            $blocked = [];
            $versions = BalancePolicy::where('company_id', $employee->company_id)->whereNull('cancelled_at')->where('effective_from', '<=', "$year-12-31")->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', "$year-01-01"))->orderBy('effective_from')->get();
            $qualified = $this->activeQualification($employee)?->effective_date->toDateString();
            if ($qualified && $qualified > $asOf) {
                $qualified = null;
            }
            foreach (BalanceMovement::where('employee_id', $employee->id)->where('kind', 'opening_balance')->where('metadata->year', $year)->get() as $opening) {
                if ($versions->contains(fn ($p) => $p->id !== $opening->balance_policy_id && $p->effective_from->toDateString() <= $asOf && $p->effective_from->toDateString() <= $opening->covered_to?->toDateString() && (! $p->effective_to || $p->effective_to->toDateString() >= $opening->covered_from?->toDateString()))) {
                    $blocked[] = 'opening_entitlement_rate_requires_review';
                }
            }
            if (BalanceMovement::where('employee_id', $employee->id)->where('kind', 'end_service_marker')->where('metadata->year', $year)->exists()) {
                $blocked[] = 'termination_already_accounted';
            }
            foreach (BalanceMovement::where('employee_id', $employee->id)->where('kind', 'annual_grant')->where('metadata->year', $year)->get() as $grant) {
                $adjustments = BalanceMovement::where('employee_id', $employee->id)->whereIn('kind', ['qualification_adjustment', 'policy_rate_adjustment'])->where('metadata->original_grant_id', $grant->id)->get();
                $workSettings = DB::table('employee_work_settings')->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('effective_from', '<=', $grant->covered_to)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $grant->covered_from))->get(['effective_from', 'effective_to']);
                foreach ($versions as $version) {
                    foreach ($this->calculator->segments($employee, $year, $version->rules, $version->effective_from->toDateString(), $version->effective_to?->toDateString(), $qualified) as $segment) {
                        $from = max($segment['from'], $grant->covered_from->toDateString());
                        $until = min($segment['until'], $grant->covered_to->copy()->addDay()->toDateString());
                        if ($from >= $until || $from > $asOf) {
                            continue;
                        }
                        $boundaries = [$from, $until];
                        foreach ($adjustments as $entry) {
                            foreach ([$entry->covered_from->toDateString(), $entry->covered_to->copy()->addDay()->toDateString()] as $boundary) {
                                if ($boundary > $from && $boundary < $until) {
                                    $boundaries[] = $boundary;
                                }
                            }
                        }
                        $boundaries = array_values(array_unique($boundaries));
                        foreach ($workSettings as $setting) {
                            foreach ([$setting->effective_from, $setting->effective_to ? CarbonImmutable::parse($setting->effective_to)->addDay()->toDateString() : null] as $boundary) {
                                if ($boundary && $boundary > $from && $boundary < $until) {
                                    $boundaries[] = $boundary;
                                }
                            }
                        }
                        $spans = $this->nonEarningSpans($employee, $version->rules, $from, $until);
                        $boundaries = array_merge($boundaries, $this->spanBoundaries($spans, $from, $until));
                        $boundaries = array_values(array_unique($boundaries));
                        sort($boundaries);
                        for ($i = 0; $i < count($boundaries) - 1; $i++) {
                            [$start,$end] = [$boundaries[$i], $boundaries[$i + 1]];
                            if ($start > $asOf) {
                                continue;
                            }
                            $rate = (string) $grant->metadata['annual_rate'];
                            foreach ($adjustments as $entry) {
                                if ($entry->covered_from->toDateString() <= $start && $entry->covered_to->toDateString() >= $start) {
                                    $rate = bcadd($rate, bcsub((string) $entry->metadata['new_rate'], (string) $entry->metadata['prior_rate'], 12), 12);
                                }
                            }
                            $basis = $this->work->effectiveFor($employee->company_id, $employee->id, $start)['payment_basis'];
                            $targetRate = in_array($basis, $version->rules['eligible_payment_bases'], true) && ! $this->inSpans($spans, $start) ? $segment['rate'] : '0';
                            $delta = bcsub($targetRate, $rate, 12);
                            if (bccomp($delta, '0', 12) === 0) {
                                continue;
                            }
                            $amount = $this->calculator->prorate($delta, $start, $end);
                            $rows[] = ['original_grant_id' => $grant->id, 'from' => $start, 'to' => CarbonImmutable::parse($end)->subDay()->toDateString(), 'prior_rate' => $rate, 'new_rate' => $targetRate, 'payment_basis' => $basis, 'amount' => $amount];
                            if ($confirm) {
                                abort_unless($blocked === [], 409, 'Reconcile attributed opening or termination history first.');
                                $this->postAnnual($employee, $year, 'allocated_days', $amount, 'policy-rate:'.$grant->id.':'.$version->id.':'.$start.':'.$adjustments->count(), 'policy_rate_adjustment', $start, $version, end($rows), $actor, $reason, from: $start, to: CarbonImmutable::parse($end)->subDay()->toDateString());
                            }
                        }
                    }
                }
                $boundaries = [$grant->covered_from->toDateString(), $grant->covered_to->copy()->addDay()->toDateString()];
                foreach ($adjustments as $entry) {
                    foreach ([$entry->covered_from->toDateString(), $entry->covered_to->copy()->addDay()->toDateString()] as $boundary) {
                        if ($boundary > $grant->covered_from->toDateString() && $boundary < $grant->covered_to->copy()->addDay()->toDateString()) {
                            $boundaries[] = $boundary;
                        }
                    }
                }
                foreach ($versions as $version) {
                    foreach ([$version->effective_from->toDateString(), $version->effective_to?->copy()->addDay()->toDateString()] as $boundary) {
                        if ($boundary && $boundary > $boundaries[0] && $boundary < $grant->covered_to->copy()->addDay()->toDateString()) {
                            $boundaries[] = $boundary;
                        }
                    }
                }
                $boundaries = array_values(array_unique($boundaries));
                sort($boundaries);
                for ($i = 0; $i < count($boundaries) - 1; $i++) {
                    [$start,$end] = [$boundaries[$i], $boundaries[$i + 1]];
                    if ($start > $asOf || $this->policies->resolve($employee->company_id, $start)) {
                        continue;
                    }
                    $rate = (string) $grant->metadata['annual_rate'];
                    foreach ($adjustments as $entry) {
                        if ($entry->covered_from->toDateString() <= $start && $entry->covered_to->toDateString() >= $start) {
                            $rate = bcadd($rate, bcsub((string) $entry->metadata['new_rate'], (string) $entry->metadata['prior_rate'], 12), 12);
                        }
                    }
                    if (bccomp($rate, '0', 12) === 0) {
                        continue;
                    }$amount = $this->calculator->prorate(bcsub('0', $rate, 12), $start, $end);
                    $rows[] = ['original_grant_id' => $grant->id, 'from' => $start, 'to' => CarbonImmutable::parse($end)->subDay()->toDateString(), 'prior_rate' => $rate, 'new_rate' => '0', 'amount' => $amount, 'policy_ended' => true];
                    if ($confirm) {
                        abort_unless($blocked === [], 409, 'Review the following balance blocks before confirming: '.implode(', ', array_values(array_unique($blocked))).'.');
                        $original = BalancePolicy::whereKey($grant->balance_policy_id)->firstOrFail();
                        $this->postAnnual($employee, $year, 'allocated_days', $amount, 'policy-end:'.$grant->id.':'.$start.':'.$adjustments->count(), 'policy_rate_adjustment', $start, $original, end($rows), $actor, $reason, from: $start, to: CarbonImmutable::parse($end)->subDay()->toDateString());
                    }
                }
            }
            if ($confirm) {
                abort_unless($blocked === [], 409, 'Review the following balance blocks before confirming: '.implode(', ', array_values(array_unique($blocked))).'.');
                $this->reconcileClosedYear($employee, $year, notify: false);
            }

            return ['preview' => ! $confirm, 'rows' => $rows, 'blocked' => array_values(array_unique($blocked))];
        });
    }

    /** D04: effective-dated non-earning spans configured by the tenant, for [from, until). Empty when the tenant keeps every status earning. */
    private function nonEarningSpans(Employee $employee, array $rules, string $from, string $until): array
    {
        $statuses = (array) ($rules['entitlement_non_earning_statuses'] ?? []);
        if ($statuses === []) {
            return [];
        }

        return EmployeeStatusInterval::overlapping($employee->company_id, $employee->id, $statuses, $from, $until)->map(fn ($i) => [$i->effective_from->toDateString(), $i->effective_to ? CarbonImmutable::parse($i->effective_to)->addDay()->toDateString() : '9999-12-31'])->all();
    }

    private function inSpans(array $spans, string $date): bool
    {
        foreach ($spans as [$from, $until]) {
            if ($date >= $from && $date < $until) {
                return true;
            }
        }

        return false;
    }

    private function spanBoundaries(array $spans, string $from, string $until): array
    {
        $boundaries = [];
        foreach ($spans as $span) {
            foreach ($span as $boundary) {
                if ($boundary > $from && $boundary < $until) {
                    $boundaries[] = $boundary;
                }
            }
        }

        return $boundaries;
    }

    public function futureGrants(Employee $employee, int $year, string $asOf): array
    {
        if ("$year-12-31" <= $asOf) {
            return [];
        }
        $rows = [];
        $qualified = $this->activeQualification($employee)?->effective_date->toDateString();
        $versions = BalancePolicy::where('company_id', $employee->company_id)->whereNull('cancelled_at')->where('effective_from', '<=', "$year-12-31")->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', "$year-01-01"))->get();
        $history = BalanceMovement::where('employee_id', $employee->id)->whereIn('kind', ['annual_grant', 'opening_balance', 'qualification_adjustment', 'policy_rate_adjustment'])->where('metadata->year', $year)->get();
        foreach ($versions as $policy) {
            foreach ($this->calculator->segments($employee, $year, $policy->rules, $policy->effective_from->toDateString(), $policy->effective_to?->toDateString(), $qualified) as $segment) {
                if ($segment['from'] <= $asOf || ! in_array($this->work->effectiveFor($employee->company_id, $employee->id, $segment['from'])['payment_basis'], $policy->rules['eligible_payment_bases'], true) || $this->inSpans($this->nonEarningSpans($employee, $policy->rules, $segment['from'], $segment['until']), $segment['from'])) {
                    continue;
                }
                $amount = $segment['amount'];
                $review = false;
                foreach ($history as $entry) {
                    $from = max($segment['from'], $entry->covered_from?->toDateString() ?? $segment['until']);
                    $until = min($segment['until'], $entry->covered_to?->copy()->addDay()->toDateString() ?? $segment['from']);
                    if ($from >= $until) {
                        continue;
                    }
                    if ($entry->kind === 'opening_balance') {
                        $amount = null;
                        $review = true;
                        break;
                    }
                    $rate = $entry->kind === 'annual_grant' ? (string) $entry->metadata['annual_rate'] : bcsub((string) $entry->metadata['new_rate'], (string) $entry->metadata['prior_rate'], 12);
                    $amount = bcsub($amount, $this->calculator->prorate($rate, $from, $until), 12);
                    $review = $review || $entry->balance_policy_id !== $policy->id;
                }
                if ($amount === null || bccomp($amount, '0', 12) !== 0) {
                    $rows[] = $segment + ['requires_review' => $review];
                    $rows[array_key_last($rows)]['amount'] = $amount;
                }
            }
        }

        return $rows;
    }

    /** HR supplies the evidenced effective date; neither birthday wording nor company tenure is inferred. */
    public function qualify(Employee $employee, User $actor, array $data): BalanceMovement
    {
        $data = validator($data, ['effective_date' => ['required', 'date_format:Y-m-d'], 'kind' => ['required', 'in:age,insurance'],
            'verified_years' => ['required_if:kind,insurance', 'nullable', 'numeric', 'min:0', 'max:80'], 'evidence' => ['required', 'string', 'min:10', 'max:1000'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'source_key' => ['required', 'uuid']])->validate();

        return DB::transaction(function () use ($employee, $actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            abort_unless($employee->company_id === $actor->company_id, 404);
            $policy = $this->policies->resolve($employee->company_id, $data['effective_date']);
            abort_unless($policy, 409);
            abort_if(BalanceMovement::where('employee_id', $employee->id)->where('kind', 'opening_balance')->where('covered_from', '<=', $data['effective_date'])->where('covered_to', '>=', $data['effective_date'])->exists(), 409, 'Review imported entitlement-rate attribution before applying a qualification difference over that interval.');
            if ($data['kind'] === 'insurance') {
                abort_unless(bccomp((string) $data['verified_years'], (string) $policy->rules['qualification_insurance_years'], 12) >= 0, 422, 'Verified aggregate insurance service does not meet this policy.');
            } else {
                abort_unless($employee->date_of_birth && $employee->getAgeAt($data['effective_date']) >= (int) $policy->rules['qualification_age_years'], 422, 'The evidenced age does not meet this policy.');
            }
            $existing = BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('kind', 'qualification_verified')->first();
            abort_if($existing && $existing->source_key !== 'qualification:'.$data['source_key'], 409, 'Use a reviewed correction for existing qualification evidence.');

            return $this->postAnnual($employee, (int) substr($data['effective_date'], 0, 4), 'allocated_days', '0', 'qualification:'.$data['source_key'], 'qualification_verified', $data['effective_date'], $policy,
                ['qualification_kind' => $data['kind'], 'verified_years' => $data['verified_years'] ?? null, 'evidence_reference' => $data['evidence']], $actor, $data['reason']);
        });
    }

    /** The newest verified qualification. Corrections are newer rows; older evidence stays as immutable history. */
    public function activeQualification(Employee $employee): ?BalanceMovement
    {
        return BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('kind', 'qualification_verified')->orderByDesc('id')->first();
    }

    /**
     * D09/F6: correct a wrong qualification date. The earlier verification and every grant stay. A newer verification supersedes it,
     * and the existing exact rate reconciliation posts compensating adjustments in both directions. Preview runs the same path and rolls back.
     */
    public function correctQualification(Employee $employee, User $actor, array $data): array
    {
        $data = validator($data, ['effective_date' => ['required', 'date_format:Y-m-d'], 'kind' => ['required', 'in:age,insurance'],
            'verified_years' => ['required_if:kind,insurance', 'nullable', 'numeric', 'min:0', 'max:80'], 'evidence' => ['required', 'string', 'min:10', 'max:1000'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'source_key' => ['required', 'uuid'], 'confirm' => ['sometimes', 'boolean']])->validate();
        $confirm = (bool) ($data['confirm'] ?? false);
        $run = function () use ($employee, $actor, $data, $confirm) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            abort_unless($employee->company_id === $actor->company_id, 404);
            $employee = Employee::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($employee->id);
            $old = $this->activeQualification($employee);
            abort_unless($old, 409, 'There is no verified qualification to correct. Record one first.');
            $key = 'qualification:'.$data['source_key'];
            if ($old->source_key === $key) {
                return ['unchanged' => true, 'rows' => [], 'blocked' => [], 'debts' => 0];
            }
            abort_if($old->effective_date->toDateString() === $data['effective_date'], 409, 'The verified date is unchanged.');
            $policy = $this->policies->resolve($employee->company_id, $data['effective_date']);
            abort_unless($policy, 409);
            if ($data['kind'] === 'insurance') {
                abort_unless(bccomp((string) $data['verified_years'], (string) $policy->rules['qualification_insurance_years'], 12) >= 0, 422, 'Verified aggregate insurance service does not meet this policy.');
            } else {
                abort_unless($employee->date_of_birth && $employee->getAgeAt($data['effective_date']) >= (int) $policy->rules['qualification_age_years'], 422, 'The evidenced age does not meet this policy.');
            }
            $firstDate = min($old->effective_date->toDateString(), $data['effective_date']);
            abort_if(BalanceMovement::where('employee_id', $employee->id)->where('kind', 'opening_balance')->where('covered_to', '>=', $firstDate)->exists(), 409, 'Review imported entitlement before correcting a date that overlaps it.');
            $new = $this->postAnnual($employee, (int) substr($data['effective_date'], 0, 4), 'allocated_days', '0', $key, 'qualification_verified', $data['effective_date'], $policy,
                ['qualification_kind' => $data['kind'], 'verified_years' => $data['verified_years'] ?? null, 'evidence_reference' => $data['evidence'], 'corrects_movement_id' => $old->id, 'previous_effective_date' => $old->effective_date->toDateString()], $actor, $data['reason']);
            $today = OrgService::today($employee->company_id);
            $thisYear = (int) substr($today, 0, 4);
            $rows = [];
            $blocked = [];
            for ($year = (int) substr($firstDate, 0, 4); $year <= $thisYear; $year++) {
                if (! BalanceMovement::where('employee_id', $employee->id)->where('kind', 'annual_grant')->where('metadata->year', $year)->exists()) {
                    continue;
                }
                $result = $this->reconcileRates($employee, $year < $thisYear ? "$year-12-31" : $today, $confirm, $actor, $data['reason']);
                $rows = array_merge($rows, $result['rows']);
                $blocked = array_merge($blocked, $result['blocked']);
            }
            // Collected annual debt was sized on the old balance. It is never rewritten: HR reviews it with the evidence.
            // Only debts that still carry a net amount are under review; each one is named so the resolver and the audit can tie
            // the review to the exact collections, including debts that span several years.
            $firstYear = (int) substr($firstDate, 0, 4);
            $draft = (new BalanceReviewItem)->forceFill(['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'detail' => ['first_year' => $firstYear]]);
            $affected = array_filter(BalanceReviewService::affectedDebts($draft, $new), fn (array $debt) => bccomp($debt['net'], '0', 12) > 0);
            $debts = count($affected);
            if ($confirm && $debts > 0) {
                $years = array_values(array_unique(array_column($affected, 'year')));
                sort($years);
                BalanceReviewItem::raise($employee->company_id, 'qualification_correction_debt_review', "qualification-debt:{$employee->id}:{$new->id}",
                    ['qualification_movement_id' => $new->id, 'debt_settlements' => $debts, 'first_year' => $firstYear, 'debt_years' => $years, 'settlement_ids' => array_keys($affected)],
                    $employee->id, count($years) === 1 ? $years[0] : null);
            }

            return ['unchanged' => false, 'movement_id' => $new->id, 'previous_effective_date' => $old->effective_date->toDateString(), 'rows' => $rows, 'blocked' => array_values(array_unique($blocked)), 'debts' => $debts];
        };
        if (! $confirm) {
            DB::beginTransaction();
            try {
                $result = $run();
            } finally {
                DB::rollBack();
            }

            return ['preview' => true] + $result + ['can_apply' => $result['blocked'] === []];
        }

        return DB::transaction(function () use ($run) {
            $result = $run();
            abort_if($result['blocked'] !== [], 409, 'Reconciliation is blocked: '.implode(', ', $result['blocked']));

            return ['preview' => false] + $result;
        });
    }

    public function emergency(LeaveRequest $request, User $actor, array $data): BalanceMovement
    {
        $data = validator($data, ['worked_minutes' => ['required', 'integer', 'min:1', 'max:1440'], 'evidence' => ['required', 'string', 'min:10', 'max:1000'], 'reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();

        return DB::transaction(function () use ($request, $actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            $request = LeaveRequest::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($request->id);
            abort_unless($request->status === 'approved' && $request->balance_policy_id && $request->leaveType->accountingCode() === 'CASUAL'
                && $request->start_date->isSameDay($request->end_date) && (float) $request->deducted_leave_days === 1.0
                && $request->start_date->toDateString() <= OrgService::today($actor->company_id) && $request->balance_postings !== null, 409, 'Emergency departure requires an approved, accounted one-day casual request and actual worked-time evidence.');
            $prior = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', "emergency:{$request->id}")->first();
            if ($prior) {
                abort_unless($prior->metadata['worked_minutes'] === $data['worked_minutes'] && $prior->metadata['evidence_reference'] === $data['evidence'], 409);

                return $prior;
            }
            $employee = Employee::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($request->employee_id);
            $policy = BalancePolicy::where('company_id', $actor->company_id)->findOrFail($request->balance_policy_id);
            abort_unless(in_array($this->work->effectiveFor($actor->company_id, $employee->id, $request->start_date->toDateString())['payment_basis'], $policy->rules['eligible_payment_bases'], true), 422, 'This effective payment basis is not eligible for compensatory grants.');
            $row = CompensatoryBalance::firstOrCreate(['company_id' => $actor->company_id, 'employee_id' => $employee->id]);
            $row = CompensatoryBalance::whereKey($row->id)->lockForUpdate()->firstOrFail();
            $minutes = bcmul((string) $data['worked_minutes'], (string) $policy->rules['compensatory_credit_factor'], 12);
            $row->total_earned_hours = bcadd($row->total_earned_hours, bcdiv($minutes, '60', 12), 12);
            $postings = $request->balance_postings;
            $postings[] = RequestBalancePostings::save($row);
            $request->balance_postings = $postings;
            $request->save();
            $movement = BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy->id, 'source_key' => "emergency:{$request->id}", 'kind' => 'emergency_credit',
                'bucket' => 'compensatory', 'unit' => 'minutes', 'amount' => $minutes, 'effective_date' => $request->start_date->toDateString(), 'created_by' => $actor->id, 'reason' => $data['reason'],
                'metadata' => ['request_id' => $request->id, 'worked_minutes' => $data['worked_minutes'], 'evidence_reference' => $data['evidence'], 'year' => $request->start_date->year]]);
            $this->audit->record('balance.emergency_credit', $movement, null, ['request_id' => $request->id, 'worked_minutes' => $data['worked_minutes']], $actor, $data['reason']);

            return $movement;
        });
    }

    /** Reruns preserve next-year grants, reservations and consumption. Pending stays in its original year. */
    public function reconcileClosedYear(Employee $employee, int $year, bool $notify = true): void
    {
        if (BalanceMovement::where('employee_id', $employee->id)->where('kind', 'annual_carryover')->where('metadata->source_year', $year)->exists()) {
            $this->carryover($employee, $year, notify: $notify);
        } elseif (BalanceMovement::where('employee_id', $employee->id)->where('kind', 'sick_year_end_settlement')->where('metadata->year', $year)->exists()) {
            app(SickLeaveService::class)->settleYear($employee, $year, notify: $notify);
        }
    }

    public function carryover(Employee $employee, int $year, bool $notify = true): ?BalanceMovement
    {
        try {
            return $this->carryoverTransaction($employee, $year, $notify);
        } catch (HttpException $e) {
            // The waiting abort rolls back everything inside, including a first-time discovery of the imported discrepancy. Record the actionable item again outside that rollback.
            if ($e->getStatusCode() === 409 && str_starts_with($e->getMessage(), 'Carryover waits for the evidenced correction')) {
                app(SickLeaveService::class)->recordLegacyCorrectionItem($employee, $year);
            }
            throw $e;
        }
    }

    private function carryoverTransaction(Employee $employee, int $year, bool $notify): ?BalanceMovement
    {
        return DB::transaction(function () use ($employee, $year, $notify) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $date = ($year + 1).'-01-01';
            $policy = $this->policies->resolve($employee->company_id, $date);
            abort_unless($policy, 409, 'A destination-year policy is required.');
            app(SickLeaveService::class)->settleYear($employee, $year, notify: $notify);
            // D03/F4: carryover depends on this year's sick settlement. While an imported settlement awaits evidenced correction, only that dependent step waits.
            abort_if(BalanceReviewItem::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->where('kind', 'legacy_sick_settlement_correction')->where('status', 'open')->exists(),
                409, 'Carryover waits for the evidenced correction of this year\'s imported sick settlement.');
            $key = "carry:{$employee->id}:$year";
            $current = $this->allocation($employee, $year);
            $current = LeaveAllocation::whereKey($current->id)->lockForUpdate()->firstOrFail();
            abort_if(bccomp($current->pending_days, '0', 12) !== 0, 409, 'Resolve pending source-year reservations before carryover; do not lose or double carry them.');
            $amount = $current->remainingExact(false);
            if ($policy->rules['annual_carry_limit_days'] !== null && bccomp($amount, (string) $policy->rules['annual_carry_limit_days'], 12) > 0) {
                $amount = (string) $policy->rules['annual_carry_limit_days'];
            }
            abort_if($policy->rules['annual_carry_expiry_months'] !== null, 409, 'Expiring carryover needs an explicitly reviewed consumption rule.');
            $history = BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereIn('kind', ['annual_carryover', 'annual_carryover_adjustment'])->where('metadata->source_year', $year)->orderBy('id')->get();
            $net = '0';
            foreach ($history as $entry) {
                $net = bcadd($net, $entry->amount, 12);
            }
            if ($history->isNotEmpty() && bccomp($net, $amount, 12) === 0) {
                return $history->last();
            }
            $correction = $history->isNotEmpty();
            $movement = $this->postAnnual($employee, $year + 1, 'carried_over_days', bcsub($amount, $net, 12), $correction ? $key.':after:'.$history->last()->id : $key,
                $correction ? 'annual_carryover_adjustment' : 'annual_carryover', $date, $policy,
                ['source_year' => $year, 'source_allocation_id' => $current->id, 'source_closing_balance' => $current->remainingExact(false)], notify: $notify);
            if ($correction && BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('kind', 'annual_carryover')->where('metadata->source_year', $year + 1)->exists()) {
                $this->carryover($employee, $year + 1, notify: $notify);
            }

            return $movement;
        });
    }
}
