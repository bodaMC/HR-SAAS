<?php

namespace App\Approval;

/**
 * Phase 4.1.B: simple per-step conditions. A step applies only when every condition on it holds.
 *
 * This is deliberately a closed list, not a generic rule engine: the approved routing needs a handful of
 * "is this step relevant" checks, and anything outside them must be expressed by adding or removing a step.
 */
final class ApprovalStepCondition
{
    public const ALWAYS = 'always';

    public const HAS_PROJECT = 'has_project';

    public const NO_PROJECT = 'no_project';

    public const REQUESTER_IS_PROJECT_MANAGER = 'requester_is_project_manager';

    public const REQUESTER_NOT_PROJECT_MANAGER = 'requester_not_project_manager';

    public const REQUESTER_IS_DEPARTMENT_MANAGER = 'requester_is_department_manager';

    public const REQUESTER_NOT_DEPARTMENT_MANAGER = 'requester_not_department_manager';

    /** @var list<string> */
    public const ALL = [
        self::ALWAYS, self::HAS_PROJECT, self::NO_PROJECT,
        self::REQUESTER_IS_PROJECT_MANAGER, self::REQUESTER_NOT_PROJECT_MANAGER,
        self::REQUESTER_IS_DEPARTMENT_MANAGER, self::REQUESTER_NOT_DEPARTMENT_MANAGER,
    ];

    /** Pairs that can never both hold; a step carrying both would never apply. */
    public const EXCLUSIVE = [
        [self::HAS_PROJECT, self::NO_PROJECT],
        [self::REQUESTER_IS_PROJECT_MANAGER, self::REQUESTER_NOT_PROJECT_MANAGER],
        [self::REQUESTER_IS_DEPARTMENT_MANAGER, self::REQUESTER_NOT_DEPARTMENT_MANAGER],
    ];

    /**
     * @param  list<string>  $conditions
     */
    public static function allMatch(array $conditions, ApprovalRouteContext $context): bool
    {
        foreach ($conditions as $condition) {
            if (! self::matches((string) $condition, $context)) {
                return false;
            }
        }

        return true;
    }

    public static function matches(string $condition, ApprovalRouteContext $context): bool
    {
        return match ($condition) {
            self::ALWAYS => true,
            self::HAS_PROJECT => $context->projectId !== null,
            self::NO_PROJECT => $context->projectId === null,
            self::REQUESTER_IS_PROJECT_MANAGER => $context->requesterManagesAProject(),
            self::REQUESTER_NOT_PROJECT_MANAGER => ! $context->requesterManagesAProject(),
            self::REQUESTER_IS_DEPARTMENT_MANAGER => (bool) $context->employee->is_hod,
            self::REQUESTER_NOT_DEPARTMENT_MANAGER => ! $context->employee->is_hod,
            // An unknown condition never matches, so a step it guards is never applied silently as if it did.
            default => false,
        };
    }

    /**
     * @param  list<string>  $conditions
     */
    public static function isConsistent(array $conditions): bool
    {
        foreach ($conditions as $condition) {
            if (! in_array($condition, self::ALL, true)) {
                return false;
            }
        }

        foreach (self::EXCLUSIVE as [$a, $b]) {
            if (in_array($a, $conditions, true) && in_array($b, $conditions, true)) {
                return false;
            }
        }

        return true;
    }
}
