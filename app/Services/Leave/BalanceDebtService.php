<?php

namespace App\Services\Leave;

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\User;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Support\Facades\DB;

class BalanceDebtService
{
    public function __construct(private BalancePolicyService $policies, private BalanceAccountingService $accounting, private BalanceObligationService $obligations) {}

    public function settle(Employee $subject, User $actor, array $data): array
    {
        $data = validator($data, ['request_id' => ['required', 'integer'], 'amount' => ['required', 'regex:/^\d{1,8}(\.\d{1,12})?$/', 'numeric', 'gt:0'],
            'effective_date' => ['required', 'date_format:Y-m-d'], 'payroll_period' => ['required', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/'],
            'year' => ['sometimes', 'integer', 'between:2000,2100'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'source_key' => ['required', 'uuid'], 'confirm' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($subject, $actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            $employee = Employee::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($subject->id);
            $request = LeaveRequest::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->lockForUpdate()->findOrFail($data['request_id']);
            $key = 'debt:'.$data['source_key'];
            if ($old = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', $key)->first()) {
                abort_unless($old->employee_id === $employee->id && $old->metadata['request_id'] === $request->id && bccomp($old->amount, $data['amount'], 12) === 0 && $old->metadata['payroll_period'] === $data['payroll_period'], 409);

                return ['id' => $old->id, 'unchanged' => true];
            }
            abort_unless($request->status === 'approved' && $request->balance_policy_id && $request->balance_postings, 409, 'Settlement needs an approved, attributed annual consumption source.');
            // D12: debt belongs to the calendar year whose allocation went negative. A cross-year request names the year it collects for.
            $year = (int) ($data['year'] ?? $request->start_date->year);
            $charge = '0';
            foreach ($request->balance_postings as $posting) {
                if ($posting['model'] === LeaveAllocation::class && isset($posting['changes']['used_days']) && (int) ($posting['year'] ?? $request->start_date->year) === $year) {
                    $charge = bcadd($charge, ($posting['version'] ?? 1) === 2 ? $posting['changes']['used_days'] : bcdiv((string) $posting['changes']['used_days'], '100', 12), 12);
                }
            }
            abort_unless(bccomp($charge, '0', 12) > 0, 422, 'The request has no annual consumption in that year.');
            $allocation = $this->accounting->allocation($employee, $year);
            $remaining = $allocation->remainingExact(false);
            $net = '0';
            foreach (BalanceMovement::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->whereIn('kind', ['annual_debt_settlement', 'annual_debt_refund'])->where('metadata->request_id', $request->id)->where('metadata->year', $year)->get() as $entry) {
                $net = bcadd($net, $entry->amount, 12);
            }
            abort_unless(bccomp($remaining, '0', 12) < 0 && bccomp($data['amount'], bcsub('0', $remaining, 12), 12) <= 0 && bccomp(bcadd($net, $data['amount'], 12), $charge, 12) <= 0, 422, 'Settlement cannot exceed approved annual debt or its uncollected original source.');
            if (! ($data['confirm'] ?? false)) {
                return ['preview' => true, 'before' => $remaining, 'after' => bcadd($remaining, $data['amount'], 12), 'amount' => $data['amount'], 'unit' => 'days'];
            }
            $policy = BalancePolicy::where('company_id', $actor->company_id)->findOrFail($request->balance_policy_id);
            $metadata = ['request_id' => $request->id, 'payroll_period' => $data['payroll_period']];
            $credit = $this->accounting->postAnnual($employee, $year, 'allocated_days', $data['amount'], $key, 'annual_debt_settlement', $data['effective_date'], $policy, $metadata, $actor, $data['reason']);
            $this->obligations->post($employee, $key.':obligation', 'annual_debt_obligation', 'deduction', 'days', $data['amount'], $data['effective_date'], $metadata + ['original_movement_id' => $credit->id], $policy, $actor, $data['reason']);
            $this->accounting->reconcileClosedYear($employee, $year, notify: false);

            return ['id' => $credit->id, 'amount' => $credit->amount, 'unit' => 'days'];
        });
    }

    private function refund(BalanceMovement $credit, ?User $actor, string $reason): void
    {
        $employee = Employee::where('company_id', $credit->company_id)->findOrFail($credit->employee_id);
        $policy = BalancePolicy::where('company_id', $credit->company_id)->findOrFail($credit->balance_policy_id);
        $key = 'debt:refund:'.$credit->id;
        $metadata = ['request_id' => $credit->metadata['request_id'], 'original_movement_id' => $credit->id, 'payroll_period' => $credit->metadata['payroll_period']];
        $this->accounting->postAnnual($employee, $credit->metadata['year'], 'allocated_days', bcsub('0', $credit->amount, 12), $key, 'annual_debt_refund', $credit->effective_date->toDateString(), $policy, $metadata, $actor, $reason);
        $this->obligations->post($employee, $key.':obligation', 'annual_debt_obligation_refund', 'deduction', 'days', bcsub('0', $credit->amount, 12), $credit->effective_date->toDateString(), $metadata, $policy, $actor, $reason);
        $this->accounting->reconcileClosedYear($employee, $credit->metadata['year'], notify: false);
    }

    public function cancel(User $actor, int $id, string $reason): void
    {
        validator(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();
        DB::transaction(function () use ($actor, $id, $reason) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            $credit = BalanceMovement::where('company_id', $actor->company_id)->where('kind', 'annual_debt_settlement')->findOrFail($id);
            $this->refund($credit, $actor, $reason);
        });
    }

    /** Called only inside the authorized request transition's original posting reversal. */
    public function reverseForRequest(LeaveRequest $request, ?User $actor = null): void
    {
        // C1: the audited actor is the one running the transition; never an ambient session of unknown tenant.
        $credits = BalanceMovement::where('company_id', $request->company_id)->where('employee_id', $request->employee_id)->where('kind', 'annual_debt_settlement')->where('metadata->request_id', $request->id)->get();
        if ($credits->isEmpty()) {
            return;
        }
        abort_unless($actor && $actor->company_id === $request->company_id, 403, 'A tenant actor is required to refund linked annual debt collection.');
        foreach ($credits as $credit) {
            $this->refund($credit, $actor, 'Original approved leave consumption reversed; refund linked annual debt collection.');
        }
    }
}
