<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BalanceMovement;
use App\Models\BalanceReviewItem;
use App\Models\CasualLeaveTracker;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\EmployeeStatusInterval;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeTimeBalance;
use App\Models\PermissionMonthlyBalance;
use App\Models\SickLeaveTracker;
use App\Organization\OrgService;
use App\Rbac\PermissionResolver;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceAdjustmentService;
use App\Services\Leave\BalanceCutoverService;
use App\Services\Leave\BalanceDebtService;
use App\Services\Leave\BalanceExitService;
use App\Services\Leave\BalanceObligationService;
use App\Services\Leave\BalanceReviewService;
use App\Services\Leave\EmployeeStatusIntervalService;
use App\Services\Leave\SickLeaveService;
use App\Services\Leave\WorkedTimeCreditService;
use App\Services\Permissions\PermissionSettlementService;
use App\WorkPolicies\BalancePolicyService;
use App\WorkPolicies\WorkPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BalanceAccountingController extends Controller
{
    public function __construct(private BalanceAccountingService $accounting, private BalancePolicyService $policies) {}

    private function target(Request $request, string $permission = 'balances.view'): Employee
    {
        $actor = $request->user();
        $data = $request->validate(['employee_id' => ['nullable', 'integer', 'min:1']]);
        $id = $data['employee_id'] ?? $actor->employee?->id;
        abort_unless($id, 422);
        // D02/F3: viewing one's own balance or previewing one's own request needs no grant. Every administrative permission is
        // checked for self-targets too, so self-administration works only for an authorized actor and never bypasses the check.
        $selfService = in_array($permission, ['balances.view', 'requests.submit_on_behalf'], true);
        if ((int) $id !== $actor->employee?->id || ! $selfService) {
            $this->policies->authorize($actor, $permission);
        }

        return Employee::where('company_id', $actor->company_id)->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);
        if (! $request->filled('employee_id') && ! $request->user()->employee) {
            return response()->json(['no_employee' => true]);
        }
        $employee = $this->target($request);
        $year = (int) ($data['year'] ?? substr(OrgService::today($employee->company_id), 0, 4));
        $asOf = min(OrgService::today($employee->company_id), "$year-12-31");
        $policy = $this->policies->resolve($employee->company_id, $asOf);
        $allocations = LeaveAllocation::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->with('leaveType')->get()->map(fn ($row) => [
            'id' => $row->id, 'category' => $row->leaveType->accountingCode(), 'allocated' => $row->allocated_days, 'carried' => $row->carried_over_days,
            'used' => $row->used_days, 'pending' => $row->pending_days, 'remaining' => $row->remainingExact(),
        ]);
        $reversed = BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('kind', 'administrative_reversal')->get()->pluck('metadata')->map(fn ($metadata) => $metadata['original_movement_id'])->flip();
        $canAwards = PermissionResolver::has($request->user(), 'balances.awards.manage');
        $movements = BalanceMovement::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereYear('effective_date', $year)->orderByDesc('effective_date')->orderByDesc('id')->get()
            ->map(fn ($row) => ['id' => $row->id, 'kind' => $row->kind, 'bucket' => $row->bucket, 'unit' => $row->unit, 'amount' => $row->amount, 'date' => $row->effective_date->toDateString(),
                'from' => $row->covered_from?->toDateString(), 'to' => $row->covered_to?->toDateString(), 'reason' => $row->reason,
                'can_cancel' => $canAwards && in_array($row->kind, ['admin_reward', 'admin_deduction'], true) && ! $reversed->has($row->id),
                'counter_unit' => array_key_exists('counter_before', $row->metadata) ? (in_array($row->bucket, ['compensatory', 'regular'], true) ? 'hours' : ($row->bucket === 'overtime' ? 'minutes' : 'days')) : null,
                // D07: the internal note is administrator-only; employees never receive it (key is null).
                'internal_note' => $canAwards ? $row->internal_note : null,
                'explanation' => array_intersect_key($row->metadata, array_flip(['field', 'annual_rate', 'source_year', 'original_grant_id', 'prior_rate', 'new_rate', 'counter_before', 'counter_after', 'currency', 'payroll_period']))]);
        $next = [];
        if ($policy && $employee->hire_date) {
            $today = OrgService::today($employee->company_id);
            $next = $this->accounting->futureGrants($employee, $year, $today);
        }

        $regular = null;
        $sickAllowance = null;
        $sickSettled = '0';
        if ($policy && $asOf >= "$year-01-01" && $employee->hire_date && $employee->hire_date->toDateString() <= $asOf) {
            $eligible = (! $employee->termination_date || $asOf <= $employee->termination_date->toDateString())
                && in_array(app(WorkPolicyService::class)->effectiveFor($employee->company_id, $employee->id, $asOf)['payment_basis'], $policy->rules['eligible_payment_bases'], true);
            $period = app(PermissionSettlementService::class)->allowancePeriod($policy->rules, $asOf);
            $used = '0';
            $pending = '0';
            foreach (PermissionMonthlyBalance::where('employee_id', $employee->id)->whereRaw('make_date(year,month,1) BETWEEN ? AND ?', [substr($period['from'], 0, 7).'-01', substr($period['to'], 0, 7).'-01'])->get() as $row) {
                $used = bcadd($used, bcmul($row->normal_used_hours, '60', 12), 12);
                $pending = bcadd($pending, bcmul($row->normal_pending_hours, '60', 12), 12);
            }
            $quota = $eligible ? (string) $policy->rules['regular_minutes'] : '0';
            $regular = $period + ['allocated_minutes' => $quota, 'used_minutes' => $used, 'pending_minutes' => $pending, 'available_minutes' => max('0', bcsub(bcsub($quota, $used, 12), $pending, 12))];
            if ($eligible && ($employee->hire_date->year < $year || $policy->rules['sick_grant_timing'])) {
                $sickAllowance = app(SickLeaveService::class)->allowance($employee, $year, $policy);
            }
        }
        $sick = SickLeaveTracker::where('employee_id', $employee->id)->where('year', $year)->first();
        if ($sick) {
            foreach (BalanceMovement::where('employee_id', $employee->id)->where('kind', 'opening_sick_settlement')->where('metadata->tracker_id', $sick->id)->get() as $entry) {
                $sickSettled = bcadd($sickSettled, $entry->amount, 12);
            }
            $last = BalanceMovement::where('employee_id', $employee->id)->where('kind', 'sick_year_end_settlement')->where('metadata->tracker_id', $sick->id)->latest('id')->first();
            if ($last) {
                $sickSettled = bcadd($sickSettled, $last->metadata['liability'], 12);
            }
        }

        $finalMarker = BalanceMovement::where('employee_id', $employee->id)->where('kind', 'end_service_marker')->latest('id')->first();
        $finalNeedsReview = $finalMarker && BalanceMovement::where('employee_id', $employee->id)->whereIn('bucket', ['annual', 'compensatory'])->where('id', '>', $finalMarker->id)->exists();
        $comp = CompensatoryBalance::where('employee_id', $employee->id)->first(['total_earned_hours', 'used_as_permission_hours', 'converted_to_leave_hours', 'pending_permission_hours']);

        // F19: months that share one Ramadan quota show the shared allocation once, on the first month, with the period they share.
        $svc = app(PermissionSettlementService::class);
        $seen = [];
        $regularPeriods = (PermissionMonthlyBalance::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->get(['month', 'normal_allocated_hours', 'normal_used_hours', 'normal_pending_hours']))->map(function ($row) use ($svc, $policy, $employee, $year, &$seen) {
            $date = sprintf('%04d-%02d-01', $year, $row->month);
            $period = $policy ? $svc->allowancePeriod($policy->rules, $date, $employee->company_id) : ['from' => $date, 'to' => $date];
            $shared = substr($period['from'], 0, 7) !== substr($period['to'], 0, 7);
            $first = ! isset($seen[$period['from']]);
            $seen[$period['from']] = true;

            return ['month' => $row->month, 'normal_allocated_hours' => $shared && ! $first ? '0.000000000000' : $row->normal_allocated_hours, 'normal_used_hours' => $row->normal_used_hours, 'normal_pending_hours' => $row->normal_pending_hours, 'shared_period' => $shared ? $period : null];
        })->values();

        $qualification = $this->accounting->activeQualification($employee);
        $manage = PermissionResolver::has($request->user(), 'balances.manage');
        $intervals = EmployeeStatusInterval::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->orderByDesc('effective_from')->orderByDesc('id')->get()
            ->map(fn ($row) => ['id' => $row->id, 'status' => $row->status, 'effective_from' => $row->effective_from->toDateString(), 'effective_to' => $row->effective_to?->toDateString(),
                'voided_at' => $row->voided_at?->toDateString(), 'reason' => $manage ? $row->reason : null, 'can_change' => $manage && $row->voided_at === null])->values();

        return response()->json(['sick_unsettled_days' => $sick ? bcsub($sick->total_penalty_deduction_days, $sickSettled, 12) : null, 'final_dues_review_required' => (bool) $finalNeedsReview, 'employee_id' => $employee->id, 'year' => $year, 'as_of' => $asOf, 'regular_current' => $regular, 'sick_allowance_preview' => $sickAllowance, 'sick_settled_days' => $sickSettled,
            'qualification' => $qualification ? ['kind' => $qualification->metadata['qualification_kind'] ?? null, 'effective_date' => $qualification->effective_date->toDateString(), 'verified_years' => $qualification->metadata['verified_years'] ?? null, 'evidence' => $manage ? ($qualification->metadata['evidence_reference'] ?? null) : null] : null,
            'status_intervals' => $intervals,
            'overtime' => OvertimeTimeBalance::where('employee_id', $employee->id)->first(['earned_minutes', 'used_minutes', 'pending_minutes']),
            'phase42_policy' => $policy?->id, 'allocations' => $allocations, 'movements' => $movements,
            'casual' => CasualLeaveTracker::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $year)->first(['max_quota_days', 'used_quota_days', 'pending_quota_days']),
            'sick' => $sick?->only(['policy_threshold_days', 'used_sick_days', 'excess_sick_days', 'total_penalty_deduction_days']), 'next_grants' => $next,
            'compensatory' => $comp ? $comp->toArray() + ['available_hours' => $comp->availableExact()] : null,
            'regular_periods' => $regularPeriods,
            // UAT-15: only a request that still stands can warn about the balance. Policy exceptions are recorded at
            // submission, so a cancelled or rejected request used to keep warning forever.
            'exceptions' => LeaveRequest::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereYear('start_date', $year)->whereIn('status', ['pending', 'approved'])->whereNotNull('policy_exceptions')->get(['id', 'start_date', 'status', 'policy_exceptions'])]);
    }

    public function preview(Request $request): JsonResponse
    {
        $employee = $this->target($request, 'requests.submit_on_behalf');
        $data = $request->validate(['leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->where('company_id', $employee->company_id)], 'start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'], 'special_event_date' => ['nullable', 'date_format:Y-m-d'],
            // V6 (V5-03): the private evidence reference travels only in a POST body, never in a URL that servers and proxies log.
            'evidence_reference' => $request->isMethod('POST') ? ['nullable', 'string', 'min:3', 'max:200', 'regex:/^[\p{L}\p{N} ._\/-]+$/u'] : ['nullable']]);
        // A GET never uses a reference found in its URL, so the preview contract stays ambiguous (blocking) for it.
        $data['evidence_reference'] = $request->isMethod('POST') ? ($data['evidence_reference'] ?? null) : null;

        return response()->json(['data' => $this->accounting->leavePreview($employee, LeaveType::where('company_id', $employee->company_id)->findOrFail($data['leave_type_id']), $data['start_date'], $data['end_date'], $data['special_event_date'] ?? null, $data['evidence_reference'])]);
    }

    public function employees(Request $request): JsonResponse
    {
        $this->policies->authorize($request->user(), 'balances.view');
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $search = trim($data['q'] ?? '');

        return response()->json(['data' => Employee::where('company_id', $request->user()->company_id)->when($search !== '', fn ($q) => $q->whereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", ['%'.mb_strtolower($search).'%']))->orderBy('id')->limit(50)->get(['id', 'uuid', 'first_name', 'last_name', 'hire_date'])]);
    }

    public function exceptions(Request $request): JsonResponse
    {
        $this->policies->authorize($request->user(), 'balances.view');
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100']]);
        $rows = DB::table('leave_requests as r')->join('employees as e', fn ($q) => $q->on('e.id', '=', 'r.employee_id')->on('e.company_id', '=', 'r.company_id'))->leftJoin('departments as d', fn ($q) => $q->on('d.id', '=', 'e.department_id')->on('d.company_id', '=', 'r.company_id'))
            ->where('r.company_id', $request->user()->company_id)->where('r.status', 'approved')->whereYear('r.start_date', $data['year'])->whereRaw('jsonb_array_length(r.policy_exceptions::jsonb) > 0')
            ->groupBy('e.id', 'e.first_name', 'e.last_name', 'd.id', 'd.name')->selectRaw("e.id as employee_id,e.first_name,e.last_name,d.id as department_id,d.name as department_name,COUNT(DISTINCT r.id) as approved_requests,COUNT(DISTINCT r.id) FILTER (WHERE r.policy_exceptions::jsonb @> '[{\"code\":\"casual_limit\"}]'::jsonb) as casual_exceptions")->orderBy('e.id')->get();

        return response()->json(['department_basis' => 'current_department', 'data' => $rows]);
    }

    /** Open accounting items awaiting reviewed correction. Carries no salary or private detail. */
    public function reviewItems(Request $request): JsonResponse
    {
        $this->policies->authorize($request->user(), 'balances.manage');
        $data = $request->validate(['status' => ['nullable', 'in:open,resolved']]);

        return response()->json(['data' => BalanceReviewItem::where('company_id', $request->user()->company_id)->where('status', $data['status'] ?? 'open')
            ->orderByDesc('last_seen_at')->limit(200)->get(['id', 'employee_id', 'balance_policy_id', 'kind', 'year', 'status', 'detail', 'occurrences', 'last_seen_at'])]);
    }

    public function recordStatusInterval(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $actor = $this->policies->authorize($request->user(), 'balances.manage', true);
            $employee = $this->target($request, 'balances.manage');
            $data = $request->validate(['status' => ['required', 'in:on_leave,suspended'], 'effective_from' => ['required', 'date_format:Y-m-d'], 'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['sometimes', 'boolean']]);

            return response()->json(['data' => app(EmployeeStatusIntervalService::class)->record($actor, $employee, $data['status'], $data['effective_from'], $data['effective_to'] ?? null, $data['reason'], (bool) ($data['confirm'] ?? false))]);
        });
    }

    public function changeStatusInterval(Request $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id) {
            $actor = $this->policies->authorize($request->user(), 'balances.manage', true);
            $data = $request->validate(['effective_to' => ['nullable', 'date_format:Y-m-d'], 'void' => ['sometimes', 'boolean'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['sometimes', 'boolean']]);

            return response()->json(['data' => app(EmployeeStatusIntervalService::class)->change($actor, $id, $data['effective_to'] ?? null, (bool) ($data['void'] ?? false), $data['reason'], (bool) ($data['confirm'] ?? false))]);
        });
    }

    public function resolveReviewItem(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['evidence' => ['nullable', 'string', 'max:2000'],
            // R13 (owner decision, modified option B): structured outcomes for the guarded qualification-debt review.
            'outcome' => ['nullable', 'in:corrected,verified_valid,adjusted,verified_unaffected'],
            'correction_movement_id' => ['nullable', 'integer', 'min:1'],
            'acknowledged_amount' => ['nullable', 'regex:/^\d{1,8}(\.\d{1,12})?$/'],
            'source_movement_id' => ['nullable', 'integer', 'min:1'],
            'adjustment_amount' => ['nullable', BalanceAccountingService::ANNUAL_ADJUSTMENT_AMOUNT],
            'review_occurrence' => ['nullable', 'integer', 'min:1'],
            'allocation_id' => ['nullable', 'integer', 'min:1'],
            'verified_allocation_days' => ['nullable', BalanceAccountingService::ANNUAL_ADJUSTMENT_AMOUNT],
            'affected_from' => ['nullable', 'date_format:Y-m-d'],
            'affected_to' => ['nullable', 'date_format:Y-m-d']]);

        return DB::transaction(function () use ($request, $id, $data) {
            $actor = $this->policies->authorize($request->user(), 'balances.manage', true);
            $outcome = array_intersect_key($data, array_flip(['outcome', 'correction_movement_id', 'acknowledged_amount', 'source_movement_id',
                'allocation_id', 'verified_allocation_days', 'affected_from', 'affected_to', 'adjustment_amount', 'review_occurrence']));

            return response()->json(['data' => app(BalanceReviewService::class)->resolve($actor, $id, $data['evidence'] ?? null, $outcome ?: null)->only(['id', 'kind', 'status', 'resolved_at', 'resolution_note'])]);
        });
    }

    /** D03: evidenced correction of an imported sick settlement. Amounts are the HR-evidenced split, never inferred. */
    public function correctSickSettlement(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $actor = $this->policies->authorize($request->user(), 'balances.manage', true);
            $employee = $this->target($request, 'balances.manage');
            $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'annual_restore_days' => ['required', 'regex:/^\d{1,8}(\.\d{1,12})?$/'], 'payroll_reverse_days' => ['required', 'regex:/^\d{1,8}(\.\d{1,12})?$/'], 'evidence' => ['required', 'string', 'min:10', 'max:2000'],
                'confirm' => ['sometimes', 'boolean'], 'preview_fingerprint' => ['nullable', 'string', 'size:32']]);

            return response()->json(['data' => app(SickLeaveService::class)->correctImportedSettlement($employee, $data['year'], $data['annual_restore_days'], $data['payroll_reverse_days'], $data['evidence'], $actor, (bool) ($data['confirm'] ?? false), $data['preview_fingerprint'] ?? null)]);
        });
    }

    public function grant(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $this->policies->authorize($request->user(), 'balances.manage', true);
            $employee = $this->target($request, 'balances.manage');
            // D16: a manual grant run is an entry point into the automatic engine, so it needs the same reviewed cutover gate.
            app(BalanceCutoverService::class)->assertEngineAllowed($employee);
            $data = $request->validate(['as_of' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OrgService::today($employee->company_id)]]);

            return response()->json(['data' => $this->accounting->grantDue($employee, $data['as_of'])]);
        });
    }

    public function permissionPreview(Request $request): JsonResponse
    {
        $employee = $this->target($request, 'requests.submit_on_behalf');
        $data = $request->all();
        foreach (['start_time', 'end_time'] as $field) {
            if (isset($data[$field]) && preg_match('/^\d{2}:\d{2}$/', $data[$field])) {
                $data[$field] .= ':00';
            }
        }

        return response()->json(['data' => app(PermissionSettlementService::class)->preview($employee, $data)]);
    }

    public function adjust(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $this->policies->authorize($request->user(), 'balances.manage', true);
            $employee = $this->target($request, 'balances.manage');
            $data = $request->validate(['amount' => ['required', BalanceAccountingService::ANNUAL_ADJUSTMENT_AMOUNT], 'year' => ['required', 'integer', 'between:2000,2100'], 'effective_date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'source_key' => ['required', 'uuid'], 'confirm' => ['sometimes', 'boolean']]);
            $policy = $this->policies->resolve($employee->company_id, $data['effective_date']);
            abort_unless($policy, 409);
            if (! ($data['confirm'] ?? false)) {
                $row = LeaveAllocation::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('year', $data['year'])->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))->first();
                $preview = app(BalanceAdjustmentService::class)->adjust($employee, $request->user(), ['bucket' => 'annual', 'field' => 'allocated_days', 'delta' => $data['amount'], 'year' => $data['year'], 'effective_date' => $data['effective_date'], 'reason' => $data['reason'], 'source_key' => $data['source_key']]);
                $result = collect($preview['effects']['years'] ?? [])->firstWhere('year', $data['year']);

                return response()->json(['data' => ['preview' => true, 'before' => $row?->remainingExact() ?? '0', 'after' => $result['remaining'] ?? bcadd($row?->remainingExact() ?? '0', $data['amount'], 12), 'effects' => $preview['effects'] ?? []]]);
            }
            $row = $this->accounting->adjustAnnual($employee, $request->user(), $data['year'], $data['amount'], $data['effective_date'], $policy, 'adjust:'.$data['source_key'], $data['reason']);

            return response()->json(['data' => ['id' => $row->id, 'amount' => $row->amount]]);
        });
    }

    public function qualify(Request $request): JsonResponse
    {
        $employee = $this->target($request, 'balances.manage');
        $row = $this->accounting->qualify($employee, $request->user(), $request->all());

        return response()->json(['data' => ['id' => $row->id, 'effective_date' => $row->effective_date->toDateString()]]);
    }

    public function correctQualification(Request $request): JsonResponse
    {
        $employee = $this->target($request, 'balances.manage');

        return response()->json(['data' => $this->accounting->correctQualification($employee, $request->user(), $request->all())]);
    }

    public function adjustCounter(Request $request): JsonResponse
    {
        $employee = $this->target($request, 'balances.manage');

        return response()->json(['data' => app(BalanceAdjustmentService::class)->adjust($employee, $request->user(), $request->all())]);
    }

    public function administrative(Request $request): JsonResponse
    {
        $employee = $this->target($request, 'balances.awards.manage');
        $row = app(BalanceObligationService::class)->administrative($employee, $request->user(), $request->all());

        return response()->json(['data' => ['id' => $row->id, 'amount' => $row->amount, 'unit' => $row->unit]]);
    }

    public function endService(Request $request): JsonResponse
    {
        return response()->json(['data' => app(BalanceExitService::class)->settle($this->target($request, 'balances.manage'), $request->user(), $request->all())]);
    }

    public function debt(Request $request): JsonResponse
    {
        return response()->json(['data' => app(BalanceDebtService::class)->settle($this->target($request, 'balances.manage'), $request->user(), $request->all())]);
    }

    public function workedTime(Request $request): JsonResponse
    {
        return response()->json(['data' => app(WorkedTimeCreditService::class)->credit($this->target($request, 'balances.manage'), $request->user(), $request->all())]);
    }

    public function reverseWorkedTime(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $row = app(WorkedTimeCreditService::class)->reverse($request->user(), $id, $data['reason']);

        return response()->json(['data' => ['id' => $row->id]]);
    }

    public function reconcileRates(Request $request): JsonResponse
    {
        $this->policies->authorize($request->user(), 'balances.manage');
        $data = $request->validate(['as_of' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OrgService::today($request->user()->company_id)], 'confirm' => ['sometimes', 'boolean'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);

        return response()->json(['data' => $this->accounting->reconcileRates($this->target($request, 'balances.manage'), $data['as_of'], $data['confirm'] ?? false, $request->user(), $data['reason'])]);
    }

    public function cancelDebt(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        app(BalanceDebtService::class)->cancel($request->user(), $id, $data['reason']);

        return response()->json(['data' => ['id' => $id]]);
    }

    public function absence(Request $request, int $id): JsonResponse
    {
        $subject = LeaveRequest::where('company_id', $request->user()->company_id)->findOrFail($id);

        return response()->json(['data' => app(BalanceObligationService::class)->classifyAbsence($subject, $request->user(), $request->all())]);
    }

    public function reverseAbsence(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $subject = BalanceMovement::where('company_id', $request->user()->company_id)->findOrFail($id);

        return response()->json(['data' => ['id' => app(BalanceObligationService::class)->reverseAbsence($subject, $request->user(), $data['reason'])->id]]);
    }

    public function cancelAdministrative(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $row = BalanceMovement::where('company_id', $request->user()->company_id)->findOrFail($id);
        $reversal = app(BalanceObligationService::class)->cancelAdministrative($row, $request->user(), $data['reason']);

        return response()->json(['data' => ['id' => $reversal->id]]);
    }

    public function closeYear(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $this->policies->authorize($request->user(), 'balances.manage', true);
            $employee = $this->target($request, 'balances.manage');
            $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2099']]);
            abort_unless(OrgService::today($employee->company_id) > $data['year'].'-12-31', 409);
            // D16: manual close-year runs the automatic carryover/grant engine, so it needs the same reviewed cutover gate.
            app(BalanceCutoverService::class)->assertEngineAllowed($employee);
            $movement = $this->accounting->carryover($employee, $data['year']);
            $this->accounting->grantDue($employee, ($data['year'] + 1).'-01-01');

            return response()->json(['data' => ['id' => $movement?->id]]);
        });
    }

    public function emergency(Request $request, int $id): JsonResponse
    {
        $subject = LeaveRequest::where('company_id', $request->user()->company_id)->findOrFail($id);
        $row = $this->accounting->emergency($subject, $request->user(), $request->all());

        return response()->json(['data' => ['id' => $row->id, 'amount' => $row->amount, 'unit' => $row->unit]]);
    }
}
