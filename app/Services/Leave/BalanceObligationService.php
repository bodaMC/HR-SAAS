<?php

namespace App\Services\Leave;

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use App\Services\Notification\WorkflowNotificationService;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Support\Facades\DB;

class BalanceObligationService
{
    public function __construct(private AuditLogger $audit, private BalancePolicyService $policies) {}

    /** Only time units go to deduction obligations. Monetary rewards never imply salary access. */
    public function post(Employee $employee, string $key, string $kind, string $bucket, string $unit, string $amount, string $date, array $metadata, ?BalancePolicy $policy = null, ?User $actor = null, ?string $reason = null): BalanceMovement
    {
        abort_unless(app(TenantContext::class)->id() === $employee->company_id && (! $actor || $actor->company_id === $employee->company_id) && (! $policy || $policy->company_id === $employee->company_id), 403);
        // R08/D15: approved unpaid overtime is a time-unit final payable; finance alone values it.
        abort_unless(in_array($bucket, ['deduction', 'reward', 'annual_payable', 'compensatory_payable', 'overtime_payable'], true) && in_array($unit, ['days', 'minutes', 'currency'], true) && ($unit !== 'currency' || $bucket === 'reward'), 422);

        return DB::transaction(function () use ($employee, $key, $kind, $bucket, $unit, $amount, $date, $metadata, $policy, $actor, $reason) {
            // D07: a confidential administrator-only note rides along out of band; it is stored in its own
            // column (never in metadata) so employee payloads, notifications and exports never carry it.
            $internalNote = $metadata['internal_note'] ?? null;
            unset($metadata['internal_note']);
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $amount = bcround($amount, 12);
            $prior = BalanceMovement::where('company_id', $employee->company_id)->where('source_key', $key)->first();
            if ($prior) {
                abort_unless($prior->employee_id === $employee->id && $prior->kind === $kind && $prior->bucket === $bucket && $prior->unit === $unit
                    && $prior->effective_date->toDateString() === $date && $prior->amount === $amount && $prior->metadata === $metadata, 409, 'An obligation key already describes another event.');

                return $prior;
            }
            $row = BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy?->id, 'source_key' => $key, 'kind' => $kind, 'bucket' => $bucket,
                'unit' => $unit, 'amount' => $amount, 'effective_date' => $date, 'metadata' => $metadata, 'internal_note' => $internalNote, 'created_by' => $actor?->id, 'reason' => $reason]);
            $this->audit->log('balance.'.$kind, $row, null, ['amount' => $amount, 'unit' => $unit, 'bucket' => $bucket, 'payroll_period' => $metadata['payroll_period'] ?? null], $actor, $reason)
                ?? throw new \RuntimeException('Obligations require an audit record.');

            return $row;
        });
    }

    public function administrative(Employee $employee, User $actor, array $data): BalanceMovement
    {
        $data = validator($data, ['kind' => ['required', 'in:admin_deduction,admin_reward'], 'unit' => ['required', 'in:days,minutes,currency'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999', 'regex:/^\d+(\.\d{1,12})?$/'], 'effective_date' => ['required', 'date_format:Y-m-d'],
            'payroll_period' => ['required', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'approval_reference' => ['required_if:kind,admin_reward', 'nullable', 'string', 'min:10', 'max:1000'], 'currency' => ['required_if:unit,currency', 'nullable', 'regex:/^[A-Z]{3}$/'],
            'internal_note' => ['nullable', 'string', 'min:2', 'max:1000'],
            'source_key' => ['required', 'uuid']])->validate();

        return DB::transaction(function () use ($employee, $actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.awards.manage', true);
            abort_unless($employee->company_id === $actor->company_id, 404);
            $policy = $this->policies->resolve($employee->company_id, $data['effective_date']);
            abort_unless($policy, 409);
            $reward = $data['kind'] === 'admin_reward';
            abort_unless(in_array($data['unit'], $policy->rules[$reward ? 'reward_units' : 'admin_deduction_units'], true), 422);
            abort_if(! $reward && $data['unit'] === 'currency', 422, 'HR deductions must remain in time units.');
            abort_if($data['unit'] === 'minutes' && bccomp($data['amount'], bcround($data['amount'], 0), 12) !== 0, 422, 'Worked minutes must be whole minutes.');

            $movement = $this->post($employee, 'administrative:'.$data['source_key'], $data['kind'], $reward ? 'reward' : 'deduction', $data['unit'], $data['amount'], $data['effective_date'],
                ['payroll_period' => $data['payroll_period'], 'approval_reference' => $data['approval_reference'] ?? null, 'currency' => $data['currency'] ?? null, 'internal_note' => $data['internal_note'] ?? null], $policy, $actor, $data['reason']);
            app(WorkflowNotificationService::class)->notifyBalanceMovement($movement);

            return $movement;
        });
    }

    public function cancelAdministrative(BalanceMovement $original, User $actor, string $reason): BalanceMovement
    {
        validator(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();

        return DB::transaction(function () use ($original, $actor, $reason) {
            $actor = $this->policies->authorize($actor, 'balances.awards.manage', true);
            $original = BalanceMovement::where('company_id', $actor->company_id)->whereIn('kind', ['admin_reward', 'admin_deduction'])->findOrFail($original->id);

            return $this->post(Employee::where('company_id', $actor->company_id)->findOrFail($original->employee_id), "administrative:cancel:{$original->id}", 'administrative_reversal', $original->bucket, $original->unit,
                bcsub('0', $original->amount, 12), $original->effective_date->toDateString(), $original->metadata + ['original_movement_id' => $original->id], BalancePolicy::where('company_id', $actor->company_id)->findOrFail($original->balance_policy_id), $actor, $reason);
        });
    }

    public function classifyAbsence(LeaveRequest $subject, User $actor, array $data): array
    {
        $data = validator($data, ['confirm_actual_absence' => ['required', 'accepted'], 'evidence' => ['required', 'string', 'min:10', 'max:1000'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'payroll_period' => ['required', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/'], 'source_key' => ['required', 'uuid'], 'confirm' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($subject, $actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            $this->policies->authorize($actor, 'requests.correct');
            $request = LeaveRequest::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($subject->id);
            abort_unless($request->status === 'rejected' && $request->leaveType->accountingCode() === 'CASUAL' && $request->end_date->toDateString() <= OrgService::today($actor->company_id) && $request->balance_policy_id, 409, 'Only evidenced actual absence on a rejected retrospective casual request may be classified.');
            $key = 'absence:'.$data['source_key'];
            if ($prior = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', $key)->first()) {
                abort_unless(($prior->metadata['request_id'] ?? null) === $request->id && ($prior->metadata['evidence_reference'] ?? null) === $data['evidence'], 409);

                return ['id' => $prior->id, 'unchanged' => true];
            }
            $employee = Employee::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($request->employee_id);
            $policy = BalancePolicy::where('company_id', $actor->company_id)->findOrFail($request->balance_policy_id);
            $dates = app(LeaveDayCalculator::class)->chargeableDates($request->start_date, $request->end_date, $employee->company, $policy->rules, $employee);
            abort_unless(count($dates) === (int) $request->deducted_leave_days && count($dates) > 0, 409, 'The original day calculation needs reconciliation before absence classification.');
            $overlap = DB::table('balance_absence_days')->where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('is_active', true)->whereIn('absence_date', $dates)->pluck('absence_date')->all();
            $amount = bcmul((string) count($dates), (string) $policy->rules['ordinary_absence_factor'], 12);
            if (! ($data['confirm'] ?? false)) {
                return ['preview' => true, 'dates' => $dates, 'amount' => $amount, 'unit' => 'days', 'blocked_dates' => $overlap];
            }
            abort_if($overlap !== [], 409, 'These actual absence dates already have an active deduction source.');
            $movement = $this->post($employee, $key, 'ordinary_absence', 'deduction', 'days', $amount, $request->start_date->toDateString(), ['request_id' => $request->id, 'year' => $request->start_date->year, 'payroll_period' => $data['payroll_period'], 'charged_dates' => $dates, 'evidence_reference' => $data['evidence'], 'confirmed_actual_absence' => true], $policy, $actor, $data['reason']);
            foreach ($dates as $date) {
                DB::table('balance_absence_days')->insert(['company_id' => $actor->company_id, 'employee_id' => $employee->id, 'leave_request_id' => $request->id, 'balance_movement_id' => $movement->id, 'absence_date' => $date, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }

            return ['id' => $movement->id, 'amount' => $movement->amount, 'unit' => 'days'];
        });
    }

    public function reverseAbsence(BalanceMovement $subject, User $actor, string $reason): BalanceMovement
    {
        validator(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();

        return DB::transaction(function () use ($subject, $actor, $reason) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            $this->policies->authorize($actor, 'requests.correct');
            $original = BalanceMovement::where('company_id', $actor->company_id)->where('kind', 'ordinary_absence')->findOrFail($subject->id);
            $employee = Employee::where('company_id', $actor->company_id)->findOrFail($original->employee_id);
            $reversal = $this->post($employee, 'absence:reverse:'.$original->id, 'ordinary_absence_reversal', 'deduction', 'days', bcsub('0', $original->amount, 12), $original->effective_date->toDateString(), $original->metadata + ['original_movement_id' => $original->id],
                BalancePolicy::where('company_id', $actor->company_id)->findOrFail($original->balance_policy_id), $actor, $reason);
            DB::table('balance_absence_days')->where('company_id', $actor->company_id)->where('balance_movement_id', $original->id)->where('is_active', true)->update(['is_active' => false, 'reversed_at' => now(), 'updated_at' => now()]);

            return $reversal;
        });
    }
}
