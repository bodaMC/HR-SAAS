<?php

namespace App\Services\Workflow;

use App\Models\BalanceMovement;
use App\Models\CasualLeaveTracker;
use App\Models\CompensatoryBalance;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\OvertimeTimeBalance;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\SickLeaveTracker;
use App\Models\User;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceDebtService;
use App\Services\Leave\SickLeaveService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

final class RequestBalancePostings
{
    /** Explain existing counter writes without introducing another balance authority. */
    public static function record(LeaveRequest|PermissionRequest $request, string $event, bool $reverse = false): void
    {
        if (! $request->balance_policy_id) {
            return;
        }
        $leave = $request instanceof LeaveRequest;
        $date = $leave ? $request->start_date : $request->date;
        if ($leave && $request->leaveType->special_event_key && in_array($event, ['request_approved', 'request_released_approved'], true)) {
            BalanceMovement::firstOrCreate(['company_id' => $request->company_id, 'source_key' => "special:{$request->id}:$event"], [
                'employee_id' => $request->employee_id, 'balance_policy_id' => $request->balance_policy_id, 'kind' => $reverse ? 'special_grant_reversal' : 'special_leave_grant', 'bucket' => 'special', 'unit' => 'days',
                'amount' => $reverse ? bcsub('0', $request->deducted_leave_days, 12) : $request->deducted_leave_days, 'effective_date' => $date->toDateString(),
                'metadata' => ['request_id' => $request->id, 'special_event_key' => $request->leaveType->special_event_key, 'event_date' => $request->special_event_date?->toDateString(), 'year' => $date->year],
            ]);
        }
        foreach ($request->balance_postings ?? [] as $posting) {
            // R10: each posting belongs to the calendar year of the counter it moved, so a cross-year request is
            // journaled in every year it touches while keeping the single request identity.
            $year = (int) ($posting['year'] ?? 0) ?: $date->year;
            $effective = $leave ? CarbonImmutable::parse(max($date->toDateString(), "$year-01-01")) : $date;
            $coveredFrom = $leave ? $effective->toDateString() : null;
            $coveredTo = $leave ? CarbonImmutable::parse(min($request->end_date->toDateString(), "$year-12-31"))->toDateString() : null;
            foreach ($posting['changes'] as $field => $value) {
                $amount = ($posting['version'] ?? 1) === 2 ? $value : bcdiv((string) $value, '100', 12);
                $bucket = match ($posting['model']) {
                    LeaveAllocation::class => 'annual', CasualLeaveTracker::class => 'casual', SickLeaveTracker::class => 'sick',
                    PermissionMonthlyBalance::class => 'regular', CompensatoryBalance::class => 'compensatory',
                    OvertimeTimeBalance::class => 'overtime',
                };
                if (in_array($bucket, ['annual', 'regular', 'overtime'], true) || ($bucket === 'compensatory' && $field !== 'total_earned_hours')) {
                    $amount = bcsub('0', $amount, 12);
                }
                if ($reverse) {
                    $amount = bcsub('0', $amount, 12);
                }
                $days = in_array($bucket, ['annual', 'casual', 'sick'], true);
                if (! $days && $bucket !== 'overtime') {
                    $amount = bcmul($amount, '60', 12);
                }
                BalanceMovement::firstOrCreate(['company_id' => $request->company_id,
                    'source_key' => 'request:'.($leave ? 'leave' : 'permission').":{$request->id}:$event:{$posting['id']}:$field"], [
                        'employee_id' => $request->employee_id, 'balance_policy_id' => $request->balance_policy_id,
                        'leave_allocation_id' => $posting['model'] === LeaveAllocation::class ? $posting['id'] : null,
                        'kind' => $event, 'bucket' => $bucket, 'unit' => $days ? 'days' : 'minutes', 'amount' => $amount, 'effective_date' => $effective->toDateString(),
                        'covered_from' => $coveredFrom, 'covered_to' => $coveredTo,
                        'metadata' => ['request_type' => $leave ? 'leave' : 'permission', 'request_id' => $request->id, 'field' => $field, 'original_posting' => $posting, 'year' => $year],
                    ]);
            }
        }
    }

