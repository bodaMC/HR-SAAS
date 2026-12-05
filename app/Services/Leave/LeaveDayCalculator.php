<?php

namespace App\Services\Leave;

use App\Models\Company;
use App\Models\CompanyHoliday;
use App\Models\Employee;
use App\Models\LeaveType;
use App\WorkPolicies\BalancePolicyService;
use App\WorkPolicies\WorkPolicyService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class LeaveDayCalculator
{
    /**
     * Calculate billable/deducted leave days according to domain and statutory rules.
     */
    public function calculateDeductedDays(
        LeaveType $type,
        Carbon|string $startDate,
        Carbon|string $endDate,
        Company $company,
        ?Employee $employee = null
    ): float {
        $start = is_string($startDate) ? Carbon::parse($startDate) : $startDate->copy();
        $end = is_string($endDate) ? Carbon::parse($endDate) : $endDate->copy();

        if ($start->greaterThan($end)) {
            return 0.0;
        }

        // Sick leave counts ALL calendar days (including Fri, Sat, Holidays)
        if ($type->accountingCode() === 'SICK') {
            return (float) ($start->diffInDays($end) + 1);
        }

        $totalCalendarDays = $start->diffInDays($end) + 1;
        $policy = app(BalancePolicyService::class)->resolve($company->id, $start->toDateString());
        if ($policy && $type->special_event_key) {
            abort_unless($policy->rules['special_day_basis'], 409, 'Confirm the special-event day basis.');

            return $policy->rules['special_day_basis'] === 'calendar' ? (float) $totalCalendarDays : $this->policyDays($start, $end, $company, $policy->rules, $employee, false);
        }
        if ($policy && in_array($type->accountingCode(), ['ANNUAL', 'CASUAL'], true)) {
            return $this->policyDays($start, $end, $company, $policy->rules, $employee);
        }
        // Saturday is counted for Annual Leave ONLY IF total calendar duration > 5 days
        $countSaturday = ($type->accountingCode() === 'ANNUAL' && $totalCalendarDays > 5);

        // Fetch company holidays in range
        $holidays = CompanyHoliday::where('company_id', $company->id)
            ->where('kind', 'holiday')
            ->where('is_active', true)
            ->whereDate('start_date', '<=', $end->format('Y-m-d'))
            ->whereDate('end_date', '>=', $start->format('Y-m-d'))
            ->get();

        $deductedDays = 0.0;
        $current = $start->copy();

        while ($current->lte($end)) {
            // Friday is NEVER counted
            if ($current->isFriday()) {
                $current->addDay();

                continue;
            }

            // Saturday is NOT counted unless total duration > 5 days for Annual Leave
            if ($current->isSaturday() && ! $countSaturday) {
                $current->addDay();

                continue;
            }

            // Public Holidays are NEVER counted for Annual, Casual, or Special Leave
            if ($this->isHolidayDate($current, $holidays)) {
                $current->addDay();

                continue;
            }

            $deductedDays += 1.0;
            $current->addDay();
        }

        return $deductedDays;
    }

    /**
     * D12: chargeable days over the whole request first (D01 Saturday rule applies to the whole interval), then split by calendar year.
     * The sum always equals calculateDeductedDays(). Returns year => exact decimal string.
     */
    public function daysByYear(LeaveType $type, Carbon|string $startDate, Carbon|string $endDate, Company $company, ?Employee $employee = null): array
    {
        $start = is_string($startDate) ? Carbon::parse($startDate) : $startDate->copy();
        $end = is_string($endDate) ? Carbon::parse($endDate) : $endDate->copy();
        if ($start->year === $end->year) {
            return [$start->year => (string) $this->calculateDeductedDays($type, $start, $end, $company, $employee)];
        }
        $policy = app(BalancePolicyService::class)->resolve($company->id, $start->toDateString());
        $dates = [];
        if ($type->accountingCode() === 'SICK') {
            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                $dates[] = $day->toDateString();
            }
        } elseif ($policy && $type->special_event_key) {
            abort_unless($policy->rules['special_day_basis'], 409, 'Confirm the special-event day basis.');
            if ($policy->rules['special_day_basis'] === 'calendar') {
                for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                    $dates[] = $day->toDateString();
                }
            } else {
                $dates = $this->chargeableDates($start, $end, $company, $policy->rules, $employee, false);
            }
        } elseif ($policy && in_array($type->accountingCode(), ['ANNUAL', 'CASUAL'], true)) {
            $dates = $this->chargeableDates($start, $end, $company, $policy->rules, $employee);
        } else {
            // Before the policy cutover the legacy single-period rule stands: the whole charge belongs to the start year.
            return [$start->year => (string) $this->calculateDeductedDays($type, $start, $end, $company, $employee)];
        }
        $byYear = [];
        foreach ($dates as $date) {
            $year = (int) substr($date, 0, 4);
            $byYear[$year] = (string) ((int) ($byYear[$year] ?? 0) + 1);
        }
        ksort($byYear);

        return $byYear;
    }

    private function policyDays(Carbon $start, Carbon $end, Company $company, array $rules, ?Employee $employee, bool $conditionalSaturday = true): float
    {
        return (float) count($this->chargeableDates($start, $end, $company, $rules, $employee, $conditionalSaturday));
    }

    public function chargeableDates(Carbon $start, Carbon $end, Company $company, array $rules, ?Employee $employee, bool $conditionalSaturday = true): array
    {
        $work = app(WorkPolicyService::class);
        abort_unless($employee && $employee->company_id === $company->id, 422, 'An employee is required to resolve the effective leave schedule.');
        $working = [];
        $saturdays = [];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $context = $work->effectiveFor($company->id, $employee->id, $day->toDateString());
            abort_unless($context['schedule'], 422, 'Configure an effective work schedule before calculating leave.');
            if ($context['is_public_holiday'] || in_array($day->dayOfWeek, $rules['annual_excluded_weekdays'], true)) {
                continue;
            }
            if ($context['is_working_day']) {
                $working[] = $day->toDateString();
            } elseif ($day->isSaturday()) {
                $saturdays[] = $day->toDateString();
            }
        }
        if ($conditionalSaturday && $saturdays && count($working) >= (int) $rules['annual_saturday_threshold_workdays']) {
            // D01: charge every non-holiday Saturday strictly inside the interval; boundary Saturdays are never charged.
            $saturdays = array_values(array_filter($saturdays, fn (string $date) => $date !== $start->toDateString() && $date !== $end->toDateString()));
            $working = array_merge($working, $saturdays);
        }

        sort($working);

        return $working;
    }

    /**
     * Check if a specific date intersects with any company public holidays.
     *
     * @param  Collection<int, CompanyHoliday>  $holidays
     */
    protected function isHolidayDate(Carbon $date, Collection $holidays): bool
    {
        $dateStr = $date->format('Y-m-d');

        return $holidays->contains(function (CompanyHoliday $holiday) use ($dateStr) {
            $hStart = $holiday->start_date->format('Y-m-d');
            $hEnd = $holiday->end_date->format('Y-m-d');

            return $dateStr >= $hStart && $dateStr <= $hEnd;
        });
    }
}
