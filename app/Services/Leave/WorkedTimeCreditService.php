<?php

namespace App\Services\Leave;

use App\Models\BalanceMovement;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\OvertimeTimeBalance;
use App\Models\User;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use App\WorkPolicies\BalancePolicyService;
use App\WorkPolicies\WorkPolicyService;
use Illuminate\Support\Facades\DB;

class WorkedTimeCreditService
{
    public function __construct(private BalancePolicyService $policies, private AuditLogger $audit) {}

    public function credit(Employee $subject, User $actor, array $data): array
    {
        $data = validator($data, ['target' => ['required', 'in:compensatory,overtime'], 'worked_minutes' => ['required', 'integer', 'min:1', 'max:1000000'],
            'source_reference' => ['required', 'string', 'min:5', 'max:200'], 'confirmed_unpaid' => ['required', 'accepted'], 'evidence' => ['required', 'string', 'min:10', 'max:1000'],
            'effective_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OrgService::today($actor->company_id)], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($subject, $actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            $employee = Employee::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($subject->id);
            $policy = $this->policies->resolve($actor->company_id, $data['effective_date']);
            abort_unless($policy, 409);
            $key = 'worked:'.hash('sha256', mb_strtolower(trim($data['source_reference'])));
            $input = array_diff_key($data, ['confirm' => true]);
            if ($prior = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', $key)->first()) {
                abort_unless($prior->employee_id === $employee->id && $prior->metadata['input'] === $input, 409, 'This worked-time source already has a disposition.');

                return ['id' => $prior->id, 'unchanged' => true];
            }
            $comp = $data['target'] === 'compensatory';
            if ($comp) {
                abort_unless(in_array(app(WorkPolicyService::class)->effectiveFor($actor->company_id, $employee->id, $data['effective_date'])['payment_basis'], $policy->rules['eligible_payment_bases'], true), 422, 'Hourly actual hours cannot become monthly-package compensatory grants.');
                abort_if($policy->rules['compensatory_expiry_months'] !== null, 409, 'Confirm source expiry handling before crediting expiring time.');
            } else {
                abort_unless($policy->rules['overtime_minutes_basis'] === 'approved_unpaid_raw_minutes', 409);
            }
            abort_unless($employee->hire_date && $employee->hire_date->toDateString() <= $data['effective_date'] && (! $employee->termination_date || $employee->termination_date->toDateString() >= $data['effective_date']), 422);
            $amount = bcmul((string) $data['worked_minutes'], $comp ? (string) $policy->rules['compensatory_credit_factor'] : '1', 12);
            abort_unless(bccomp($amount, bcround($amount, 0), 12) === 0, 422);
            if (! ($data['confirm'] ?? false)) {
                return ['preview' => true, 'amount' => $amount, 'unit' => 'minutes'];
            }
            $model = $comp ? CompensatoryBalance::class : OvertimeTimeBalance::class;
            $field = $comp ? 'total_earned_hours' : 'earned_minutes';
            $row = $model::firstOrCreate(['company_id' => $actor->company_id, 'employee_id' => $employee->id]);
            $row = $model::whereKey($row->id)->lockForUpdate()->firstOrFail();
            $before = (string) $row->$field;
            $delta = $comp ? bcdiv($amount, '60', 12) : $amount;
            $row->$field = $comp ? bcadd($before, $delta, 12) : (int) bcadd($before, $delta, 0);
            $row->save();
            $movement = BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy->id, 'source_key' => $key, 'kind' => 'worked_time_credit', 'bucket' => $data['target'], 'unit' => 'minutes', 'amount' => $amount,
                'effective_date' => $data['effective_date'], 'created_by' => $actor->id, 'reason' => $data['reason'], 'metadata' => ['input' => $input, 'row_id' => $row->id, 'field' => $field, 'stored_delta' => $delta, 'counter_before' => $before, 'counter_after' => (string) $row->$field]]);
            $this->audit->record('balance.worked_time_credit', $movement, ['counter' => $before], ['counter' => (string) $row->$field], $actor, $data['reason']);

            return ['id' => $movement->id, 'amount' => $movement->amount];
        });
    }

    public function reverse(User $actor, int $id, string $reason): BalanceMovement
    {
        validator(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();

        return DB::transaction(function () use ($actor, $id, $reason) {
            $actor = $this->policies->authorize($actor, 'balances.manage', true);
            $original = BalanceMovement::where('company_id', $actor->company_id)->where('kind', 'worked_time_credit')->findOrFail($id);
            if ($prior = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', 'worked:reverse:'.$id)->first()) {
                return $prior;
            }
            Employee::where('company_id', $actor->company_id)->whereKey($original->employee_id)->lockForUpdate()->firstOrFail();
            $comp = $original->bucket === 'compensatory';
            $model = $comp ? CompensatoryBalance::class : OvertimeTimeBalance::class;
            $row = $model::where('employee_id', $original->employee_id)->lockForUpdate()->findOrFail($original->metadata['row_id']);
            $available = $comp ? $row->availableExact() : (string) $row->availableMinutes();
            $delta = $original->metadata['stored_delta'];
            abort_if(bccomp($available, $delta, 12) < 0, 409, 'Reconcile consumption and reservations before reversing the worked-time source.');
            $field = $original->metadata['field'];
            $row->$field = $comp ? bcsub($row->$field, $delta, 12) : (int) bcsub((string) $row->$field, $delta, 0);
            $row->save();
            $reversal = BalanceMovement::create(['employee_id' => $original->employee_id, 'balance_policy_id' => $original->balance_policy_id, 'source_key' => 'worked:reverse:'.$id, 'kind' => 'worked_time_reversal', 'bucket' => $original->bucket, 'unit' => 'minutes', 'amount' => bcsub('0', $original->amount, 12),
                'effective_date' => $original->effective_date, 'created_by' => $actor->id, 'reason' => $reason, 'metadata' => ['original_movement_id' => $id]]);
            $this->audit->record('balance.worked_time_reversal', $reversal, null, ['original_movement_id' => $id], $actor, $reason);

            return $reversal;
        });
    }
}
