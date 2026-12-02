<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ApprovalWorkflow;
use App\Rbac\PermissionResolver;
use App\Services\Workflow\ApprovalWorkflowTransitionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ApprovalWorkflow
 */
class ApprovalWorkflowResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canReassign = false;
        $user = $request->user();
        if ($this->status === 'pending' && $user->is_active && ! $user->isSuperAdmin()
            && (PermissionResolver::has($user, 'requests.resolve') || PermissionResolver::has($user, 'requests.reroute'))) {
            $step = $this->resource->currentStep();
            $subject = $this->resource->approvable;
            if ($step && $subject && $subject->employee?->user_id !== $user->id && $this->submitted_by_user_id !== $user->id) {
                $permission = app(ApprovalWorkflowTransitionService::class)->requiresResolution($this->resource, $step, $subject)
                    ? 'requests.resolve' : 'requests.reroute';
                $canReassign = PermissionResolver::has($user, $permission);
            }
        }

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'status' => $this->status,
            'submitted_by_user_id' => $this->submitted_by_user_id,
            'current_step_order' => $this->current_step_order,
            'total_steps' => $this->total_steps,
            'can_reassign' => $canReassign,
            'steps' => ApprovalWorkflowStepResource::collection($this->whenLoaded('steps')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
