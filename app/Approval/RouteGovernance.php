<?php

namespace App\Approval;

use App\Models\ApprovalRoute;
use App\Models\ApprovalRouteStep;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Collection;

/**
 * Phase 4.1 final remediation: the approval rules that hold for EVERY route a submission can use.
 *
 * A route may be configured by the tenant, may predate this phase, or may not exist at all. None of those paths
 * may waive a rule the owner approved: ordinary leave starts with the requester's substitute, leave and permission
 * keep the direct manager, and an employee with an eligible project cannot skip the project manager. The same
 * check serves the preview and the submission, so a requester is shown the refusal before submitting.
 *
 * The approved exceptions stay explicit: a step is waived only when the same person already approves
 * (duplicate), when the requester would approve their own request (self approval), or, for a step restricted to
 * "requester is not the department head", when the requester is the department head and the route sends them to
 * their own approver instead.
 */
final class RouteGovernance
{
    public const SUBSTITUTE_REQUIRED = 'route_substitute_required';

    public const DIRECT_MANAGER_REQUIRED = 'route_direct_manager_required';

    public const EXECUTIVE_REQUIRED = 'route_executive_required';

    public const PROJECT_APPROVAL_REQUIRED = 'project_approval_required';

    /**
     * The route a submission uses. A tenant without a saved route gets the approved default for the request
     * type, including the department-head executive exception. An unconfigured executive position stays unresolved
     * for authorized resolution, so the unconfigured path obeys the same invariants as a configured one.
     */
    public static function effectiveRoute(ProjectRouting $routing, Employee $employee, string $requestType): ?ApprovalRoute
    {
        if (! in_array($requestType, [ApprovalRequestType::LEAVE, ApprovalRequestType::PERMISSION], true)) {
            return $routing->routeFor($employee, $requestType);
        }

        $saved = $routing->routeFor($employee, $requestType);
        if ($saved) {
            return $saved;
        }

        $route = new ApprovalRoute([
            'request_type' => $requestType,
            'routing_classification' => ApprovalRoutingMode::CLASSIFICATION_PROJECT_BASED,
            'source' => 'default',
            'reminders_enabled' => false,
            'reminder_after_hours' => 24,
            'reminder_repeat_hours' => 24,
        ]);
        $route->company_id = $employee->company_id;
        $steps = [];
        // The shared template keeps an unresolved executive destination until the tenant configures its position.
        foreach (app(ApprovalRouteSuggester::class)->template($requestType) as $i => $step) {
            $row = new ApprovalRouteStep([
                'step_order' => $i + 1,
                'source' => $step['source'],
                'conditions' => $step['conditions'],
                'allow_alternative' => $step['allow_alternative'],
            ]);
            $steps[] = $row;
        }
        $route->setRelation('steps', new Collection($steps));

        return $route;
    }

    /**
     * The first governance rule the resolved route breaks, or null.
     *
     * @param  array{steps: list<array<string, mixed>>, removed: list<array<string, mixed>>}  $resolved
     */
    public static function issue(string $requestType, array $resolved, ApprovalRouteContext $context, ProjectRouting $routing): ?string
    {
        if (! in_array($requestType, [ApprovalRequestType::LEAVE, ApprovalRequestType::PERMISSION], true)) {
            return null;
        }
        $steps = $resolved['steps'];

        $substituteExempt = $requestType === ApprovalRequestType::LEAVE
            && in_array($context->leaveTypeId, app(ApprovalRouteResolver::class)->substituteExemptLeaveTypeIds($context->companyId), true);
        if ($requestType === ApprovalRequestType::LEAVE && ! $substituteExempt && ($steps[0]['source'] ?? null) !== ApprovalStepSource::SUBSTITUTE) {
            return self::SUBSTITUTE_REQUIRED;
        }

        if ($context->employee->is_hod && ! self::present($steps, ApprovalStepSource::EXECUTIVE_POSITION)) {
            return self::EXECUTIVE_REQUIRED;
        }

        if (! self::present($steps, ApprovalStepSource::DIRECT_MANAGER) && ! self::waived($resolved['removed'], ApprovalStepSource::DIRECT_MANAGER, $context)) {
            return self::DIRECT_MANAGER_REQUIRED;
        }

        if ($routing->projectApprovalMandatory($context->employee, $requestType, $context->date())
            && ! self::present($steps, ApprovalStepSource::PROJECT_MANAGER)
            && ! self::waived($resolved['removed'], ApprovalStepSource::PROJECT_MANAGER, $context)) {
            return self::PROJECT_APPROVAL_REQUIRED;
        }

        return null;
    }

    /** @param  list<array<string, mixed>>  $steps */
    private static function present(array $steps, string $source): bool
    {
        return collect($steps)->contains(fn (array $step) => ($step['source'] ?? null) === $source);
    }

    /**
     * @param  list<array<string, mixed>>  $removed
     */
    private static function waived(array $removed, string $source, ApprovalRouteContext $context): bool
    {
        foreach ($removed as $step) {
            if (($step['source'] ?? null) !== $source) {
                continue;
            }
            $reason = $step['reason'] ?? null;
            if (in_array($reason, ['duplicate_approver', 'self_approval'], true)) {
                return true;
            }
            // Approved department-head exception: the step was written for "everyone but the department head" and
            // this requester is the department head, whose route continues at their own approver.
            if ($reason === 'condition_not_met'
                && in_array(ApprovalStepCondition::REQUESTER_NOT_DEPARTMENT_MANAGER, $step['conditions'] ?? [], true)
                && ApprovalStepCondition::matches(ApprovalStepCondition::REQUESTER_IS_DEPARTMENT_MANAGER, $context)) {
                return true;
            }
        }

        return false;
    }
}
