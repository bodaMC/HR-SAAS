<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Permissions\ActionPermissionRequestRequest;
use App\Http\Requests\Api\V1\Permissions\StorePermissionRequestRequest;
use App\Http\Resources\Api\V1\PermissionMonthlyBalanceResource;
use App\Http\Resources\Api\V1\PermissionRequestResource;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use App\Services\Notification\WorkflowNotificationService;
use App\Services\Permissions\PermissionAllowanceCalculator;
use App\Services\Permissions\PermissionSettlementService;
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

class PermissionRequestController extends Controller
{
    public function __construct(
        protected PermissionAllowanceCalculator $allowanceCalculator,
        protected ApprovalWorkflowGenerator $workflowGenerator,
        protected ApprovalWorkflowTransitionService $transitionService,
        protected WorkflowNotificationService $notificationService,
        protected AuditLogger $auditLogger
    ) {}

    /**
     * List permission requests.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $query = PermissionRequest::with(['employee', 'project', 'workflow.steps.approverEmployee', 'workflow.steps.actionedBy']);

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
            $allowedIds = array_merge($subordinateIds, $employee ? [$employee->id] : []);
            $query->whereIn('employee_id', $allowedIds);
        } else {
            $employee = $user->employee;
            $query->where('employee_id', $employee?->id ?? 0);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        if ($request->filled('date')) {
            $query->whereDate('date', $request->string('date'));
        }

        $requests = $query->latest('date')->paginate(20);

        return PermissionRequestResource::collection($requests);
    }

    /**
     * Get permission balance for an employee.
     */
    public function getBalance(Request $request): JsonResponse
    {
        $user = $request->user();
        $employeeId = $request->integer('employee_id', $user->employee?->id ?? 0);
        $employee = Employee::findOrFail($employeeId);

        $year = $request->integer('year', (int) date('Y'));
        $month = $request->integer('month', (int) date('n'));

        $balance = PermissionMonthlyBalance::firstOrCreate(
            [
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'year' => $year,
                'month' => $month,
            ],
            [
                'normal_allowance_hours' => 2.00,
                'normal_used_hours' => 0.00,
                'normal_pending_hours' => 0.00,
                'normal_remaining_hours' => 2.00,
                'is_ramadan_affected' => false,
            ]
        );

        $compBalance = $employee->compensatoryBalance;

        return response()->json([
            'monthly_balance' => new PermissionMonthlyBalanceResource($balance),
            'compensatory_available_hours' => $compBalance ? (float) $compBalance->available_hours : 0.0,
        ]);
    }

    /**
     * Submit a permission request.
     */
    public function store(StorePermissionRequestRequest $request): JsonResponse
    {
        $user = $request->user();
        $employee = null;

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

        $type = $request->string('type')->toString();
        $date = Carbon::parse($request->string('date'));
        $durationHours = (float) $request->input('duration_hours');
        // R06: the counter write keeps the exact decimal the client supplied; the float is only for rule checks.
        $durationHoursExact = bcadd((string) $request->input('duration_hours'), '0', 12);

        // Validate allowance and business rules using calculator
        $hasPolicy = app(BalancePolicyService::class)->resolve($employee->company_id, $date->toDateString()) !== null;
        if (! $hasPolicy) {
            abort_unless(in_array($type, ['normal', 'compensatory', 'deduction'], true) && ! $request->filled('settlement_components'), 422);
            $this->allowanceCalculator->validatePermissionRequest($employee, $type, $date, $durationHours);
            // UAT-10 (owner decision): the source-balance restriction is one shared implementation, so it is enforced
            // here as well as in the legacy calculator. Removing the legacy call can no longer drop the rule silently.
            if (($blockedCode = PermissionSettlementService::sourceBalanceBlockedForRequest($employee, $request->all())) !== null) {
                throw ValidationException::withMessages(['duration_hours' => [$blockedCode]]);
            }
        }

        $permissionRequest = DB::transaction(function () use ($employee, $type, $date, $durationHours, $durationHoursExact, $request) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $settlement = app(PermissionSettlementService::class);
            $preview = $settlement->preview($employee, $request->all());
            if ($preview && $preview['blocked']) {
                throw ValidationException::withMessages(['duration_hours' => array_column($preview['blocked'], 'code')]);
            }
            $permReq = PermissionRequest::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'project_id' => $request->filled('project_id') ? $request->integer('project_id') : null,
                'type' => $type,
                'date' => $date->toDateString(),
                'start_time' => $request->input('start_time'),
                'end_time' => $request->input('end_time'),
                'duration_hours' => $durationHours,
                'reason' => $request->input('reason'),
                'status' => 'pending',
            ]);
            if ($preview) {
                $permReq->balance_policy_id = $preview['balance_policy_id'];
                $permReq->policy_exceptions = $preview['warnings'];
                $permReq->duration_minutes = $preview['duration_minutes'];
                $permReq->duration_hours = bcdiv((string) $preview['duration_minutes'], '60', 12);
                $permReq->settlement_components = $preview['components'];
            }

