<?php

namespace App\Services\Leave;

use App\Models\BalanceMovement;
use App\Models\CasualLeaveTracker;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeTimeBalance;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\SickLeaveTracker;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Support\Facades\DB;

class BalanceAdjustmentService
{
    public function __construct(private BalancePolicyService $policies, private AuditLogger $audit) {}

    public function adjust(Employee $employee, User $actor, array $data, string $permission = 'balances.manage'): array
    {
        $data = validator($data, ['bucket' => ['required', 'in:annual,casual,sick,regular,compensatory,overtime'], 'field' => ['required', 'string'], 'delta' => ['required', 'regex:/^-?\d{1,8}(\.\d{1,12})?$/'],
            'effective_date' => ['required', 'date_format:Y-m-d'], 'year' => ['required', 'integer', 'between:2000,2100'], 'month' => ['nullable', 'integer', 'between:1,12'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'source_key' => ['required', 'uuid'], 'confirm' => ['sometimes', 'boolean'], 'evidence' => ['nullable', 'string', 'min:10', 'max:1000'], 'confirmed_unpaid' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($employee, $actor, $data, $permission) {
            $actor = $this->policies->authorize($actor, $permission, true);
            abort_unless($employee->company_id === $actor->company_id, 404);
            $policy = $this->policies->resolve($employee->company_id, $data['effective_date']);
            abort_unless($policy, 409);
            $key = 'counter:'.$data['source_key'];
            if ($old = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', $key)->first()) {
                abort_unless($old->employee_id === $employee->id && $old->bucket === $data['bucket'] && ($old->metadata['input'] ?? null) === array_diff_key($data, ['confirm' => true]), 409);

                return ['id' => $old->id, 'unchanged' => true];
            }
            $bucket = $data['bucket'];
            $field = $data['field'];
            $allowed = ['annual' => ['allocated_days', 'carried_over_days', 'used_days', 'pending_days'], 'casual' => ['used_quota_days', 'pending_quota_days'],
                'sick' => ['policy_threshold_days', 'used_sick_days'], 'regular' => ['normal_used_hours', 'normal_pending_hours'],
                'compensatory' => ['total_earned_hours', 'used_as_permission_hours', 'pending_permission_hours', 'converted_to_leave_hours'], 'overtime' => ['earned_minutes', 'used_minutes', 'pending_minutes']];
            abort_unless(in_array($field, $allowed[$bucket], true), 422);
            Employee::where('company_id', $actor->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $scope = ['company_id' => $actor->company_id, 'employee_id' => $employee->id];
            $model = match ($bucket) {
                'annual' => LeaveAllocation::class,'casual' => CasualLeaveTracker::class,'sick' => SickLeaveTracker::class,'regular' => PermissionMonthlyBalance::class,'compensatory' => CompensatoryBalance::class,'overtime' => OvertimeTimeBalance::class
            };
            if (in_array($bucket, ['annual', 'casual', 'sick', 'regular'], true)) {
                $scope['year'] = $data['year'];
            }
            if ($bucket === 'annual') {
                $scope['leave_type_id'] = LeaveType::where('company_id', $actor->company_id)->accountingCategory('ANNUAL')->firstOrFail()->id;
            }
            if ($bucket === 'regular') {
                abort_unless(isset($data['month']), 422);
                $scope['month'] = $data['month'];
            }
            $row = $model::where($scope)->lockForUpdate()->first();
            $delta = (string) $data['delta'];
            if (in_array($bucket, ['compensatory', 'regular'], true)) {
                abort_unless(bccomp($delta, bcround($delta, 0), 12) === 0, 422, 'Time corrections use whole minutes.');
            }
            if (in_array($bucket, ['compensatory', 'regular'], true)) {
                $delta = bcdiv($delta, '60', 12);
            }
            if ($bucket === 'overtime') {
                abort_unless($policy->rules['overtime_minutes_basis'] === 'approved_unpaid_raw_minutes' && bccomp($delta, bcround($delta, 0), 12) === 0, 422);
                if ($field === 'earned_minutes') {
                    abort_unless(($data['confirmed_unpaid'] ?? false) && isset($data['evidence']), 422, 'Approved unpaid raw-time evidence is required.');
                }
            }
            $before = (string) ($row?->$field ?? '0');
            $after = bcadd($before, $delta, 12);
            if ($row && bccomp($delta, '0', 12) < 0 && ! in_array($field, ['allocated_days', 'carried_over_days', 'policy_threshold_days', 'total_earned_hours', 'earned_minutes'], true)) {
                $attributed = '0';
                foreach ([LeaveRequest::class, PermissionRequest::class] as $requestModel) {
                    foreach ($requestModel::where('employee_id', $employee->id)->whereIn('status', ['pending', 'approved'])->whereNotNull('balance_postings')->get(['balance_postings']) as $request) {
                        foreach ($request->balance_postings as $posting) {
                            if ($posting['model'] === $model && $posting['id'] === $row->id && isset($posting['changes'][$field])) {
                                $attributed = bcadd($attributed, ($posting['version'] ?? 1) === 2 ? $posting['changes'][$field] : bcdiv((string) $posting['changes'][$field], '100', 12), 12);
                            }
                        }
                    }
                }
                abort_if(bccomp($after, $attributed, 12) < 0, 409, 'Correct the original active request before removing its attributed consumption or reservation.');
            }
            abort_if(! ($bucket === 'annual' && in_array($field, ['allocated_days', 'carried_over_days'], true)) && bccomp($after, '0', 12) < 0, 422);
            if ($row instanceof CompensatoryBalance) {
                $availableAfter = bcadd($row->availableExact(), $field === 'total_earned_hours' ? $delta : bcsub('0', $delta, 12), 12);
                abort_if(bccomp($availableAfter, '0', 12) < 0, 422, 'A time adjustment cannot consume an unrelated reserved balance.');
            }
            if ($row instanceof OvertimeTimeBalance) {
                abort_if($row->availableMinutes() + ($field === 'earned_minutes' ? (int) $delta : -(int) $delta) < 0, 422);
            }
            if (! ($data['confirm'] ?? false)) {
                DB::beginTransaction();
                try {
                    $this->adjust($employee, $actor, array_replace($data, ['confirm' => true]), $permission);
                    $years = LeaveAllocation::where('employee_id', $employee->id)->where('year', '>=', $data['year'])->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))->orderBy('year')->get()->map(fn ($allocation) => ['year' => $allocation->year, 'remaining' => $allocation->remainingExact(), 'carried' => $allocation->carried_over_days])->all();
                    $payroll = '0';
                    foreach (BalanceMovement::where('employee_id', $employee->id)->whereIn('kind', ['sick_payroll_obligation', 'sick_payroll_reversal'])->where('metadata->year', $data['year'])->get() as $entry) {
                        $payroll = bcadd($payroll, $entry->amount, 12);
                    }
                    $effects = ['years' => $years, 'sick_payroll_days' => $payroll];
                } finally {
                    DB::rollBack();
                }

                return ['preview' => true, 'before' => $before, 'after' => $after, 'effects' => $effects, 'stored_unit' => in_array($bucket, ['compensatory', 'regular'], true) ? 'hours' : ($bucket === 'overtime' ? 'minutes' : 'days')];
            }
            if (! $row) {
                $defaults = match ($bucket) {
                    'annual' => ['allocated_days' => '0'],'casual' => ['max_quota_days' => $policy->rules['casual_cap_days']],
                    'sick' => ['policy_threshold_days' => $field === 'policy_threshold_days' ? '0' : app(SickLeaveService::class)->allowance($employee, $data['year'], $policy)], 'regular' => ['normal_allocated_hours' => bcdiv((string) $policy->rules['regular_minutes'], '60', 12)],default => []
                };
                $row = $model::firstOrCreate($scope, $defaults);
                $row = $model::whereKey($row->id)->lockForUpdate()->firstOrFail();
            }
            $row->$field = $bucket === 'overtime' ? (int) bcround($after, 0) : $after;
            if ($row instanceof CompensatoryBalance) {
                abort_if(bccomp($row->availableExact(), '0', 12) < 0, 422, 'A time adjustment cannot consume an unrelated reserved balance.');
            }
            if ($row instanceof OvertimeTimeBalance) {
                abort_if($row->availableMinutes() < 0, 422);
            }
            if ($row instanceof SickLeaveTracker) {
                $row->balance_policy_id ??= $policy->id;
            }
            $row->save();
            $movement = BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy->id, 'leave_allocation_id' => $bucket === 'annual' ? $row->id : null, 'source_key' => $key, 'kind' => 'manual_counter_adjustment', 'bucket' => $bucket,
                'unit' => in_array($bucket, ['compensatory', 'regular', 'overtime'], true) ? 'minutes' : 'days', 'amount' => $data['delta'], 'effective_date' => $data['effective_date'], 'created_by' => $actor->id, 'reason' => $data['reason'],
                'metadata' => ['input' => array_diff_key($data, ['confirm' => true]), 'field' => $field, 'counter_before' => $before, 'counter_after' => $after, 'year' => $data['year'], 'row_id' => $row->id]]);
            if ($row instanceof SickLeaveTracker) {
                app(SickLeaveService::class)->syncDeferred($row, notify: false);
            }
            if ($bucket === 'annual') {
                app(BalanceAccountingService::class)->reconcileClosedYear($employee, $data['year'], notify: false);
            }
            $this->audit->record('balance.manual_counter_adjustment', $movement, ['counter' => $before], ['counter' => $after, 'field' => $field], $actor, $data['reason']);

            return ['id' => $movement->id, 'before' => $before, 'after' => $after];
        });
    }
}
