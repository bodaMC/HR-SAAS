<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use App\Models\LeaveRequest;
use App\Models\PermissionRequest;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use App\Services\Workflow\ApprovalWorkflowTransitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * UAT-21 / R3 (agreed administrative lifecycle): repair for a workflow that is stuck for any reason.
 *
 * Reassigning the current step already existed. This adds the missing half: an HR action that terminates the workflow
 * with a recorded reason, leaving the request cancelled through the same transition service the cancel button uses, so
 * the balance resolution and the audit trail are unchanged, plus a read-only diagnostic that says where the workflow
 * stands and who holds it. No new ledger logic and no deletion: steps are marked, never removed.
 */
class ApprovalWorkflowLifecycleController extends Controller
{
    public function __construct(
        protected ApprovalWorkflowTransitionService $transitions,
        protected AuditLogger $audit,
    ) {}

    /** Read-only: current step, who holds it, and how the workflow stands. */
    public function diagnostic(Request $request, int $workflow): JsonResponse
    {
        $user = $request->user();
        abort_unless(PermissionResolver::has($user, 'requests.view') || PermissionResolver::has($user, 'requests.intervene'), 403);
        $row = ApprovalWorkflow::where('company_id', $user->company_id)->findOrFail($workflow);
        $steps = ApprovalWorkflowStep::where('company_id', $user->company_id)->where('approval_workflow_id', $row->id)->orderBy('step_order')->get();

        return response()->json(['data' => [
            'id' => $row->id, 'status' => $row->status, 'current_step_order' => $row->current_step_order, 'total_steps' => $row->total_steps,
            'steps' => $steps->map(fn (ApprovalWorkflowStep $step) => ['step_order' => $step->step_order, 'role_type' => $step->role_type,
                'status' => $step->status, 'approver_employee_id' => $step->approver_employee_id, 'actioned_at' => $step->actioned_at?->toIso8601String(),
                'skipped_reason' => $step->skipped_reason])->all(),
            'current_step' => $steps->firstWhere('step_order', $row->current_step_order)?->only(['step_order', 'role_type', 'status', 'approver_employee_id']),
        ]]);
    }

    /** Terminate a stuck workflow with a recorded reason, cancelling the request through the existing transition. */
    public function terminate(Request $request, int $workflow): JsonResponse
    {
        $user = $request->user();
        abort_unless(PermissionResolver::has($user, 'requests.intervene') || PermissionResolver::has($user, 'requests.resolve'), 403);
        $data = validator($request->all(), ['reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['accepted']])->validate();
        $row = ApprovalWorkflow::where('company_id', $user->company_id)->lockForUpdate()->findOrFail($workflow);
        abort_if(in_array($row->status, ['approved', 'rejected', 'cancelled', 'terminated'], true), 409, 'This workflow is already finished.');

        $requestModel = $row->approvable_type === LeaveRequest::class
            ? LeaveRequest::where('company_id', $user->company_id)->find($row->approvable_id)
            : ($row->approvable_type === PermissionRequest::class ? PermissionRequest::where('company_id', $user->company_id)->find($row->approvable_id) : null);
        abort_if($requestModel === null, 409, 'The request behind this workflow no longer exists.');

        if ($requestModel instanceof LeaveRequest) {
            $this->transitions->cancel($requestModel, $user, $data['reason']);
        } else {
            $requestModel->update(['status' => 'cancelled', 'cancelled_reason' => $data['reason']]);
        }

        $before = $row->only(['status', 'current_step_order']);
        $row->update(['status' => 'terminated']);
        ApprovalWorkflowStep::where('company_id', $user->company_id)->where('approval_workflow_id', $row->id)
            ->where('status', 'pending')->update(['status' => 'skipped', 'skipped_reason' => 'workflow_terminated']);
        $this->audit->record('approval_workflow_terminated', $row, $before, ['status' => 'terminated', 'reason' => $data['reason']], $user, $data['reason']);

        return response()->json(['data' => ['id' => $row->id, 'status' => 'terminated', 'request_status' => $requestModel->fresh()->status]]);
    }
}
