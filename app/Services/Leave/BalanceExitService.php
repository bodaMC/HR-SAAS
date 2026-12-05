<?php

namespace App\Services\Leave;

use App\Enums\EmploymentStatus;
use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\OvertimeTimeBalance;
use App\Models\PermissionRequest;
use App\Models\SickLeaveTracker;
use App\Models\User;
use App\Organization\OrgService;
use App\WorkPolicies\BalancePolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class BalanceExitService
{
    public function __construct(private BalancePolicyService $policies, private BalanceAccountingService $accounting, private AnnualLeaveEntitlementCalculator $calculator, private BalanceObligationService $obligations) {}

    public function settle(Employee $subject, User $actor, array $data): array
    {
        $data = validator($data, ['last_day' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OrgService::today($actor->company_id)], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'source_key' => ['required', 'uuid'], 'confirm' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($subject, $actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            $employee = Employee::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($subject->id);
            $date = $data['last_day'];
            $year = (int) substr($date, 0, 4);
            $key = 'exit:'.$data['source_key'];
            $policy = $this->policies->resolve($actor->company_id, $date);
            abort_unless($policy, 409);
            if ($existing = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', $key)->first()) {
                abort_unless($existing->employee_id === $employee->id && $existing->metadata['last_day'] === $date, 409);

                return ['id' => $existing->id, 'unchanged' => true] + $existing->metadata['result'];
            }
            abort_unless($employee->hire_date && $employee->hire_date->toDateString() <= $date, 422);
            $allocation = LeaveAllocation::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('year', $year)->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))->first();
            $grants = BalanceMovement::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->whereIn('kind', ['annual_grant', 'qualification_adjustment', 'policy_rate_adjustment'])->where('metadata->year', $year)->orderBy('id')->get();
            $blocked = [];
            if ($employee->employment_status !== EmploymentStatus::Terminated || $employee->termination_date?->toDateString() !== $date) {
                $blocked[] = 'termination_not_confirmed';
            }
            if (LeaveAllocation::where('employee_id', $employee->id)->where('year', '>', $year)->whereRaw('(allocated_days <> 0 OR carried_over_days <> 0 OR used_days <> 0 OR pending_days <> 0 OR converted_from_compensatory_days <> 0)')->exists()) {
                $blocked[] = 'post_termination_periods_require_review';
            }
            if (LeaveRequest::where('employee_id', $employee->id)->whereIn('status', ['pending', 'approved'])->where('end_date', '>', $date)->exists() || PermissionRequest::where('employee_id', $employee->id)->whereIn('status', ['pending', 'approved'])->where('date', '>', $date)->exists()) {
                $blocked[] = 'requests_outside_final_service_require_review';
            }
            if (BalanceMovement::where('employee_id', $employee->id)->where('bucket', 'compensatory')->where('effective_date', '>', $date)->where('amount', '>', 0)->exists()) {
                $blocked[] = 'post_termination_credits_require_review';
            }
            $excluded = [];
            $unearned = '0';
            $earned = '0';
            $grantIds = [];
            $last = BalanceMovement::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('kind', 'end_service_marker')->latest('id')->first();
            if ($last && $last->metadata['year'] !== $year) {
                $blocked[] = 'cross_year_termination_correction_requires_review';
            }
            if (BalanceMovement::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('kind', 'opening_balance')->where('metadata->year', $year)->exists()) {
                $blocked[] = 'opening_entitlement_rate_requires_review';
            }
            if ($allocation && bccomp($allocation->pending_days, '0', 12) > 0) {
                $blocked[] = 'pending_leave_reservations';
            }
            foreach ($grants as $grant) {
                $grantIds[] = $grant->id;
                $rate = $grant->metadata['annual_rate'] ?? bcsub((string) ($grant->metadata['new_rate'] ?? '0'), (string) ($grant->metadata['prior_rate'] ?? '0'), 12);
                $from = $grant->covered_from?->toDateString();
                $until = $grant->covered_to?->copy()->addDay()->toDateString();
                if (! $from || ! $until) {
                    $blocked[] = 'unattributed_advance_grant';

                    continue;
                }
                $basisChange = DB::table('employee_work_settings')->where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('effective_from', '>', $from)->where('effective_from', '<', $until)->exists();
                if ($basisChange) {
                    $blocked[] = 'payment_basis_transition_requires_review';
                }
                $earnedUntil = min($until, CarbonImmutable::parse($date)->addDay()->toDateString());
                $actual = $from < $earnedUntil ? $this->calculator->prorate($rate, $from, $earnedUntil) : '0';
                $earned = bcadd($earned, $actual, 12);
                $unearned = bcadd($unearned, bcsub($grant->amount, $actual, 12), 12);
            }
            $already = '0';
            foreach (BalanceMovement::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('kind', 'exit_unearned_reversal')->where('metadata->year', $year)->get() as $reversal) {
                $already = bcsub($already, $reversal->amount, 12);
            }
            $remaining = bcsub(bcadd($allocation?->remainingExact(false) ?? '0', $already, 12), $unearned, 12);
            // D15: sick entitlement is recomputed through the inclusive final day. Excess is settled at the policy factor, annual first, payroll for the rest.
            $sickResult = [];
            $sickTracker = SickLeaveTracker::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('year', $year)->lockForUpdate()->first();
            if ($sickTracker && bccomp($sickTracker->used_sick_days, '0', 12) > 0) {
                $sickPolicy = $sickTracker->balance_policy_id ? BalancePolicy::where('company_id', $actor->company_id)->find($sickTracker->balance_policy_id) : null;
                if (! $sickPolicy) {
                    $excluded[] = 'sick_termination_policy_unconfirmed';
                } elseif (! ($sickPolicy->rules['sick_settlement_order'] ?? null)) {
                    $blocked[] = 'sick_settlement_order_unconfirmed';
                } elseif (BalanceReviewItem::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('year', $year)->where('kind', 'legacy_sick_settlement_correction')->where('status', 'open')->exists()) {
                    $blocked[] = 'sick_legacy_settlement_correction_pending';
                } else {
                    $sickFrom = max($employee->hire_date->toDateString(), "$year-01-01");
                    $sickEarned = $this->calculator->prorate((string) $sickPolicy->rules['sick_annual_days'], $sickFrom, CarbonImmutable::parse($date)->addDay()->toDateString());
                    $excess = bcsub($sickTracker->used_sick_days, $sickEarned, 12);
                    $excess = bccomp($excess, '0', 12) > 0 ? $excess : '0';
                    $sickTotal = bcround(bcmul($excess, (string) $sickPolicy->rules['sick_excess_factor'], 18), 12);
                    $openingSettled = '0';
                    foreach (BalanceMovement::where('company_id', $actor->company_id)->where('kind', 'opening_sick_settlement')->where('metadata->tracker_id', $sickTracker->id)->get() as $entry) {
                        $openingSettled = bcadd($openingSettled, $entry->amount, 12);
                    }
                    $sickLiability = bcsub($sickTotal, $openingSettled, 12);
                    if (bccomp($sickLiability, '0', 12) < 0) {
                        $blocked[] = 'sick_settled_exceeds_recomputed_liability';
                    } else {
                        $lastSick = BalanceMovement::where('company_id', $actor->company_id)->where('kind', 'sick_year_end_settlement')->where('metadata->tracker_id', $sickTracker->id)->orderByDesc('id')->first();
                        $basis = bcadd($remaining, $lastSick?->metadata['annual_amount'] ?? '0', 12);
                        $available = bccomp($basis, '0', 12) > 0 ? $basis : '0';
                        $funded = bccomp($available, $sickLiability, 12) < 0 ? $available : $sickLiability;
                        $remaining = bcsub($basis, $funded, 12);
                        $sickResult = ['sick_earned_days' => $sickEarned, 'sick_used_days' => bcround($sickTracker->used_sick_days, 12), 'sick_excess_days' => $excess, 'sick_liability_days' => $sickTotal, 'sick_funded_from_annual_days' => $funded, 'sick_payroll_deduction_days' => bcsub($sickLiability, $funded, 12)];
                    }
                }
            }
            $debt = bccomp($remaining, '0', 12) < 0 ? bcsub('0', $remaining, 12) : '0';
            $annualPayable = bccomp($remaining, '0', 12) > 0 ? $remaining : '0';
            $comp = CompensatoryBalance::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->first();
            $compPayable = bcmul($comp?->availableExact() ?? '0', '60', 12);
            if ($comp && bccomp((string) $comp->pending_permission_hours, '0', 12) > 0) {
                $blocked[] = 'pending_compensatory_reservations';
            }
            if (bccomp($compPayable, '0', 12) < 0) {
                $blocked[] = 'compensatory_source_reconciliation';
            }
            $overtime = OvertimeTimeBalance::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->first();
            // D15: approved overtime that is unpaid and unconsumed is a final payable in time units. A pending
            // reservation is unresolved usage, so it blocks instead of being silently dropped.
            $overtimePayable = $overtime ? max(0, $overtime->availableMinutes()) : 0;
            if ($overtime && (int) $overtime->pending_minutes > 0) {
                $blocked[] = 'pending_overtime_reservations';
            }
            $result = ['last_day' => $date, 'known_actual_entitlement_days' => $earned, 'unearned_days' => $unearned, 'annual_remaining_days' => $remaining, 'annual_deduction_days' => $debt, 'annual_payable_days' => $annualPayable, 'compensatory_payable_minutes' => $compPayable, 'overtime_payable_minutes' => (string) $overtimePayable] + $sickResult + [
                'blocked' => array_values(array_unique($blocked)), 'excluded' => $excluded, 'financial_valuation' => 'deferred'];
            if (! ($data['confirm'] ?? false)) {
                return ['preview' => true] + $result;
            }
            abort_unless($employee->employment_status === EmploymentStatus::Terminated && $employee->termination_date?->toDateString() === $date, 409, 'Confirm employment termination through its authorized lifecycle before posting a final-dues contract.');
            abort_unless($blocked === [], 409, 'Resolve the preview reconciliation requirements before confirming end-of-service accounting.');
            $last = BalanceMovement::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('kind', 'end_service_marker')->orderByDesc('id')->first();
            if ($last && $last->metadata['result'] === $result) {
                return ['id' => $last->id, 'unchanged' => true] + $result;
            }
            $metadata = ['year' => $year, 'payroll_period' => substr($date, 0, 7), 'termination_date' => $date, 'links_to_annual_debt' => true];
            if ($last) {
                $old = $last->metadata['result'];
                foreach (['deduction' => ['annual_deduction_days', 'days'], 'annual_payable' => ['annual_payable_days', 'days'], 'compensatory_payable' => ['compensatory_payable_minutes', 'minutes'], 'overtime_payable' => ['overtime_payable_minutes', 'minutes']] as $bucket => [$field,$unit]) {
                    $this->obligations->post($employee, $key.':reverse:'.$bucket, 'end_service_obligation_reversal', $bucket, $unit, bcsub('0', $old[$field] ?? '0', 12), $last->effective_date->toDateString(), ['year' => $last->metadata['year'], 'payroll_period' => $last->effective_date->format('Y-m'), 'original_movement_id' => $last->id], BalancePolicy::where('company_id', $actor->company_id)->findOrFail($last->balance_policy_id), $actor, $data['reason']);
                }
            }
            $this->accounting->postAnnual($employee, $year, 'allocated_days', bcsub($already, $unearned, 12), $key.':unearned', 'exit_unearned_reversal', $date, $policy, ['original_grant_ids' => $grantIds], $actor, $data['reason']);
            if ($sickResult !== []) {
                // The tracker's allowance becomes the pro-rated earned amount, then the existing idempotent settlement posts the annual and payroll parts.
                $sickTracker->policy_threshold_days = $sickResult['sick_earned_days'];
                $sickTracker->excess_sick_days = $sickResult['sick_excess_days'];
                $sickTracker->total_penalty_deduction_days = $sickResult['sick_liability_days'];
                $sickTracker->save();
                app(SickLeaveService::class)->settleYear($employee, $year, notify: false, final: true);
            }
            foreach (['deduction' => ['annual_deduction_days', 'days'], 'annual_payable' => ['annual_payable_days', 'days'], 'compensatory_payable' => ['compensatory_payable_minutes', 'minutes'], 'overtime_payable' => ['overtime_payable_minutes', 'minutes']] as $bucket => [$field,$unit]) {
                $this->obligations->post($employee, $key.':'.$bucket, 'end_service_obligation', $bucket, $unit, $result[$field], $date, $metadata, $policy, $actor, $data['reason']);
            }
            $marker = $this->accounting->postAnnual($employee, $year, 'allocated_days', '0', $key, 'end_service_marker', $date, $policy, ['last_day' => $date, 'result' => $result], $actor, $data['reason']);

            return ['id' => $marker->id] + $result;
        });
    }
}
