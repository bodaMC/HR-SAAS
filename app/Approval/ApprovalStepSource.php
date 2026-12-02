<?php

namespace App\Approval;

/**
 * Phase 4.1.B: where a configured route step takes its approver from.
 *
 * A source is a rule, never a person: the approver is resolved when the request is submitted and the
 * resolved assignment is what the workflow snapshot keeps.
 */
final class ApprovalStepSource
{
    /** The holder of the position above the requester's primary placement (acting, then primary, then deputy). */
    public const DIRECT_MANAGER = 'direct_manager';

    /** The head of the requester's department. */
    public const DEPARTMENT_MANAGER = 'department_manager';

    /** A manager of the project selected on the request. */
    public const PROJECT_MANAGER = 'project_manager';

    /** Only the acting or deputy holder of the manager position, with no primary fallback. */
    public const ACTING_MANAGER = 'acting_manager';

    /** The current holder of a position the tenant configures on the step. */
    public const EXECUTIVE_POSITION = 'executive_position';

    /** An employee the tenant configures on the step. */
    public const DESIGNATED_APPROVER = 'designated_approver';

    /** HR: a configured HR approver when the step names one, otherwise an unresolved step for HR resolution. */
    public const HR = 'hr';

    /** The substitute the requester names at submission (leave only). */
    public const SUBSTITUTE = 'substitute';

    /** @var list<string> */
    public const ALL = [
        self::DIRECT_MANAGER, self::DEPARTMENT_MANAGER, self::PROJECT_MANAGER, self::ACTING_MANAGER,
        self::EXECUTIVE_POSITION, self::DESIGNATED_APPROVER, self::HR, self::SUBSTITUTE,
    ];

    public static function requiresPosition(string $source): bool
    {
        return $source === self::EXECUTIVE_POSITION;
    }

    public static function requiresEmployee(string $source): bool
    {
        return $source === self::DESIGNATED_APPROVER;
    }

    /** Sources whose approver comes from a position, so an unavailable holder can fall back to that position's deputy. */
    public static function positionBased(string $source): bool
    {
        return in_array($source, [self::DIRECT_MANAGER, self::DEPARTMENT_MANAGER, self::PROJECT_MANAGER, self::ACTING_MANAGER, self::EXECUTIVE_POSITION], true);
    }

    /**
     * Task-scoped approval authority. These sources name an approver from authoritative records (the requester's
     * organizational position, the project assignment, or the requester's chosen substitute), so the persisted
     * step assigned to that person is itself the authorization, without a per-user role. It is never a general
     * bypass: the policy still requires the actor to be the approver of the CURRENT step, a different person from
     * the requester, an active account of the same tenant, available on the day. Designated approvers, executive
     * positions and HR resolution are explicit configuration and keep requiring requests.approve_assigned.
     */
    public static function permissionExempt(string $source): bool
    {
        return in_array($source, [self::SUBSTITUTE, self::DIRECT_MANAGER, self::DEPARTMENT_MANAGER, self::PROJECT_MANAGER, self::ACTING_MANAGER], true);
    }
}