            $postings = [];
            // Reserve pending normal allowance if applicable
            if ($preview) {
                $postings = $settlement->postCounters($permReq, true);
            } elseif ($type === 'normal') {
                $balance = PermissionMonthlyBalance::lockForUpdate()->firstOrCreate(
                    [
                        'company_id' => $employee->company_id,
                        'employee_id' => $employee->id,
                        'year' => $date->year,
                        'month' => $date->month,
                    ],
                    [
                        'normal_allowance_hours' => 2.00,
                        'normal_used_hours' => 0.00,
                        'normal_pending_hours' => 0.00,
                        'normal_remaining_hours' => 2.00,
                        'is_ramadan_affected' => false,
                    ]
                );
                $balance->normal_pending_hours = bcadd((string) $balance->normal_pending_hours, $durationHoursExact, 12);
                $postings[] = RequestBalancePostings::save($balance);
            }

            $permReq->balance_postings = $postings;
            $permReq->save();
            RequestBalancePostings::record($permReq, 'request_reserved');

            // Generate Workflow
            $this->workflowGenerator->generateForPermission($permReq, $request->user(), $this->routingContext($request));
            $this->notificationService->notifyRequestSubmitted($permReq);

            $this->auditLogger->record('create_permission_request', $permReq, null, $permReq->toArray(), $request->user());

            return $permReq->fresh(['employee', 'project', 'workflow.steps.approverEmployee']);
        });

        return (new PermissionRequestResource($permissionRequest))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * View permission request.
     */
    public function show(PermissionRequest $permissionRequest): PermissionRequestResource
    {
        $this->authorize('view', $permissionRequest);

        $permissionRequest->load(['employee', 'workflow.steps.approverEmployee', 'workflow.steps.actionedBy']);

        $resource = new PermissionRequestResource($permissionRequest);
        $workflow = $permissionRequest->workflow;
        if ($workflow?->status === 'pending' && (PermissionResolver::has(request()->user(), 'requests.resolve') || PermissionResolver::has(request()->user(), 'requests.reroute'))) {
            $step = $workflow->steps->firstWhere('step_order', $workflow->current_step_order);
            $resource->additional(['meta' => ['approval_requires_resolution' => $step && $this->transitionService->requiresResolution($workflow, $step, $permissionRequest)]]);
        }

        return $resource;
    }

    /**
     * Approve permission request step.
     */
    public function approve(ActionPermissionRequestRequest $request, PermissionRequest $permissionRequest): JsonResponse
    {
        $this->decide($request, $permissionRequest, 'approved');
        $permissionRequest->refresh();

        return response()->json([
            'message' => 'Permission request step approved.',
            'permission_request' => new PermissionRequestResource($permissionRequest->load(['employee', 'workflow.steps.approverEmployee'])),
        ]);
    }

    /**
     * Reject permission request.
     */
    public function reject(ActionPermissionRequestRequest $request, PermissionRequest $permissionRequest): JsonResponse
    {
        $this->decide($request, $permissionRequest, 'rejected');
        $permissionRequest->refresh();

        return response()->json([
            'message' => 'Permission request rejected.',
            'permission_request' => new PermissionRequestResource($permissionRequest->load(['employee', 'workflow.steps.approverEmployee'])),
        ]);
    }

    private function decide(ActionPermissionRequestRequest $request, PermissionRequest $permissionRequest, string $decision): void
    {
        $exceptional = $request->boolean('exceptional');
        $this->authorize($exceptional ? 'intervene' : 'actionStep', $permissionRequest);
        $workflow = $permissionRequest->workflow;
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
     * Phase 4.1.B: the alternative approvers named at submission. A permission request has no substitute.
     *
     * @return array{alternatives: array<int, int>}
     */
    private function routingContext(Request $request): array
    {
        $alternatives = [];
        foreach ((array) $request->input('alternative_approvers', []) as $choice) {
            if (is_array($choice) && isset($choice['step_order'], $choice['employee_id'])) {
                $alternatives[(int) $choice['step_order']] = (int) $choice['employee_id'];
            }
        }

        return ['alternatives' => $alternatives];
    }

    public function reassign(Request $request, PermissionRequest $permissionRequest): JsonResponse
    {
        abort_unless(PermissionResolver::has($request->user(), 'requests.resolve') || PermissionResolver::has($request->user(), 'requests.reroute'), 403);
        $data = $request->validate(['step_id' => ['required', 'integer'], 'approver_employee_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:1000']]);
        $step = $permissionRequest->workflow?->currentStep();
        abort_unless($step && $step->id === (int) $data['step_id'], 409);
        $this->transitionService->reassign($step, $request->user(), (int) $data['approver_employee_id'], $data['reason'] ?? null);

        return response()->json(['message' => 'Approval step reassigned.']);
    }

    public function cancel(Request $request, PermissionRequest $permissionRequest): JsonResponse
    {
        $this->authorize('cancel', $permissionRequest);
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
        $this->transitionService->cancel($permissionRequest, $request->user(), $data['reason'] ?? null, $data['balance_resolution'] ?? null, $data['evidence'] ?? null, $data['usage'] ?? []);

        return response()->json([
            'message' => 'Permission request cancelled successfully.',
        ]);
    }
}
