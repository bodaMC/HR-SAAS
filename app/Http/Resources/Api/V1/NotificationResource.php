<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ApprovalWorkflow;
use App\Models\LeaveRequest;
use App\Models\Notification;
use App\Models\PermissionRequest;
use App\Rbac\PermissionResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin Notification
 */
class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = $this->data ?? [];
        $type = strtolower((string) ($data['type'] ?? ''));
        $subject = match ($type) {
            'leave' => LeaveRequest::find($data['request_id'] ?? null),
            'permission' => PermissionRequest::find($data['request_id'] ?? null),
            default => null,
        };
        // Older notifications may carry only the workflow identity. Resolve it under the tenant scope and policy.
        if (! $subject && ! $type && isset($data['workflow_id'])) {
            $subject = ApprovalWorkflow::find($data['workflow_id'])?->approvable;
            $type = $subject instanceof LeaveRequest ? 'leave' : 'permission';
        }
        $target = null;
        if ($this->type === 'balance_updated' && $this->user_id === $request->user()->id) {
            $target = '/my-balances?year='.(int) ($data['year'] ?? date('Y'));
        }
        if ($subject && Gate::forUser($request->user())->allows('view', $subject)) {
            $page = $subject->employee?->user_id === $request->user()->id ? '/my-requests' : '/approvals';
            if ($this->type === 'resolution_required' && PermissionResolver::has($request->user(), 'requests.resolve')) {
                $page = '/request-management';
            }
            $target = $page.'?'.http_build_query(['request_type' => $type, 'request_id' => $subject->id, 'step_id' => $data['step_id'] ?? null]);
        }

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'type' => $this->type,
            'title' => $this->title,
            'message' => $this->message,
            'data' => $this->data,
            'target' => $target,
            'read_at' => $this->read_at?->toISOString(),
            'is_read' => $this->read_at !== null,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
