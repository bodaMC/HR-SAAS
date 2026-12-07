<?php

/*
|--------------------------------------------------------------------------
| Permission registry (Phase 3.2)
|--------------------------------------------------------------------------
| Stable permission identifiers grouped by functional area.
|
| - groups:   permissions that exist today and can be enforced.
| - protected: administration permissions. They are NOT assignable through the
|   tenant role API; no tenant administrator can delegate them. They are held ONLY
|   through the protected System Super Admin system role (provisioned by the trusted
|   operator command), never through custom roles and never implicitly.
| - reserved: identifiers reserved for future financial modules. They are
|   documented so the model can accommodate them, but no endpoint enforces
|   them yet and the API rejects assigning them. Nothing is implemented.
*/
return [
    'groups' => [
        'balance_policies' => ['balances.policies.view', 'balances.policies.manage', 'balances.view', 'balances.manage', 'balances.awards.manage', 'balances.import.manage'],
        'attendance' => ['attendance.view', 'attendance.import.manage'],
        'requests' => [
            'requests.view', 'requests.approve_assigned', 'requests.resolve', 'requests.reroute',
            'requests.intervene', 'requests.correct', 'requests.submit_on_behalf', 'requests.substitute_cross_department',
        ],
        // Phase 4.1.B. Configuring a tenant's approval routes is an operational setting, not an approval power:
        // holding it never lets anyone approve a request. No system role is granted it implicitly, including
        // HR Administrator; it is delegated explicitly like any other assignable permission.
        'approval_routes' => [
            'approval_routes.view', 'approval_routes.manage',
        ],
        // Phase 4.1 remediation: the tenant's leave type catalogue (names and flags only; entitlement and accrual
        // rules are Phase 4.2). Replaces the legacy Owner/Admin role check on the leave type endpoints.
        'leave_types' => [
            'leave_types.manage',
        ],
        // Phase 3.5. ".any" is tenant-wide; ".managed" additionally needs a current management assignment that covers the project scope;
        // ".department" additionally needs verified department leadership. An assignment alone never grants any of these.
        'projects' => [
            'projects.view.any', 'projects.view.managed', 'projects.view.department',
            'projects.history.view.any', 'projects.history.view.managed',
            'projects.create', 'projects.edit.any', 'projects.edit.managed',
            'projects.status.any', 'projects.status.managed',
            'projects.archive', 'projects.delete',
            'projects.managers.manage.any', 'projects.managers.manage.managed',
            'projects.members.manage.any', 'projects.members.manage.managed', 'projects.members.manage.department',
            'projects.structure.manage.any', 'projects.structure.manage.managed',
            'projects.roles.configure', 'projects.templates.configure',
        ],
        // Phase 3.6. Configuration only. The overtime multiplier is a sensitive per-employee setting with its own view and manage permissions.
        'work_policies' => [
            'work_policies.view', 'work_policies.manage', 'work_policies.assignments.manage',
            'work_policies.overtime_multiplier.view', 'work_policies.overtime_multiplier.manage',
        ],
        'employees' => [
            'employees.view',
            'employees.create',
            'employees.update',
            'employees.delete',
            'employees.view_personal_data',
        ],
        'departments' => [
            'departments.view',
            'departments.create',
            'departments.update',
            'departments.delete',
        ],
        'job_titles' => [
            'job_titles.view',
            'job_titles.create',
            'job_titles.update',
            'job_titles.delete',
        ],
        'accounts' => [
            'accounts.view',
            'accounts.create',
            'accounts.link',
            'accounts.activate',
            'accounts.deactivate',
            'accounts.reset_password',
        ],
        'organization' => [
            'organization.positions.manage',
            'organization.assignments.manage',
            'organization.reporting.manage',
            'organization.history.view',
        ],
        'roles' => [
            'roles.view',
            'roles.create',
            'roles.update',
            'roles.delete',
            'roles.assign',
            'permissions.view',
            'permissions.manage',
        ],
    ],

    'protected' => [
        'requests.correct_leave_retrospective',
        'audit_logs.view',
        'audit_logs.view_operational',
        'company_settings.manage',
        'work_schedules.manage',
        'approval_workflows.manage',
    ],

    'reserved' => [
        'payroll.view',
        'payroll.manage',
        'payroll.approve',
        'overtime.review',
        'overtime_factors.view',
        'overtime_factors.manage',
        'attendance_settlement.manage',
        'rest_compensation.adjust',
    ],

    // FINAL-V3: there is NO implicit authority for legacy Owner/Admin account types. Every
    // permission comes from an explicit tenant role assignment.

    // A user who holds ALL of these is a "permission administrator". The last
    // active one in a tenant cannot be removed.
    'permission_administrator' => ['roles.assign', 'permissions.manage'],

    'system_roles' => [
        // Phase 3.3 (revised matrix): HR Administrator is an OPERATIONAL role. It holds no RBAC
        // management, inspection or delegation permission (roles.*, permissions.*), cannot
        // assign roles and delegates nothing. Ordinary employee-account management is
        // available through accounts.*; protected accounts stay out of reach (AccountGuard).
        'hr_administrator' => [
            'name' => 'HR Administrator',
            'name_ar' => 'مسؤول الموارد البشرية',
            'description' => 'Manages employees, departments, job titles, ordinary employee accounts and HR operations. No role or permission administration.',
            'delegates' => [],
            'permissions' => [
                'employees.view', 'employees.create', 'employees.update', 'employees.delete', 'employees.view_personal_data',
                'departments.view', 'departments.create', 'departments.update', 'departments.delete',
                'job_titles.view', 'job_titles.create', 'job_titles.update', 'job_titles.delete',
                'organization.positions.manage', 'organization.assignments.manage', 'organization.reporting.manage', 'organization.history.view',
                'accounts.view', 'accounts.create', 'accounts.link', 'accounts.activate', 'accounts.deactivate', 'accounts.reset_password',
                'work_schedules.manage', 'company_settings.manage', 'approval_workflows.manage', 'audit_logs.view_operational',
                'leave_types.manage',
                'attendance.view', 'attendance.import.manage',
                'balances.policies.view', 'balances.policies.manage', 'balances.view', 'balances.manage', 'balances.awards.manage', 'balances.import.manage',
                // Phase 4.1 remediation: HR sees the request queues, resolves steps nobody can act on and approves the
                // steps assigned to it. Owner UAT permits documented corrections (including retrospective leave correction).
                // Rerouting, exceptional decisions, submission on behalf and route configuration require explicit grants.
                'requests.view', 'requests.resolve', 'requests.approve_assigned', 'requests.correct', 'requests.correct_leave_retrospective',
            ],
        ],
        // Phase 4.1 remediation: the supported way to let an ordinary manager or project manager approve the requests
        // routed to them. It carries ONLY requests.approve_assigned, which still limits them to steps assigned to them.
        // No delegation, no view of other people's requests, no administration. A tenant can also build the same
        // role as a custom role; this one is the ready-made, reconciled definition.
        'request_approver' => [
            'name' => 'Request Approver',
            'name_ar' => 'معتمد الطلبات',
            'description' => 'Approves the leave and permission requests routed to this person. No access to other requests or to administration.',
            'delegates' => [],
            // Holding it makes nobody a protected account: it is an ordinary working permission, not administration.
            'privileged' => false,
            'permissions' => ['requests.approve_assigned'],
        ],
        'system_super_admin' => [
            'name' => 'System Super Admin',
            'name_ar' => 'مدير النظام الأعلى',
            'description' => 'Highest application administrator of ONE tenant. Protected, singleton, provisioned only by the trusted operator command. Never platform authority.',
            // Exclusive: at most one holder per tenant (database-enforced).
            'exclusive' => true,
            // May delegate every assignable tenant permission. Protected permissions and this role itself are never delegable.
            'delegates' => 'assignable',
            // Every assignable permission (HR operations + roles & permissions) plus the protected tenant administration permissions.
            'permissions' => 'all_plus_protected',
        ],
    ],
];
