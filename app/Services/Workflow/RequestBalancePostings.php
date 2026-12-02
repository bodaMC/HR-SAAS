<?php

namespace App\Services\Workflow;

use App\Models\CasualLeaveTracker;
use App\Models\CompensatoryBalance;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\SickLeaveTracker;
use App\Services\Leave\SickLeaveService;
use Illuminate\Database\Eloquent\Model;

final class RequestBalancePostings
{
    private const FIELDS = [
        LeaveAllocation::class => ['used_days', 'pending_days'],
        SickLeaveTracker::class => ['used_sick_days', 'excess_sick_days', 'total_penalty_deduction_days'],
        CasualLeaveTracker::class => ['used_quota_days', 'pending_quota_days'],
        PermissionMonthlyBalance::class => ['normal_used_hours', 'normal_pending_hours'],
        CompensatoryBalance::class => ['used_as_permission_hours'],
    ];

    /** Capture increases in hundredths, at the balance write, under the caller's transaction. */
    public static function save(Model $row): array
    {
        $changes = [];
        foreach (self::FIELDS[$row::class] as $field) {
            $delta = (int) round(100 * ((float) $row->$field - (float) $row->getOriginal($field)));
            if ($delta > 0) {
                $changes[$field] = $delta;
            }
        }
        $row->save();

        return ['model' => $row::class, 'id' => $row->id, 'leave_type_id' => $row->leave_type_id, 'year' => $row->year, 'month' => $row->month, 'changes' => $changes];
    }

    /**
     * The counters one documented amount moves, in hundredths.
     *
     * @return array<string, int>
     */
    private static function changesForAmount(string $bucket, int $amount): array
    {
        return match ($bucket) {
            'normal' => ['normal_used_hours' => $amount],
            'compensatory' => ['used_as_permission_hours' => $amount],
            'casual' => ['used_quota_days' => $amount],
            'annual' => ['used_days' => $amount],
            'sick' => ['used_sick_days' => $amount],
            default => [],
        };
    }

    /** Historical amounts are supplied in hundredths from a request-specific source document. */
    public static function fromEvidence(LeaveRequest|PermissionRequest $request, array $usage): array
    {
        $allowed = [];
        $date = $request instanceof LeaveRequest ? $request->start_date : $request->date;
        if ($request instanceof PermissionRequest) {
            $amount = (int) round(100 * $request->duration_hours);
            if ($request->type === 'normal') {
                $allowed['normal'] = [PermissionMonthlyBalance::class, ['normal_used_hours' => $amount]];
            } elseif ($request->type === 'compensatory') {
                $allowed['compensatory'] = [CompensatoryBalance::class, ['used_as_permission_hours' => $amount]];
            }
        } else {
            $days = (int) round(100 * $request->deducted_leave_days);
            $code = $request->leaveType->accountingCode();
            $annual = ($code === 'ANNUAL' || $request->leaveType->deducts_from_annual_balance) ? $days : 0;
            if ($code === 'CASUAL') {
                $allowed['casual'] = [CasualLeaveTracker::class, ['used_quota_days' => $days]];
            } elseif ($code === 'SICK') {
                $penalty = (int) ceil($days * SickLeaveService::EXCESS_DAY_PENALTY_FRACTION);
                $allowed['sick'] = [SickLeaveTracker::class, ['used_sick_days' => $days, 'excess_sick_days' => $days, 'total_penalty_deduction_days' => $penalty]];
                $annual += $penalty;
            }
            if ($annual > 0) {
                $allowed['annual'] = [LeaveAllocation::class, ['used_days' => $annual]];
            }
        }
        $postings = [];
        foreach ($usage as $entry) {
            abort_unless(isset($allowed[$entry['bucket']]), 422, 'Invalid historical balance bucket.');
            [$model, $limits] = $allowed[$entry['bucket']];
            unset($allowed[$entry['bucket']]);
            $row = $model::where('company_id', $request->company_id)->where('employee_id', $request->employee_id)
                ->whereKey($entry['id'])->lockForUpdate()->first();
            abort_unless($row && ($model === CompensatoryBalance::class || (int) $row->year === $date->year)
                && ($model !== PermissionMonthlyBalance::class || (int) $row->month === $date->month)
                && ($model !== LeaveAllocation::class || $row->leaveType?->accountingCode() === 'ANNUAL'), 422, 'Invalid original balance record.');
            $changes = [];
            // Phase 4.1 correction: HR may state the documented amount for the bucket and let the posting map it to
            // the right counter, instead of having to know the internal field names of the balance tables.
            if (isset($entry['amount']) && empty($entry['changes'])) {
                foreach (self::changesForAmount($entry['bucket'], (int) $entry['amount']) as $field => $value) {
                    $changes[$field] = $value;
                }
            } else {
                foreach ($entry['changes'] ?? [] as $field => $amount) {
                    $changes[$field] = $amount;
                }
            }
            foreach ($changes as $field => $amount) {
                abort_unless(isset($limits[$field]) && $amount > 0 && $amount <= $limits[$field], 422, 'Invalid documented consumption.');
                $changes[$field] = (int) $amount;
            }
            $postings[] = ['model' => $model, 'id' => $row->id, 'year' => $row->year, 'month' => $row->month, 'leave_type_id' => $row->leave_type_id, 'changes' => $changes];
        }

        return $postings;
    }

    public static function reverse(LeaveRequest|PermissionRequest $request): void
    {
        foreach ($request->balance_postings as $posting) {
            $model = $posting['model'];
            abort_unless(isset(self::FIELDS[$model]), 409);
            $row = $model::where('company_id', $request->company_id)->where('employee_id', $request->employee_id)
                ->whereKey($posting['id'])->lockForUpdate()->first();
            abort_unless($row && $row->leave_type_id === $posting['leave_type_id'] && $row->year === $posting['year'] && $row->month === $posting['month'], 409, 'The original balance record requires reconciliation.');
            foreach ($posting['changes'] as $field => $delta) {
                abort_unless(in_array($field, self::FIELDS[$model], true) && is_int($delta) && $delta > 0, 409);
                $current = (int) round(100 * (float) $row->$field);
                abort_if($current < $delta, 409, 'The original charge requires reconciliation.');
                $row->$field = ($current - $delta) / 100;
            }
            $row->save();
        }
    }
}
