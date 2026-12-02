<?php

namespace App\Services\Workflow;

use App\Models\LeaveRequest;
use App\Models\PermissionRequest;
use App\Models\User;
use App\Rbac\PermissionResolver;
use Carbon\CarbonImmutable;

final class RequestCancellation
{
    public static function retrospective(LeaveRequest|PermissionRequest $request): bool
    {
        $start = $request instanceof LeaveRequest
            ? $request->start_date->toDateString()
            : $request->date->toDateString().' '.$request->start_time;

        return CarbonImmutable::parse($start, $request->company->timezone ?: config('app.timezone'))->lessThanOrEqualTo(now());
    }

    public static function allowed(User $user, LeaveRequest|PermissionRequest $request, bool $includeCancelled = false): bool
    {
        if (! $user->is_active || $user->isSuperAdmin() || $user->company_id !== $request->company_id) {
            return false;
        }
        $admin = PermissionResolver::has($user, 'requests.correct');
        if ($request->status === 'pending' || ($includeCancelled && $request->status === 'cancelled')) {
            return $request->employee?->user_id === $user->id || $admin;
        }

        return $request->status === 'approved' && $admin
            && ($request instanceof PermissionRequest || ! self::retrospective($request)
                || PermissionResolver::has($user, 'requests.correct_leave_retrospective'));
    }

    public static function actions(User $user, LeaveRequest|PermissionRequest $request): array
    {
        return [
            'can_cancel' => self::allowed($user, $request),
            'cancellation_requires_reason' => $request->status === 'approved',
            'balance_resolution_required' => $request->balance_postings === null
                && ! ($request instanceof PermissionRequest && $request->type === 'deduction'),
        ];
    }
}
