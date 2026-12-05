<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Leave\ActionLeaveRequestRequest;
use App\Http\Requests\Api\V1\Leave\StoreLeaveRequestRequest;
use App\Http\Resources\Api\V1\LeaveRequestResource;
use App\Models\ApprovalWorkflow;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\CasualLeaveTracker;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OrgPosition;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\LeaveDayCalculator;
use App\Services\Notification\WorkflowNotificationService;
use App\Services\Workflow\ApprovalWorkflowGenerator;
use App\Services\Workflow\ApprovalWorkflowTransitionService;
use App\Services\Workflow\RequestBalancePostings;
use App\WorkPolicies\BalancePolicyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class LeaveRequestController extends Controller
{
    public function __construct(
        protected LeaveDayCalculator $dayCalculator,
        protected ApprovalWorkflowGenerator $workflowGenerator,
        protected ApprovalWorkflowTransitionService $transitionService,
        protected WorkflowNotificationService $notificationService,
        protected AuditLogger $auditLogger
    ) {}

    public function resolveLegacy(Request $request, ApprovalWorkflow $workflow): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->company_id === $workflow->company_id && PermissionResolver::has($actor, 'requests.resolve'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000'],
            'balance_resolution' => ['sometimes', 'in:no_usage,already_settled'],
            'evidence' => ['required_with:balance_resolution', 'string', 'min:10', 'max:1000']]);
        DB::transaction(function () use ($workflow, $actor, $data) {
            $workflow = ApprovalWorkflow::lockForUpdate()->findOrFail($workflow->id);
            $subject = $workflow->approvable()->where('company_id', $actor->company_id)->lockForUpdate()->firstOrFail();
            abort_if($subject->employee?->user_id === $actor->id, 403);
            abort_unless($workflow->submitted_by_user_id === null && $workflow->status === 'pending' && $subject->status === 'pending', 409);
            if (isset($data['balance_resolution'])) {
                abort_unless(PermissionResolver::has($actor, 'requests.correct'), 403);
                abort_unless($subject->balance_postings === null, 409);
                $subject->balance_postings = [];
                $subject->save();
                $this->auditLogger->record('workflow.balance_reconciled', $subject, ['status' => 'pending'], $data, $actor, $data['reason']);
            }
            $steps = $workflow->steps()->get()->keyBy('step_order');
            abort_if($steps->contains(fn ($step) => in_array($step->status, ['rejected', 'cancelled'], true)), 409, 'A terminal decision already exists. Use administrative cancellation.');
            $before = $workflow->only(['current_step_order', 'total_steps']);
            $last = max((int) $steps->keys()->max(), $workflow->total_steps);
            $order = 1;
            while ($steps->has($order) && in_array($steps[$order]->status, ['approved', 'skipped'], true)) {
                $order++;
            }
            $pending = $steps->get($order);
            if ($pending) {
                abort_unless($pending->status === 'pending', 409);
                if ($workflow->current_step_order === $order && $workflow->total_steps === $last) {
                    abort_unless(isset($data['balance_resolution']), 409);

                    return;
                }
            } else {
                $pending = $workflow->steps()->create(['step_order' => $order, 'role_type' => 'administrative_resolution', 'status' => 'pending']);
                $last = max($last, $order);
            }
            $workflow->update(['current_step_order' => $pending->step_order, 'total_steps' => $last]);
            $this->auditLogger->record('workflow.legacy_resolved', $workflow, $before, $workflow->only(['current_step_order', 'total_steps']) + ['step_id' => $pending->id], $actor, $data['reason']);
            // Phase 4.1.D: whoever now owns the step hears about it.
            $this->notificationService->notifyNextApprover($workflow->fresh(['steps.approverEmployee.user']));
        });

        return response()->json(['message' => 'Legacy workflow resolved.']);
    }

    public function configureExecutiveLeave(Request $request, int $position): JsonResponse
    {
        $actor = $request->user();
        abort_unless(PermissionResolver::has($actor, 'approval_workflows.manage'), 403);
        $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = $request->boolean('enabled');
        DB::transaction(function () use ($position, $actor, $enabled) {
            $record = OrgPosition::where('company_id', $actor->company_id)->where('kind', 'position')->where('status', 'active')->lockForUpdate()->findOrFail($position);
            $before = (bool) $record->executive_leave_recording;
            if ($before !== $enabled) {
                $record->executive_leave_recording = $enabled;
                $record->save();
                $this->auditLogger->record('workflow.executive_leave_configured', $record, ['enabled' => $before], ['enabled' => $enabled], $actor);
            }
        });

        return response()->json(['enabled' => $enabled]);
    }

    /**
     * List leave requests.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $query = LeaveRequest::with(['employee', 'leaveType', 'project', 'workflow.steps.approverEmployee', 'workflow.steps.actionedBy']);

        if ($request->boolean('mine')) {
            // Phase 4.1.C: the requester's own list, whatever the caller's broader view permission allows.
            $query->where('employee_id', $user->employee?->id ?? 0);
        } elseif (PermissionResolver::has($user, 'requests.view')) {
            if ($request->filled('employee_id')) {
                $query->where('employee_id', $request->integer('employee_id'));
            }
        } elseif ($user->role === UserRole::Manager) {
            $employee = $user->employee;
            $subordinateIds = $employee ? $employee->getAllSubordinateIds() : [];
            $allowedEmployeeIds = array_merge($subordinateIds, $employee ? [$employee->id] : []);
            $query->whereIn('employee_id', $allowedEmployeeIds);
        } else {
            $employee = $user->employee;
            $query->where('employee_id', $employee?->id ?? 0);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('year')) {
            $query->whereYear('start_date', $request->integer('year'));
        }

        return LeaveRequestResource::collection($query->latest('created_at')->paginate(20));
    }

    /**
     * Submit a new leave request.
     */
    public function store(StoreLeaveRequestRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($request->filled('employee_id') && $request->integer('employee_id') !== $user->employee?->id) {
            abort_unless(PermissionResolver::has($user, 'requests.submit_on_behalf'), 403);
            $employee = Employee::where('company_id', $user->company_id)->findOrFail($request->integer('employee_id'));
        } else {
            $employee = $user->employee;
        }

        if (! $employee) {
            throw ValidationException::withMessages([
                'employee_id' => [__('approvals.no_employee_record')],
            ]);
        }

        $leaveType = LeaveType::findOrFail($request->integer('leave_type_id'));
        $startDate = Carbon::parse($request->string('start_date'));
        $endDate = Carbon::parse($request->string('end_date'));
        $year = $startDate->year;

        $calendarDaysCount = (int) $startDate->diffInDays($endDate) + 1;
        $isSickLeave = $leaveType->accountingCode() === 'SICK';
        $accounting = app(BalanceAccountingService::class);
        $policyPreview = $accounting->leavePreview($employee, $leaveType, $startDate->toDateString(), $endDate->toDateString(), $request->input('special_event_date'), $request->input('evidence_reference'));
        $deductedDays = $policyPreview['deducted_days'] ?? $this->dayCalculator->calculateDeductedDays($leaveType, $startDate, $endDate, $employee->company, $employee);

        if ($deductedDays <= 0) {
            throw ValidationException::withMessages([
                'start_date' => [__('approvals.zero_working_days')],
            ]);
        }

        // Validate Casual Leave quota
        if (! $policyPreview && $leaveType->accountingCode() === 'CASUAL') {
            if ($deductedDays > 2) {
                throw ValidationException::withMessages([
                    'end_date' => [__('approvals.casual_max_consecutive')],
                ]);
            }

            $casualTracker = CasualLeaveTracker::firstOrCreate(
                ['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'year' => $year],
                ['max_quota_days' => 7.00, 'used_quota_days' => 0.00, 'pending_quota_days' => 0.00]
            );

            if (($casualTracker->used_quota_days + $casualTracker->pending_quota_days + $deductedDays) > $casualTracker->max_quota_days) {
                throw ValidationException::withMessages([
                    'leave_type_id' => [__('approvals.casual_quota_exceeded')],
                ]);
            }
        }

        // Validate Annual Leave balance
        if (! $policyPreview && ($leaveType->accountingCode() === 'ANNUAL' || $leaveType->accountingCode() === 'CASUAL' || $leaveType->deducts_from_annual_balance)) {
            $annualAllocation = LeaveAllocation::where('employee_id', $employee->id)
                ->where('year', $year)
                ->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))
                ->first();

            $availableDays = $annualAllocation ? $annualAllocation->remaining_days : 0;
            if ($deductedDays > $availableDays) {
                throw ValidationException::withMessages([
                    'leave_type_id' => [__('approvals.annual_balance_insufficient')],
                ]);
            }
        }

        $leaveRequest = DB::transaction(function () use ($employee, $leaveType, $startDate, $endDate, $calendarDaysCount, $deductedDays, $request, $year) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $accounting = app(BalanceAccountingService::class);
            $preview = $accounting->leavePreview($employee, $leaveType, $startDate->toDateString(), $endDate->toDateString(), $request->input('special_event_date'), $request->input('evidence_reference'));
            $deductedDays = $preview['deducted_days'] ?? $deductedDays;
            abort_unless($deductedDays > 0, 422);
            if ($preview && $preview['blocked']) {
                throw ValidationException::withMessages(['leave_type_id' => array_column($preview['blocked'], 'code')]);
            }
            $leaveReq = LeaveRequest::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'project_id' => $request->input('project_id'),
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'calendar_days_count' => $calendarDaysCount,
                'deducted_leave_days' => $deductedDays,
                'reason' => $request->input('reason'),
                'status' => 'pending',
            ]);
            $leaveReq->balance_policy_id = $preview['balance_policy_id'] ?? null;
            $leaveReq->policy_exceptions = $preview['warnings'] ?? [];
            $policy = $leaveReq->balance_policy_id ? BalancePolicy::where('company_id', $employee->company_id)->findOrFail($leaveReq->balance_policy_id) : null;
            if ($policy && ($leaveType->special_event_key || $leaveType->accountingCode() === 'SICK')) {
                abort_unless($request->filled('evidence_reference'), 422, 'An HR-reviewable private evidence reference is required.');
                // R11 normalizes only special-event evidence, where it is the duplicate-prevention identity. Sick-leave evidence is a
                // private reference with no identity role and is stored exactly as entered.
                $leaveReq->evidence_reference = $leaveType->special_event_key ? BalanceAccountingService::normalizeEvidence($request->input('evidence_reference')) : $request->input('evidence_reference');
                abort_if($leaveReq->evidence_reference === null, 422, 'The evidence reference must contain letters or numbers.');
                if ($leaveType->special_event_key) {
                    abort_unless($request->filled('special_event_date'), 422, 'The event date is required.');
                    $leaveReq->special_event_date = $request->input('special_event_date');
                    if ($leaveType->special_event_key === 'child_birth') {
                        abort_unless(in_array($request->input('special_event_date'), [$startDate->toDateString(), $startDate->copy()->subDay()->toDateString()], true), 422, 'Birth evidence must support the absence date or preceding night.');
                    }
                }
            }

            // R11/D13: a second independently evidenced event on the same day is allowed, but never silently: HR gets one
            // review item naming the request so the distinct evidence is confirmed before the grant is settled.
            if ($leaveType->special_event_key && $leaveReq->special_event_date) {
                $sameDay = LeaveRequest::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('leave_type_id', $leaveType->id)
                    ->where('id', '!=', $leaveReq->id)->where('special_event_date', $leaveReq->special_event_date)->whereIn('status', ['pending', 'approved'])->exists();
                if ($sameDay) {
                    BalanceReviewItem::raise($employee->company_id, 'special_event_same_day_review', "special-event-day:{$leaveReq->id}",
                        ['leave_request_id' => $leaveReq->id, 'employee_id' => $employee->id, 'leave_type_id' => $leaveType->id,
                            'special_event_date' => substr((string) $leaveReq->special_event_date, 0, 10), 'evidence_reference' => $leaveReq->evidence_reference], $employee->id);
                }
            }
            $postings = [];
            // D12: one request, reserved atomically in every calendar year it touches. The split is stored so approval and release use it exactly.
            $byYear = $preview['by_year'] ?? [$year => (string) $deductedDays];
            $leaveReq->deducted_days_by_year = $byYear;
            foreach ($byYear as $periodYear => $periodDays) {
                $periodDays = (string) $periodDays;
                // Reserve pending Casual quota
                if ($leaveType->accountingCode() === 'CASUAL') {
                    $periodPolicy = $periodYear === $year ? $policy : (app(BalancePolicyService::class)->resolve($employee->company_id, "$periodYear-01-01") ?? $policy);
                    $casualTracker = CasualLeaveTracker::lockForUpdate()->firstOrCreate(
                        ['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'year' => $periodYear],
                        ['max_quota_days' => $periodPolicy?->rules['casual_cap_days'] ?? 7.00, 'used_quota_days' => 0.00, 'pending_quota_days' => 0.00]
                    );
                    $casualTracker->pending_quota_days = bcadd((string) $casualTracker->pending_quota_days, $periodDays, 12);
                    $postings[] = RequestBalancePostings::save($casualTracker);
                }

                // Reserve pending Annual Leave
                if (! ($policy && $leaveType->special_event_key) && ($leaveType->accountingCode() === 'ANNUAL' || $leaveType->accountingCode() === 'CASUAL' || $leaveType->deducts_from_annual_balance)) {
                    $annualAllocation = LeaveAllocation::where('employee_id', $employee->id)
                        ->where('year', $periodYear)
                        ->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))
                        ->lockForUpdate()->first();

                    if (! $annualAllocation && $policy) {
                        $annualAllocation = $accounting->allocation($employee, $periodYear);
                        $annualAllocation = LeaveAllocation::whereKey($annualAllocation->id)->lockForUpdate()->firstOrFail();
                    }

                    if ($annualAllocation) {
                        $annualAllocation->pending_days = bcadd((string) $annualAllocation->pending_days, $periodDays, 12);
                        $postings[] = RequestBalancePostings::save($annualAllocation);
                    }
                }
            }

            $leaveReq->balance_postings = $postings;
            $leaveReq->save();
            RequestBalancePostings::record($leaveReq, 'request_reserved');

            // Generate the approval workflow from the tenant's configured route, or the previous routing when
            // the tenant has configured none for leave.
            $workflow = $this->workflowGenerator->generateForLeave(
                $leaveReq,
                $request->user(),
                $request->boolean('executive_leave_recording'),
                $this->routingContext($request),
            );

            if ($workflow->status === 'approved') {
                $this->transitionService->finalizeRequestApproval($leaveReq, auth()->user());
                $this->notificationService->notifyExecutiveLeaveRecorded($leaveReq);
            } else {
                $this->notificationService->notifyRequestSubmitted($leaveReq);
            }

            $this->auditLogger->record('create_leave_request', $leaveReq, null, $leaveReq->toArray(), $request->user());

            return $leaveReq->fresh(['employee', 'leaveType', 'project', 'workflow.steps.approverEmployee']);
        });

        return (new LeaveRequestResource($leaveRequest))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * View leave request details.
     */
    public function show(LeaveRequest $leaveRequest): LeaveRequestResource
    {
        $this->authorize('view', $leaveRequest);
        $leaveRequest->load(['employee', 'leaveType', 'project', 'workflow.steps.approverEmployee', 'workflow.steps.actionedBy']);

        $resource = new LeaveRequestResource($leaveRequest);
        $workflow = $leaveRequest->workflow;
        if ($workflow?->status === 'pending' && (PermissionResolver::has(request()->user(), 'requests.resolve') || PermissionResolver::has(request()->user(), 'requests.reroute'))) {
            $step = $workflow->steps->firstWhere('step_order', $workflow->current_step_order);
            $resource->additional(['meta' => ['approval_requires_resolution' => $step && $this->transitionService->requiresResolution($workflow, $step, $leaveRequest)]]);
        }

        return $resource;
    }

    /**
     * Approve the current workflow step.
     */
    public function approve(ActionLeaveRequestRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->decide($request, $leaveRequest, 'approved');
        $leaveRequest->refresh();

        return response()->json([
            'message' => 'Step approved successfully.',
            'leave_request' => new LeaveRequestResource($leaveRequest->load(['employee', 'leaveType', 'project', 'workflow.steps.approverEmployee'])),
        ]);
    }

    /**
     * Reject the request at the current step.
     */
    public function reject(ActionLeaveRequestRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->decide($request, $leaveRequest, 'rejected');
        $leaveRequest->refresh();

        return response()->json([
            'message' => 'Leave request rejected.',
            'leave_request' => new LeaveRequestResource($leaveRequest->load(['employee', 'leaveType', 'project', 'workflow.steps.approverEmployee'])),
        ]);
    }

    private function decide(ActionLeaveRequestRequest $request, LeaveRequest $leaveRequest, string $decision): void
    {
        $exceptional = $request->boolean('exceptional');
        $this->authorize($exceptional ? 'intervene' : 'actionStep', $leaveRequest);
        $workflow = $leaveRequest->workflow;
        $step = $workflow?->currentStep();
        // UAT-21: a step-less decision is ambiguous only once the caller has already decided on this request, and a
        // decision naming a step that is no longer current is a different refusal. Both carry a stable code so the
        // Approval Center can say what happened instead of the generic "the request changed".
        if (! $request->filled('step_id') && $workflow?->steps()->where('actioned_by_user_id', $request->user()->id)->exists()) {
            abort(response()->json(['message' => 'Select the current approval step.', 'code' => 'step_selection_required'], 409));
        }
        if (! $step || ($request->filled('step_id') && $request->integer('step_id') !== $step->id)) {
            abort(response()->json(['message' => 'This step is no longer current.', 'code' => 'step_not_current'], 409));
        }
        $reason = $decision === 'rejected' ? $request->input('rejection_reason') ?? $request->input('comments') : $request->input('comments');
        $this->transitionService->decide($step, $request->user(), $decision, $reason, $exceptional);
    }

    /**
     * Phase 4.1.B: the alternative approvers and the substitute named at submission.
     *
     * @return array{alternatives: array<int, int>, substitute_employee_id: int|null}
     */
    private function routingContext(Request $request): array
    {
        $alternatives = [];
        foreach ((array) $request->input('alternative_approvers', []) as $choice) {
            if (is_array($choice) && isset($choice['step_order'], $choice['employee_id'])) {
                $alternatives[(int) $choice['step_order']] = (int) $choice['employee_id'];
            }
        }

        return [
            'alternatives' => $alternatives,
            'substitute_employee_id' => $request->filled('substitute_employee_id') ? $request->integer('substitute_employee_id') : null,
        ];
    }

    public function reassign(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        abort_unless(PermissionResolver::has($request->user(), 'requests.resolve') || PermissionResolver::has($request->user(), 'requests.reroute'), 403);
        $data = $request->validate(['step_id' => ['required', 'integer'], 'approver_employee_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:1000']]);
        $step = $leaveRequest->workflow?->currentStep();
        abort_unless($step && $step->id === (int) $data['step_id'], 409);
        $this->transitionService->reassign($step, $request->user(), (int) $data['approver_employee_id'], $data['reason'] ?? null);

        return response()->json(['message' => 'Approval step reassigned.']);
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('cancel', $leaveRequest);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000'],
            'balance_resolution' => ['sometimes', 'in:no_usage,already_settled,verified_usage'],
            'usage' => ['required_if:balance_resolution,verified_usage', 'prohibited_unless:balance_resolution,verified_usage', 'array', 'min:1', 'max:3'],
            'usage.*' => ['array:bucket,id,changes,amount'],
            'usage.*.bucket' => ['required', 'string', 'distinct:strict'],
            'usage.*.id' => ['required', 'integer', 'min:1'],
            // Phase 4.1 correction: either the internal counters, or the documented amount in hundredths.
            'usage.*.changes' => ['required_without:usage.*.amount', 'array', 'max:3'],
            'usage.*.changes.*' => ['required', 'integer', 'min:1'],
            'usage.*.amount' => ['required_without:usage.*.changes', 'integer', 'min:1'],
            'evidence' => ['required_with:balance_resolution', 'string', 'min:10', 'max:1000'],
        ]);
        $this->transitionService->cancel($leaveRequest, $request->user(), $data['reason'] ?? null, $data['balance_resolution'] ?? null, $data['evidence'] ?? null, $data['usage'] ?? []);

        return response()->json(['message' => 'Leave request cancelled successfully.']);
    }
}
