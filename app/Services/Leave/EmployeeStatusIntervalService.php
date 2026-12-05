<?php

namespace App\Services\Leave;

use App\Models\BalanceMovement;
use App\Models\BalanceReviewItem;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeStatusInterval;
use App\Models\User;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * D04: effective-dated non-earning status records. Recording, ending or voiding one reconciles already-posted advance grants through
 * the existing exact rate reconciliation. Nothing is inferred from an employee's current status.
 */
class EmployeeStatusIntervalService
{
    public function __construct(private AuditLogger $audit, private BalanceAccountingService $accounting) {}

    public function record(User $actor, Employee $employee, string $status, string $from, ?string $to, string $reason, bool $confirm): array
    {
        abort_unless(in_array($status, ['on_leave', 'suspended'], true), 422, 'Only On Leave or Suspended intervals are recorded.');
        abort_unless(mb_strlen(trim($reason)) >= 5, 422, 'A reason is required.');
        abort_if($to !== null && $to < $from, 422, 'The end cannot precede the start.');

        return $this->mutate($actor, $employee, $from, $to, $confirm, $reason, function () use ($actor, $employee, $status, $from, $to, $reason) {
            abort_if(EmployeeStatusInterval::overlapping($employee->company_id, $employee->id, ['on_leave', 'suspended'], $from, $to ? date('Y-m-d', strtotime("$to +1 day")) : '9999-12-31')->isNotEmpty(), 409, 'An active status interval already covers part of this period.');
            $interval = EmployeeStatusInterval::create(['employee_id' => $employee->id, 'status' => $status, 'effective_from' => $from, 'effective_to' => $to, 'reason' => $reason, 'created_by' => $actor->id]);
            $this->audit->record('balance.status_interval_recorded', $interval, null, $interval->only(['status', 'effective_from', 'effective_to']), $actor, $reason);

            return $interval;
        });
    }