    private const FIELDS = [
        LeaveAllocation::class => ['used_days', 'pending_days'],
        SickLeaveTracker::class => ['used_sick_days', 'excess_sick_days', 'total_penalty_deduction_days'],
        CasualLeaveTracker::class => ['used_quota_days', 'pending_quota_days'],
        PermissionMonthlyBalance::class => ['normal_used_hours', 'normal_pending_hours'],
        CompensatoryBalance::class => ['used_as_permission_hours', 'total_earned_hours', 'pending_permission_hours'],
        OvertimeTimeBalance::class => ['used_minutes', 'pending_minutes'],
    ];

    /** New postings use exact decimal strings; historical unversioned hundredths remain reversible. */
    public static function save(Model $row): array
    {
        $changes = [];
        foreach (self::FIELDS[$row::class] as $field) {
            $delta = bcsub((string) ($row->$field ?? '0'), (string) ($row->getOriginal($field) ?? '0'), 12);
            if (bccomp($delta, '0', 12) > 0) {
                $changes[$field] = $delta;
            }
        }
        $row->save();

        return ['version' => 2, 'model' => $row::class, 'id' => $row->id, 'leave_type_id' => $row->leave_type_id, 'year' => $row->year, 'month' => $row->month, 'changes' => $changes];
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

    public static function reverse(LeaveRequest|PermissionRequest $request, ?User $actor = null): void
    {
        foreach ($request->balance_postings as $posting) {
            $model = $posting['model'];
            abort_unless(isset(self::FIELDS[$model]), 409);
            $row = $model::where('company_id', $request->company_id)->where('employee_id', $request->employee_id)
                ->whereKey($posting['id'])->lockForUpdate()->first();
            abort_unless($row && $row->leave_type_id === $posting['leave_type_id'] && $row->year === $posting['year'] && $row->month === $posting['month'], 409, 'The original balance record requires reconciliation.');
            foreach ($posting['changes'] as $field => $delta) {
                if (($posting['version'] ?? 1) === 2) {
                    abort_unless(in_array($field, self::FIELDS[$model], true) && is_string($delta) && preg_match('/^\d{1,12}\.\d{12}$/', $delta) && bccomp($delta, '0', 12) > 0, 409);
                    abort_if(bccomp((string) $row->$field, $delta, 12) < 0, 409, 'The original charge requires reconciliation.');
                    abort_if($row instanceof CompensatoryBalance && $field === 'total_earned_hours' && bccomp($row->availableExact(), $delta, 12) < 0, 409, 'Worked-time credit has been consumed; reconcile it before cancelling the source.');
                    $row->$field = bcsub((string) $row->$field, $delta, 12);
                    if ($row instanceof OvertimeTimeBalance) {
                        $row->$field = (int) bcround($row->$field, 0);
                    }

                    continue;
                }
                abort_unless(in_array($field, self::FIELDS[$model], true) && is_int($delta) && $delta > 0, 409);
                $amount = bcdiv((string) $delta, '100', 12);
                abort_if(bccomp((string) $row->$field, $amount, 12) < 0, 409, 'The original charge requires reconciliation.');
                $row->$field = bcsub((string) $row->$field, $amount, 12);
            }
            $row->save();
            if ($request->balance_policy_id && $row instanceof SickLeaveTracker) {
                app(SickLeaveService::class)->syncDeferred($row);
            }
        }
        if ($request instanceof LeaveRequest && $request->balance_policy_id) {
            app(BalanceDebtService::class)->reverseForRequest($request, $actor);
        }
        if ($request instanceof LeaveRequest && $request->balance_policy_id && BalanceMovement::where('employee_id', $request->employee_id)->where('kind', 'annual_carryover')->where('metadata->source_year', $request->start_date->year)->exists()) {
            app(BalanceAccountingService::class)->carryover($request->employee, $request->start_date->year);
        }
    }
}
