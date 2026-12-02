<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CasualLeaveTracker;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Models\SickLeaveTracker;
use App\Rbac\PermissionResolver;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Phase 4.1 correction: the balance records an HR correction may charge, so a historical request can be reconciled
 * from the screen instead of by knowing internal table ids. Read only; the correction itself stays on the existing
 * cancel path with its evidence, audit entry and postings.
 */
class BalanceReconciliationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless(PermissionResolver::has($actor, 'requests.correct'), 403);

        $data = $request->validate([
            'request_type' => ['required', 'string', Rule::in(['leave', 'permission'])],
            'request_id' => ['required', 'integer'],
        ]);

        $companyId = (int) app(TenantContext::class)->id();

        $record = $data['request_type'] === 'leave'
            ? LeaveRequest::with(['employee', 'leaveType'])->where('company_id', $companyId)->find($data['request_id'])
            : PermissionRequest::with('employee')->where('company_id', $companyId)->find($data['request_id']);

        abort_unless($record && $record->employee, 404);

        $employee = $record->employee;
        $year = (int) ($data['request_type'] === 'leave' ? $record->start_date?->year : $record->date?->year);
        $month = (int) ($data['request_type'] === 'leave' ? $record->start_date?->month : $record->date?->month);

        return response()->json([
            'request_type' => $data['request_type'],
            'employee' => [
                'id' => (int) $employee->id,
                'name' => trim($employee->first_name.' '.$employee->last_name),
            ],
            'buckets' => $data['request_type'] === 'leave'
                ? $this->leaveBuckets($record, $employee, $year)
                : $this->permissionBuckets($record, $employee, $year, $month),
        ]);
    }

    /**
     * The leave buckets this request's own leave type can charge, with the records that exist for the year.
     *
     * @return list<array<string, mixed>>
     */
    private function leaveBuckets(LeaveRequest $request, Employee $employee, int $year): array
    {
        $code = (string) $request->leaveType?->accountingCode();
        $buckets = [];

        if ($code === 'CASUAL') {
            $buckets[] = $this->bucket('casual', 'days', ['used_quota_days', 'pending_quota_days'],
                CasualLeaveTracker::where('company_id', $request->company_id)->where('employee_id', $employee->id)
                    ->where('year', $year)->orderBy('month')->get());
        } elseif ($code === 'SICK') {
            $buckets[] = $this->bucket('sick', 'days', ['used_sick_days', 'excess_sick_days', 'total_penalty_deduction_days'],
                SickLeaveTracker::where('company_id', $request->company_id)->where('employee_id', $employee->id)
                    ->where('year', $year)->orderBy('month')->get());
        }

        if ($code === 'ANNUAL' || (bool) $request->leaveType?->deducts_from_annual_balance) {
            $buckets[] = $this->bucket('annual', 'days', ['used_days', 'pending_days'],
                LeaveAllocation::where('company_id', $request->company_id)->where('employee_id', $employee->id)
                    ->where('year', $year)->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))
                    ->orderBy('id')->get());
        }

        return array_values(array_filter($buckets, fn (array $bucket) => $bucket['records'] !== []));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function permissionBuckets(PermissionRequest $request, Employee $employee, int $year, int $month): array
    {
        if ($request->type === 'normal') {
            return array_values(array_filter([
                $this->bucket('normal', 'hours', ['normal_used_hours', 'normal_pending_hours'],
                    PermissionMonthlyBalance::where('company_id', $request->company_id)->where('employee_id', $employee->id)
                        ->where('year', $year)->where('month', $month)->get()),
            ], fn (array $bucket) => $bucket['records'] !== []));
        }

        if ($request->type === 'compensatory') {
            return array_values(array_filter([
                $this->bucket('compensatory', 'hours', ['used_as_permission_hours'],
                    CompensatoryBalance::where('company_id', $request->company_id)->where('employee_id', $employee->id)
                        ->orderByDesc('id')->limit(20)->get()),
            ], fn (array $bucket) => $bucket['records'] !== []));
        }

        return [];
    }

    /**
     * @param  list<string>  $fields
     * @param  Collection<int, mixed>  $rows
     * @return array<string, mixed>
     */
    private function bucket(string $bucket, string $unit, array $fields, $rows): array
    {
        return [
            'bucket' => $bucket,
            'unit' => $unit,
            'records' => $rows->map(fn ($row) => [
                'id' => (int) $row->id,
                'year' => (int) $row->year,
                'month' => $row->month === null ? null : (int) $row->month,
                'values' => array_map(fn (string $field) => (float) $row->$field, $fields),
            ])->values()->all(),
        ];
    }
}
