<?php

namespace App\Services\Audit;

/**
 * Phase 3.3: which audit events an operational auditor (audit_logs.view_operational,
 * e.g. HR) may see. An explicit allowlist: every action not listed here, including all
 * RBAC, protected-account, platform and unknown actions, is 'restricted' and visible only
 * to holders of audit_logs.view (System Super Admin). Fail closed.
 */
final class AuditVisibility
{
    public const OPERATIONAL = 'operational';

    public const RESTRICTED = 'restricted';

    /** @var list<string> */
    public const ACTIONS = [
        'balance_preset.saved', 'balance_preset.upgraded', 'balance_policy.applied', 'balance_policy.cancelled',
        'balance.annual_grant', 'balance.annual_carryover', 'balance.qualification_verified', 'balance.qualification_adjustment', 'balance.manual_adjustment',
        'balance.admin_deduction', 'balance.admin_reward', 'balance.administrative_reversal', 'balance.sick_year_end_settlement', 'balance.sick_annual_settlement',
        'balance.sick_settlement_reversal', 'balance.sick_payroll_obligation', 'balance.sick_payroll_reversal', 'balance.annual_carryover_adjustment',
        'create_holiday', 'delete_holiday', 'update_work_schedule', 'create_leave_type', 'update_leave_type',
        'work_policy.schedule.created', 'work_policy.schedule.updated', 'work_policy.lateness.version_created', 'work_policy.overtime.version_created', 'work_policy.midday.version_created', 'work_policy.hourly.version_created',
        'work_policy.assignment.created', 'work_policy.assignment.ended', 'work_policy.payment_basis.set', 'work_policy.payment_basis.cancelled', 'work_policy.assignment.cancelled', 'work_policy.holiday.created', 'work_policy.holiday.updated',
        'create_project', 'update_project', 'delete_project', 'assign_project_employees',
        'workflow.step.approved', 'workflow.step.rejected', 'workflow.step.exceptional_approved', 'workflow.step.exceptional_rejected',
        'workflow.step.reassigned', 'workflow.request.cancelled', 'workflow.executive_leave_configured', 'workflow.executive_leave_recorded',
        'approval_route.created', 'approval_route.updated', 'approval_route.initialized', 'workflow.legacy_resolved', 'workflow.balance_reconciled',
        'create_permission_request', 'approve_permission_step', 'reject_permission_request', 'cancel_permission_request',
        'create_leave_request', 'approve_leave_step', 'reject_leave_request', 'cancel_leave_request',
        'accrue_compensatory_time', 'convert_compensatory_to_leave', 'calculate_statutory_allocation', 'store_leave_allocation',
        'employee.created', 'employee.updated', 'employee.deleted', 'employee.terminated', 'employee.reactivated',
        'employee.avatar_changed', 'employee.profile_updated',
        'department.created', 'department.updated', 'department.deleted',
        'job_title.created', 'job_title.updated', 'job_title.deleted',
        'account.created', 'account.linked', 'account.unlinked', 'account.password_reset',
        'account.activated', 'account.deactivated',
        'org.position.created', 'org.position.updated', 'org.position.archived', 'org.position.restored', 'org.position.removed', 'org.position.reparented',
        'org.assignment.created', 'org.assignment.ended', 'org.assignment.expired', 'org.assignment.placement_set',
        'org.assignment.voided', 'org.assignment.reinstated', 'org.assignment.replaced',
        'project.created', 'project.updated', 'project.transitioned', 'project.reopened', 'project.removed',
        'project.assignment.created', 'project.assignment.updated', 'project.assignment.ended', 'project.assignment.cancelled', 'project.assignment.voided', 'project.assignment.replaced', 'project.assignment.corrected',
        'project.subproject.created', 'project.subproject.removed', 'project.phase.removed', 'project.template.removed', 'project.subproject.updated', 'project.subproject.status_changed', 'project.phase.created', 'project.phase.updated', 'project.phase.status_changed',
        'project.role.created', 'project.role.updated', 'project.template.created', 'project.template.updated', 'project.template.applied',
    ];

    public static function for(string $action): string
    {
        return in_array($action, self::ACTIONS, true) ? self::OPERATIONAL : self::RESTRICTED;
    }
}