    /** End an open interval or void a wrong one. Original rows are kept. */
    public function change(User $actor, int $id, ?string $end, bool $void, string $reason, bool $confirm): array
    {
        abort_unless(mb_strlen(trim($reason)) >= 5, 422, 'A reason is required.');
        abort_unless($void xor ($end !== null), 422, 'Provide either an end date or void.');
        $interval = EmployeeStatusInterval::where('company_id', $actor->company_id)->findOrFail($id);
        $employee = Employee::where('company_id', $actor->company_id)->findOrFail($interval->employee_id);
        abort_if($interval->voided_at !== null, 409, 'This interval is already voided.');
        abort_if($end !== null && $end < $interval->effective_from->toDateString(), 422, 'The end cannot precede the start.');
        $from = $interval->effective_from->toDateString();
        // R07: the reconciliation window is the union of the old and the new span, so extending an interval into a
        // later calendar year reconciles that year too instead of stopping at the previous end.
        $oldTo = $interval->effective_to?->toDateString();
        $to = $end === null ? $oldTo : ($oldTo === null ? $end : max($oldTo, $end));

        return $this->mutate($actor, $employee, $from, $to, $confirm, $reason, function () use ($actor, $interval, $end, $void, $reason) {
            $before = $interval->only(['effective_to', 'voided_at']);
            if ($void) {
                $interval->update(['voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => $reason]);
            } else {
                $interval->update(['effective_to' => $end]);
            }
            $this->audit->record($void ? 'balance.status_interval_voided' : 'balance.status_interval_ended', $interval, $before, $interval->only(['effective_to', 'voided_at']), $actor, $reason);

            return $interval;
        });
    }

    /** Apply the change, then reconcile every affected year's advance grants. Preview runs the same path and rolls back. */
    private function mutate(User $actor, Employee $employee, string $from, ?string $to, bool $confirm, string $reason, \Closure $apply): array
    {
        abort_unless($actor->company_id === $employee->company_id, 403);
        $run = function () use ($actor, $employee, $from, $to, $reason, $apply, $confirm) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            $interval = $apply();
            $today = OrgService::today($employee->company_id);
            $thisYear = (int) substr($today, 0, 4);
            $last = min($thisYear, $to ? (int) substr($to, 0, 4) : $thisYear);
            $newest = max((int) substr($interval->effective_from->toDateString(), 0, 4), (int) substr($from, 0, 4));
            $rows = [];
            $blocked = [];
            $review = [];
            $items = [];
            for ($year = (int) substr($from, 0, 4); $year <= max($last, $newest) && $year <= $thisYear; $year++) {
                $grant = BalanceMovement::where('employee_id', $employee->id)->where('kind', 'annual_grant')->where('metadata->year', $year)->exists();
                // V6 (V5-05): imported opening history makes the year affected even with no evidenced grant. Its days
                // carry no rate, so the effect of the status change cannot be established and is never guessed.
                $openings = BalanceMovement::where('employee_id', $employee->id)->where('kind', 'opening_balance')->where('metadata->year', $year)
                    ->where('covered_from', '<=', $to ?? "$year-12-31")->where('covered_to', '>=', $from)
                    ->get(['id', 'covered_from', 'covered_to', 'amount', 'leave_allocation_id']);
                if (! $grant && $openings->isEmpty()) {
                    continue;
                }
                $asOf = $year < $thisYear ? "$year-12-31" : $today;
                $inspect = $grant ? $this->accounting->reconcileRates($employee, $asOf, false) : ['rows' => [], 'blocked' => []];
                $blocked = array_merge($blocked, array_values(array_diff($inspect['blocked'], ['opening_entitlement_rate_requires_review'])));
                $unattributed = in_array('opening_entitlement_rate_requires_review', $inspect['blocked'], true);
                if (! $unattributed && $inspect['rows'] !== []) {
                    $result = $this->accounting->reconcileRates($employee, $asOf, $confirm, $actor, $reason);
                    $rows = array_merge($rows, $result['rows']);
                    $blocked = array_merge($blocked, array_values(array_diff($result['blocked'], ['opening_entitlement_rate_requires_review'])));
                }
                if ($unattributed || $openings->isNotEmpty()) {
                    $detail = ['employee_id' => $employee->id, 'year' => $year, 'status' => $interval->status,
                        'interval_id' => $interval->id, 'interval_from' => $interval->effective_from->toDateString(),
                        'interval_to' => $interval->effective_to?->toDateString(), 'bucket' => 'annual',
                        'affected_from' => $from, 'affected_to' => $to ?? "$year-12-31",
                        'opening_movement_ids' => $openings->pluck('id')->all(),
                        'imported_days' => $openings->reduce(fn ($carry, $row) => bcadd($carry, (string) $row->amount, 12), '0'),
                        'allocation_id' => $openings->first()?->leave_allocation_id,
                        'reason' => $unattributed ? 'opening_entitlement_rate_unattributed' : ($grant ? 'imported_opening_days_unquantified' : 'opening_only_history')];
                    $review[$employee->id.':'.$year] = $detail;
                    if ($confirm) {
                        $detail['movement_high_water'] = (int) BalanceMovement::where('company_id', $employee->company_id)->max('id');
                        $items[] = BalanceReviewItem::raise($employee->company_id, 'status_interval_opening_history_review',
                            "status-interval-opening:{$employee->id}:{$year}:{$from}:".($to ?? 'open'), $detail, $employee->id, $year)->id;
                    }
                }
            }

            return [$interval, $rows, array_values(array_unique($blocked)), array_values($review), $items];
        };
        if (! $confirm) {
            DB::beginTransaction();
            try {
                [, $rows, $blocked, $review] = $run();
            } finally {
                DB::rollBack();
            }

            return ['preview' => true, 'reconciliation' => $rows, 'blocked' => $blocked, 'requires_review' => $review, 'can_apply' => $blocked === []];
        }

        return DB::transaction(function () use ($run) {
            [$interval, $rows, $blocked, $review, $items] = $run();
            // A blocked reconciliation means the change would leave grants inconsistent with the record: nothing is applied.
            abort_if($blocked !== [], 409, 'Reconciliation is blocked: '.implode(', ', $blocked));

            return ['preview' => false, 'interval' => $interval->only(['id', 'status', 'effective_from', 'effective_to', 'voided_at']), 'reconciliation' => $rows, 'blocked' => [],
                'requires_review' => $review, 'review_item_ids' => $items];
        });
    }
}
