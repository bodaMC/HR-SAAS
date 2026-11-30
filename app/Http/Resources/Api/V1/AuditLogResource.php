<?php

namespace App\Http\Resources\Api\V1;

use App\Models\AuditLog;
use App\Rbac\PermissionResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /** Overtime multiplier values are visible in the audit trail only to users who may view multipliers. */
    private function redact(Request $request, mixed $values): mixed
    {
        if (! is_array($values) || ! str_starts_with((string) $this->action, 'work_policy.overtime_multiplier.')) {
            return $values;
        }
        $user = $request->user();
        if ($user && PermissionResolver::has($user, 'work_policies.overtime_multiplier.view')) {
            return $values;
        }
        unset($values['multiplier']);

        return $values;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'action' => $this->action,
            'auditable_type' => $this->auditable_type,
            'auditable_id' => $this->auditable_id,
            'user' => $this->whenLoaded('user', function () {
                return $this->user ? [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'email' => $this->user->email,
                ] : null;
            }),
            'old_values' => $this->redact($request, $this->old_values),
            'new_values' => $this->redact($request, $this->new_values),
            'reason' => $this->reason,
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
