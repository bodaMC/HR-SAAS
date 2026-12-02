<?php

namespace App\Services\Leave;

use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\SickLeaveTracker;
use App\Services\Workflow\RequestBalancePostings;

class SickLeaveService
{
    public const float POLICY_THRESHOLD_DAYS = 7.00;

    public const float EXCESS_DAY_PENALTY_FRACTION = 0.25;

    /**
     * Process approved sick days, updating the tracker and applying the 0.25-day penalty for excess days.
     */
    public function recordApprovedSickDays(Employee $employee, int $year, float $approvedDays): array
    {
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

        $previousUsed = (float) $tracker->used_sick_days;
        $newUsed = $previousUsed + $approvedDays;
        $tracker->used_sick_days = $newUsed;

        // Earlier requests can be reversed out of order. Preserve each surviving request's recorded charge.
        $addedExcess = max(0, $newUsed - self::POLICY_THRESHOLD_DAYS) - max(0, $previousUsed - self::POLICY_THRESHOLD_DAYS);
        if ($addedExcess > 0) {
            $priorExcess = (float) $tracker->excess_sick_days;
            $tracker->excess_sick_days = $priorExcess + $addedExcess;
            $addedPenalty = round((float) $tracker->excess_sick_days * self::EXCESS_DAY_PENALTY_FRACTION, 2)
                - round($priorExcess * self::EXCESS_DAY_PENALTY_FRACTION, 2);
            $tracker->total_penalty_deduction_days += $addedPenalty;

            if ($addedPenalty > 0) {
                $annualAllocation = LeaveAllocation::where('employee_id', $employee->id)
                    ->where('year', $year)
                    ->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))
                    ->lockForUpdate()
                    ->first();
                if ($annualAllocation) {
                    $annualAllocation->used_days += $addedPenalty;
                    $postings[] = RequestBalancePostings::save($annualAllocation);
                }
            }
        }

        $postings[] = RequestBalancePostings::save($tracker);

        return $postings;
    }
}
