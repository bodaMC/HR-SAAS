<?php

namespace App\Console\Commands;

use App\Models\ApprovalRoute;
use App\Models\ApprovalWorkflowStep;
use App\Models\Company;
use App\Models\LeaveRequest;
use App\Models\PermissionRequest;
use App\Services\Notification\WorkflowNotificationService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Phase 4.1.D: reminders for approvals that have waited longer than the route allows.
 *
 * The waiting time is measured from the moment the step became current (the previous decision, or the
 * submission for the first step), not from when the request was created. The timing is read from the tenant's
 * own route configuration. This command only notifies: it never approves, rejects or escalates anything.
 *
 * Safe to run repeatedly: every reminder carries a de-duplication key per step, approver and interval.
 */
class ApprovalReminders extends Command
{
    protected $signature = 'approvals:send-reminders {--company= : Company id}';

    protected $description = 'Notify approvers of pending approval steps that exceeded the configured reminder window. Never approves, rejects or escalates.';

    public function handle(WorkflowNotificationService $notifications): int
    {
        $companies = Company::query()
            ->when($this->option('company'), fn ($q, $c) => $q->where('id', (int) $c))
            ->get();

        $sent = 0;
        foreach ($companies as $company) {
            $context = app(TenantContext::class);
            $previous = $context->get();
            $context->set($company);

            try {
                $sent += $this->remindForCompany($company, $notifications);
            } finally {
                $context->set($previous);
            }
        }

        $this->info("Reminders sent: {$sent}");

        return self::SUCCESS;
    }

    private function remindForCompany(Company $company, WorkflowNotificationService $notifications): int
    {
        // Every saved route of the tenant (tenant default and department overrides). The route that applies to a request is
        // chosen per employee department below: an override replaces the default only for that department.
        $routes = ApprovalRoute::withoutGlobalScopes()
            ->current()
            ->where('company_id', $company->id)
            ->get();

        if ($routes->where('reminders_enabled', true)->isEmpty()) {
            return 0;
        }

        $steps = ApprovalWorkflowStep::query()
            ->with(['workflow.steps', 'workflow.approvable.employee', 'approverEmployee.user'])
            ->where('status', 'pending')
            ->whereNotNull('approver_employee_id')
            ->whereHas('workflow', fn ($q) => $q->where('status', 'pending')
                ->whereColumn('approval_workflows.current_step_order', 'approval_workflow_steps.step_order'))
            ->get();

        $sent = 0;
        foreach ($steps as $step) {
            $workflow = $step->workflow;
            $request = $workflow?->approvable;
            $userId = $step->approverEmployee?->user?->id;

            if (! $workflow || ! $request || ! $userId) {
                continue;
            }

            $type = $workflow->approvable_type === LeaveRequest::class
                ? 'leave'
                : ($workflow->approvable_type === PermissionRequest::class ? 'permission' : null);
            $departmentId = $request->employee?->department_id ? (int) $request->employee->department_id : null;
            $route = $type ? $this->applicableRoute($routes, $type, $departmentId) : null;
            if (! $route || ! $route->reminders_enabled) {
                continue;
            }

            $waiting = $this->waitingHours($step, $workflow);
            if ($waiting < (int) $route->reminder_after_hours) {
                continue;
            }

            $repeat = max(1, (int) $route->reminder_repeat_hours);
            $bucket = (int) floor(($waiting - (int) $route->reminder_after_hours) / $repeat);
            $employee = $request->employee;
            $requesterName = $employee ? trim($employee->first_name.' '.$employee->last_name) : 'An employee';
            $requestType = $type === 'leave' ? 'Leave' : 'Permission';

            $created = $notifications->notifyPendingReminder(
                (int) $company->id,
                $userId,
                "{$requestType} request awaiting your approval",
                "{$requesterName}'s {$requestType} request has been waiting for your approval.",
                [
                    'request_id' => $request->id,
                    'workflow_id' => $workflow->id,
                    'step_id' => $step->id,
                    'type' => $requestType,
                ],
                "step:{$step->id}:reminder:{$userId}:{$bucket}",
            );

            if ($created) {
                $sent++;
            }
        }

        return $sent;
    }

    /** The department override when the employee's department has one, else the tenant default (same rule as submission). */
    private function applicableRoute($routes, string $type, ?int $departmentId): ?ApprovalRoute
    {
        $ofType = $routes->where('request_type', $type);
        if ($departmentId !== null) {
            $override = $ofType->first(fn ($r) => (int) $r->department_id === $departmentId);
            if ($override) {
                return $override;
            }
        }

        return $ofType->first(fn ($r) => $r->department_id === null);
    }

    /**
     * How long this step has been the current step, in hours.
     */
    private function waitingHours(ApprovalWorkflowStep $step, $workflow): float
    {
        $previous = $workflow->steps
            ->filter(fn ($s) => (int) $s->step_order < (int) $step->step_order && $s->actioned_at !== null)
            ->max('actioned_at');

        $since = $previous
            ? CarbonImmutable::parse($previous)
            : CarbonImmutable::parse($workflow->created_at ?? $step->created_at);

        return abs($since->diffInHours(CarbonImmutable::now()));
    }
}
