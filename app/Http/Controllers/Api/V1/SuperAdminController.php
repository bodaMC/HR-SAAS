<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApprovalWorkflow;
use App\Models\Company;
use App\Services\Workflow\ApprovalWorkflowTransitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SuperAdminController extends Controller
{
    public function __construct(
        protected ApprovalWorkflowTransitionService $transitionService
    ) {}

    /**
     * Ensure current user is the protected system Super Admin.
     */
    protected function ensureSuperAdmin(Request $request): void
    {
        if (! $request->user()?->isSuperAdmin()) {
            abort(Response::HTTP_FORBIDDEN, 'Access restricted to system Super Admin.');
        }
    }

    /**
     * List all companies across the system.
     */
    public function listTenants(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $companies = Company::withoutGlobalScopes()
            ->withCount(['employees', 'users', 'departments'])
            ->get();

        return response()->json([
            'super_admin' => true,
            'companies' => $companies,
        ]);
    }

    /**
     * Emergency administrative override for an approval workflow.
     */
    public function overrideWorkflow(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $validated = $request->validate([
            'workflow_id' => ['required', 'integer'],
            'step_id' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'string', 'in:approve,reject'],
            'reason' => ['required', 'string', 'min:15', 'max:500'],
        ]);

        $workflow = ApprovalWorkflow::withoutGlobalScopes()->findOrFail($validated['workflow_id']);
        $decision = $validated['decision'];
        $reason = trim($validated['reason']);
        if (mb_strlen($reason) < 15) {
            abort(422, 'A meaningful reason is required.');
        }

        $this->transitionService->decideForSupport($workflow, $request->user(), $validated['step_id'], $decision === 'approve' ? 'approved' : 'rejected', $reason);

        return response()->json([
            'message' => 'Support decision recorded.',
            'workflow' => $workflow->fresh(['steps']),
        ]);
    }
}
