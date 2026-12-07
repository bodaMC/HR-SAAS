<?php

use App\Http\Controllers\Api\V1\Access\AccessUserController;
use App\Http\Controllers\Api\V1\Access\RoleController;
use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\ApprovalInboxController;
use App\Http\Controllers\Api\V1\ApprovalRouteController;
use App\Http\Controllers\Api\V1\ApprovalWorkflowLifecycleController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\BalanceAccountingController;
use App\Http\Controllers\Api\V1\BalanceCutoverController;
use App\Http\Controllers\Api\V1\BalanceImportController;
use App\Http\Controllers\Api\V1\BalancePolicyController;
use App\Http\Controllers\Api\V1\BalanceReconciliationController;
use App\Http\Controllers\Api\V1\CompanyHolidayController;
use App\Http\Controllers\Api\V1\CompanyWorkScheduleController;
use App\Http\Controllers\Api\V1\CompensatoryTimeController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\EligibilityController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\JobTitleController;
use App\Http\Controllers\Api\V1\LeaveAllocationController;
use App\Http\Controllers\Api\V1\LeaveRequestController;
use App\Http\Controllers\Api\V1\LeaveTypeController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\PermissionRequestController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectStaffingController;
use App\Http\Controllers\Api\V1\ProjectStructureController;
use App\Http\Controllers\Api\V1\SuperAdminController;
use App\Http\Controllers\Api\V1\WorkPolicyController;
use App\WorkPolicies\WorkPolicyService;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // ─── Public Auth Routes ───────────────────────────────────────────────
    Route::prefix('auth')->group(function () {
        // Phase 3.3: unrestricted public company registration was removed. Companies are provisioned by the
        // trusted operator command (php artisan tenant:provision).
        Route::post('/login', [AuthController::class, 'login']);

        Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
            Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::get('/me', [AuthController::class, 'me'])->name('auth.me');
            Route::post('/change-password', [ProfileController::class, 'changePassword'])->middleware('throttle:password')->name('auth.change-password');
        });
    });

    // ─── Tenant-Scoped Routes ─────────────────────────────────────────────
    Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
        Route::prefix('attendance')->controller(AttendanceController::class)->group(function () {
            Route::post('corrections/preview', 'correctionPreview')->middleware('throttle:90,1');
            Route::post('corrections/apply', 'correctionApply')->middleware('throttle:90,1');
            Route::get('daily', 'daily');
            Route::get('days/{employee}', 'day')->whereNumber('employee');
            Route::get('imports', 'imports');
            Route::get('imports/{id}', 'history')->whereNumber('id');
            Route::get('roster', 'roster');
            Route::get('mappings', 'mappings');
            Route::post('previews', 'preview')->middleware('throttle:account-admin');
            Route::get('previews/{preview}', 'refresh')->whereUuid('preview');
            Route::post('previews/{preview}/plan', 'plan')->whereUuid('preview');
            Route::post('previews/{preview}/apply', 'apply')->whereUuid('preview')->middleware('throttle:account-admin');
        });

        // Phase 7 — Core HR Entities
        Route::apiResource('departments', DepartmentController::class);
        Route::get('job-titles/eligible', [EligibilityController::class, 'jobTitlesFor']);
        Route::get('job-titles/compatibility-report', [EligibilityController::class, 'jobTitleReport']);
        Route::apiResource('job-titles', JobTitleController::class);
        Route::get('employees/manager-candidates', [EligibilityController::class, 'managerCandidates']);
        Route::get('employees/manager-compatibility-report', [EligibilityController::class, 'managerReport']);
        Route::get('employees/{employee}/manager-scope', [EligibilityController::class, 'showScope'])->whereNumber('employee');
        Route::put('employees/{employee}/manager-scope', [EligibilityController::class, 'setScope'])->whereNumber('employee')->middleware('throttle:account-admin');
        Route::apiResource('employees', EmployeeController::class);

        // Phase 3.3 — employee lifecycle and login-account lifecycle
        Route::post('employees/{employee}/terminate', [EmployeeController::class, 'terminate'])->whereNumber('employee');
        Route::post('employees/{employee}/reactivate', [EmployeeController::class, 'reactivate'])->whereNumber('employee');
        Route::get('employees/{employee}/picture', [ProfileController::class, 'employeePicture'])->whereNumber('employee');
        Route::prefix('employees/{employee}/account')->whereNumber('employee')->group(function () {
            Route::get('/', [AccountController::class, 'show']);
            Route::post('/', [AccountController::class, 'store'])->middleware('throttle:account-admin');
            Route::get('link-candidates', [AccountController::class, 'linkCandidates'])->middleware('throttle:account-admin');
            Route::post('link', [AccountController::class, 'link'])->middleware('throttle:account-admin');
            Route::post('unlink', [AccountController::class, 'unlink'])->middleware('throttle:account-admin');
            Route::post('reset-password', [AccountController::class, 'resetPassword'])->middleware('throttle:account-admin');
            Route::post('deactivate', [AccountController::class, 'deactivate'])->middleware('throttle:account-admin');
            Route::post('reactivate', [AccountController::class, 'reactivate'])->middleware('throttle:account-admin');
        });

        // Phase 3.4 — organizational structure (reads: any current employee; writes: explicit permissions)
        Route::prefix('organization')->group(function () {
            Route::get('chart', [OrganizationController::class, 'chart']);
            Route::get('people/{employee}', [OrganizationController::class, 'person'])->whereNumber('employee');
            Route::get('employees/{employee}/picture', [OrganizationController::class, 'picture'])->whereNumber('employee');
            Route::get('departments/{department}/members', [OrganizationController::class, 'departmentMembers'])->whereNumber('department');
            Route::get('eligible-employees', [OrganizationController::class, 'eligibleEmployees']);
            Route::get('unassigned', [OrganizationController::class, 'unassigned']);
            Route::get('people-without-position', [OrganizationController::class, 'peopleWithoutPosition']);
            Route::get('positions', [OrganizationController::class, 'positions']);
            Route::post('positions', [OrganizationController::class, 'store'])->middleware('throttle:account-admin');
            Route::get('positions/{position}', [OrganizationController::class, 'show'])->whereNumber('position');
            Route::put('positions/{position}', [OrganizationController::class, 'update'])->whereNumber('position')->middleware('throttle:account-admin');
            Route::get('positions/{position}/history', [OrganizationController::class, 'history'])->whereNumber('position');
            Route::get('positions/{position}/removal-preview', [OrganizationController::class, 'removalPreview'])->whereNumber('position');
            Route::post('positions/{position}/delete', [OrganizationController::class, 'destroy'])->whereNumber('position')->middleware('throttle:account-admin');
            Route::post('positions/{position}/archive', [OrganizationController::class, 'archive'])->whereNumber('position')->middleware('throttle:account-admin');
            Route::post('positions/{position}/restore', [OrganizationController::class, 'restore'])->whereNumber('position')->middleware('throttle:account-admin');
            Route::post('positions/{position}/reparent', [OrganizationController::class, 'reparent'])->whereNumber('position')->middleware('throttle:account-admin');
            Route::post('positions/{position}/assignments', [OrganizationController::class, 'assign'])->whereNumber('position')->middleware('throttle:account-admin');
            Route::post('assignments/{assignment}/end', [OrganizationController::class, 'endAssignment'])->whereNumber('assignment')->middleware('throttle:account-admin');
            Route::post('assignments/{assignment}/void', [OrganizationController::class, 'voidAssignment'])->whereNumber('assignment')->middleware('throttle:account-admin');
            Route::post('assignments/{assignment}/reinstate', [OrganizationController::class, 'reinstateAssignment'])->whereNumber('assignment')->middleware('throttle:account-admin');
            Route::post('assignments/{assignment}/replace', [OrganizationController::class, 'replaceAssignment'])->whereNumber('assignment')->middleware('throttle:account-admin');
            Route::post('assignments/{assignment}/placement', [OrganizationController::class, 'placement'])->whereNumber('assignment')->middleware('throttle:account-admin');
        });
        Route::get('employees/{employee}/organization', [OrganizationController::class, 'employeeOrganization'])->whereNumber('employee');
        Route::get('me/organization', [OrganizationController::class, 'myOrganization']);

        // Phase 3.3 — My Profile (self-service; phone and picture only)
        Route::prefix('me/profile')->group(function () {
            Route::get('/', [ProfileController::class, 'show']);
            Route::put('/', [ProfileController::class, 'update']);
            Route::post('picture', [ProfileController::class, 'uploadPicture']);
            Route::delete('picture', [ProfileController::class, 'removePicture']);
            Route::get('picture', [ProfileController::class, 'ownPicture']);
        });

        // Phase 8 — Work Schedule & Holidays
        Route::get('work-schedule', [CompanyWorkScheduleController::class, 'show']);
        Route::put('work-schedule', [CompanyWorkScheduleController::class, 'update']);

        Route::get('holidays', [CompanyHolidayController::class, 'index']);
        Route::post('holidays', [CompanyHolidayController::class, 'store']);
        Route::delete('holidays/{holiday}', [CompanyHolidayController::class, 'destroy']);

        // Phase 3.6 Work Policy Management
        Route::prefix('work-policies')->whereNumber(['id', 'employee'])->group(function () {
            Route::get('balance', [BalancePolicyController::class, 'index']);
            Route::post('balance/presets', [BalancePolicyController::class, 'store']);
            Route::put('balance/presets/{id}', [BalancePolicyController::class, 'update']);
            Route::post('balance/presets/{id}/remove', [BalancePolicyController::class, 'remove']);
            Route::post('balance/presets/{id}/upgrade', [BalancePolicyController::class, 'upgrade']);
            Route::post('balance/presets/{id}/apply', [BalancePolicyController::class, 'apply']);
            Route::post('balance/versions/{id}/cancel', [BalancePolicyController::class, 'cancel']);
            Route::post('balance/versions/{id}/correct', [BalancePolicyController::class, 'correct']);
            Route::post('balance/versions/{id}/end', [BalancePolicyController::class, 'end']);
            Route::get('schedules', [WorkPolicyController::class, 'schedules']);
            Route::post('schedules', [WorkPolicyController::class, 'createSchedule']);
            Route::match(['put', 'patch'], 'schedules/{id}', [WorkPolicyController::class, 'updateSchedule']);
            Route::get('policies/{type}', [WorkPolicyController::class, 'policies'])->whereIn('type', array_keys(WorkPolicyService::POLICIES));
            Route::post('policies/{type}', [WorkPolicyController::class, 'savePolicy'])->whereIn('type', array_keys(WorkPolicyService::POLICIES));
            Route::post('policies/{type}/{id}/{action}', [WorkPolicyController::class, 'changePolicy'])->whereIn('type', array_keys(WorkPolicyService::POLICIES))->whereIn('action', ['correct', 'end', 'cancel']);
            Route::get('assignments', [WorkPolicyController::class, 'assignments']);
            Route::post('assignments', [WorkPolicyController::class, 'assign']);
            Route::post('assignments/{id}/end', [WorkPolicyController::class, 'endAssignment']);
            Route::post('assignments/{id}/cancel', [WorkPolicyController::class, 'cancelAssignment']);
            Route::post('employees/{employee}/payment-basis/{id}/cancel', [WorkPolicyController::class, 'cancelPaymentBasis']);
            Route::post('employees/{employee}/overtime-multiplier/{id}/cancel', [WorkPolicyController::class, 'cancelMultiplier']);
            Route::get('context', [WorkPolicyController::class, 'context']);
            Route::get('employees/{employee}/settings', [WorkPolicyController::class, 'settings']);
            Route::post('employees/{employee}/payment-basis', [WorkPolicyController::class, 'paymentBasis']);
            Route::post('employees/{employee}/overtime-multiplier', [WorkPolicyController::class, 'multiplier']);
            Route::get('ramadan-readiness', [WorkPolicyController::class, 'ramadanReadiness']);
            Route::post('ramadan-impact', [WorkPolicyController::class, 'ramadanImpact']);
            Route::get('holidays', [WorkPolicyController::class, 'holidays']);
            Route::post('holidays', [WorkPolicyController::class, 'createHoliday']);
            Route::match(['put', 'patch'], 'holidays/{id}', [WorkPolicyController::class, 'updateHoliday']);
            Route::get('employees', [WorkPolicyController::class, 'employees']);
            Route::get('resolve', [WorkPolicyController::class, 'resolve']);
        });

        // Phase 8 — Projects
        Route::get('projects', [ProjectController::class, 'index']);
        Route::post('projects', [ProjectController::class, 'store']);
        Route::prefix('projects/{project}')->whereNumber(['project', 'assignment', 'sub', 'phase'])->group(function () {
            Route::get('/', [ProjectController::class, 'show']);
            Route::match(['put', 'patch'], '/', [ProjectController::class, 'update']);
            Route::delete('/', [ProjectController::class, 'destroy']);
            Route::post('assign-employees', [ProjectController::class, 'assignEmployees']);
            Route::post('transitions/preview', [ProjectController::class, 'transitionPreview']);
            Route::post('transitions/confirm', [ProjectController::class, 'transitionConfirm']);
            Route::post('removal/preview', [ProjectController::class, 'removalPreview']);
            Route::post('removal/confirm', [ProjectController::class, 'destroy']);
            Route::get('team', [ProjectStaffingController::class, 'team']);
            Route::get('management', [ProjectStaffingController::class, 'management']);
            Route::get('matrix', [ProjectStaffingController::class, 'matrix']);
            Route::get('structure', [ProjectStaffingController::class, 'structure']);
            Route::get('history', [ProjectStaffingController::class, 'history']);
            Route::get('eligible-employees', [ProjectStaffingController::class, 'eligible']);
            Route::post('assignments', [ProjectStaffingController::class, 'assign']);
            Route::post('assignments/{assignment}/end', [ProjectStaffingController::class, 'end']);
            Route::match(['put', 'patch'], 'assignments/{assignment}', [ProjectStaffingController::class, 'note']);
            Route::post('assignments/{assignment}/correct', [ProjectStaffingController::class, 'correct']);
            Route::post('assignments/{assignment}/void', [ProjectStaffingController::class, 'voidIt']);
            Route::post('assignments/{assignment}/replace', [ProjectStaffingController::class, 'replace']);
            Route::post('scopes/{kind}/{scope}/transitions/preview', [ProjectStructureController::class, 'scopePreview'])->whereIn('kind', ['subproject', 'phase'])->whereNumber('scope');
            Route::post('scopes/{kind}/{scope}/transitions/confirm', [ProjectStructureController::class, 'scopeConfirm'])->whereIn('kind', ['subproject', 'phase'])->whereNumber('scope');
            Route::post('subprojects', [ProjectStructureController::class, 'createSubproject']);
            Route::match(['put', 'patch'], 'subprojects/{sub}', [ProjectStructureController::class, 'updateSubproject']);
            Route::delete('subprojects/{sub}', [ProjectStructureController::class, 'removeSubproject']);
            Route::post('phases', [ProjectStructureController::class, 'createPhase']);
            Route::match(['put', 'patch'], 'phases/{phase}', [ProjectStructureController::class, 'updatePhase']);
            Route::delete('phases/{phase}', [ProjectStructureController::class, 'removePhase']);
            Route::post('apply-template', [ProjectStructureController::class, 'applyTemplate']);
        });
        Route::get('me/projects', [ProjectStaffingController::class, 'mine']);
        Route::get('employees/{employee}/projects', [ProjectStaffingController::class, 'employeeProjects'])->whereNumber('employee');
        Route::get('employees/{employee}/project-impact', [ProjectStaffingController::class, 'employeeImpact'])->whereNumber('employee');
        Route::get('project-roles', [ProjectStructureController::class, 'roles']);
        Route::post('project-roles', [ProjectStructureController::class, 'saveRole']);
        Route::match(['put', 'patch'], 'project-roles/{role}', [ProjectStructureController::class, 'saveRole'])->whereNumber('role');
        Route::get('project-phase-templates', [ProjectStructureController::class, 'templates']);
        Route::post('project-phase-templates', [ProjectStructureController::class, 'saveTemplate']);
        Route::match(['put', 'patch'], 'project-phase-templates/{template}', [ProjectStructureController::class, 'saveTemplate'])->whereNumber('template');

        // Phase 8 — Leave Types
        Route::apiResource('leave-types', LeaveTypeController::class)->except(['destroy']);

        Route::get('balances', [BalanceAccountingController::class, 'index']);
        Route::get('balances/leave-preview', [BalanceAccountingController::class, 'preview']);
        Route::post('balances/leave-preview', [BalanceAccountingController::class, 'preview']);
        Route::get('balances/employees', [BalanceAccountingController::class, 'employees']);
        Route::get('balances/exceptions', [BalanceAccountingController::class, 'exceptions']);
        Route::get('balances/review-items', [BalanceAccountingController::class, 'reviewItems']);
        Route::post('balances/review-items/{id}/resolve', [BalanceAccountingController::class, 'resolveReviewItem'])->whereNumber('id');
        Route::post('balances/sick-settlement-corrections', [BalanceAccountingController::class, 'correctSickSettlement']);
        Route::post('balances/status-intervals', [BalanceAccountingController::class, 'recordStatusInterval']);
        Route::post('balances/status-intervals/{id}/change', [BalanceAccountingController::class, 'changeStatusInterval'])->whereNumber('id');
        Route::post('balances/permission-preview', [BalanceAccountingController::class, 'permissionPreview']);
        Route::post('balances/grants', [BalanceAccountingController::class, 'grant']);
        Route::post('balances/adjustments', [BalanceAccountingController::class, 'adjust']);
        Route::post('balances/counter-adjustments', [BalanceAccountingController::class, 'adjustCounter']);
        Route::post('balances/end-service', [BalanceAccountingController::class, 'endService']);
        Route::post('balances/debt', [BalanceAccountingController::class, 'debt']);
        Route::post('balances/worked-time', [BalanceAccountingController::class, 'workedTime']);
        Route::post('balances/worked-time/{id}/reverse', [BalanceAccountingController::class, 'reverseWorkedTime'])->whereNumber('id');
        Route::post('balances/reconcile-rates', [BalanceAccountingController::class, 'reconcileRates']);
        Route::post('balances/debt/{id}/cancel', [BalanceAccountingController::class, 'cancelDebt'])->whereNumber('id');
        Route::post('balances/absence/{id}', [BalanceAccountingController::class, 'absence'])->whereNumber('id');
        Route::post('balances/absence/{id}/reverse', [BalanceAccountingController::class, 'reverseAbsence'])->whereNumber('id');
        Route::post('balances/imports/xls', [BalanceImportController::class, 'workbook']);
        Route::post('balances/imports/profiles', [BalanceImportController::class, 'profile']);
        Route::get('balances/imports', [BalanceImportController::class, 'index']);
        Route::get('balances/imports/employees', [BalanceImportController::class, 'employees']);
        Route::get('balances/imports/{id}', [BalanceImportController::class, 'show'])->whereNumber('id');
        Route::post('balances/imports', [BalanceImportController::class, 'stage']);
        Route::post('balances/imports/{id}/apply', [BalanceImportController::class, 'apply'])->whereNumber('id');
        Route::post('balances/imports/{id}/cancel', [BalanceImportController::class, 'cancel'])->whereNumber('id');
        Route::post('balances/import-rows/{id}/reverse', [BalanceImportController::class, 'reverseRow'])->whereNumber('id');
        Route::post('balances/import-rows/{id}/match', [BalanceImportController::class, 'match'])->whereNumber('id');
        Route::get('balances/cutover', [BalanceCutoverController::class, 'status']);
        Route::post('balances/cutover/activate', [BalanceCutoverController::class, 'activate']);
        Route::post('balances/cutover/employees/{employee}/review', [BalanceCutoverController::class, 'review'])->whereNumber('employee');
        Route::post('balances/qualifications', [BalanceAccountingController::class, 'qualify']);
        Route::post('balances/qualification-corrections', [BalanceAccountingController::class, 'correctQualification']);
        Route::post('balances/administrative', [BalanceAccountingController::class, 'administrative']);
        Route::post('balances/administrative/{id}/cancel', [BalanceAccountingController::class, 'cancelAdministrative'])->whereNumber('id');
        Route::post('balances/close-year', [BalanceAccountingController::class, 'closeYear']);
        Route::post('balances/emergency/{id}', [BalanceAccountingController::class, 'emergency'])->whereNumber('id');

        // Phase 8 — Leave Allocations
        Route::get('leave-allocations', [LeaveAllocationController::class, 'index']);
        Route::post('leave-allocations', [LeaveAllocationController::class, 'store']);
        Route::get('leave-allocations/{leaveAllocation}', [LeaveAllocationController::class, 'show']);
        Route::post('leave-allocations/calculate-statutory', [LeaveAllocationController::class, 'calculateStatutory']);

        // Phase 4.1.B — Approval routes (configuration, organization preview, submission preview)
        Route::get('approval-routes', [ApprovalRouteController::class, 'index']);
        Route::post('approval-routes/{id}/retire', [ApprovalRouteController::class, 'retire'])->whereNumber('id');
        Route::get('approval-routes/suggest', [ApprovalRouteController::class, 'suggest']);
        Route::get('approval-routes/employees', [ApprovalRouteController::class, 'searchEmployees']);
        Route::put('approval-routes/{requestType}', [ApprovalRouteController::class, 'save']);
        Route::get('routing-preview', [ApprovalRouteController::class, 'preview']);
        Route::get('approver-candidates', [ApprovalRouteController::class, 'candidates']);

        // Phase 4.1.C — Approval Center and HR request lists
        Route::get('approvals', [ApprovalInboxController::class, 'index']);
        Route::get('balance-reconciliation', [BalanceReconciliationController::class, 'index']);

        // Phase 8 — Leave Requests
        Route::post('approval-workflows/{workflow}/resolve-legacy', [LeaveRequestController::class, 'resolveLegacy'])->whereNumber('workflow');
        Route::put('approval-workflows/executive-leave/{position}', [LeaveRequestController::class, 'configureExecutiveLeave'])->whereNumber('position');
        Route::get('leave-requests', [LeaveRequestController::class, 'index']);
        Route::post('leave-requests', [LeaveRequestController::class, 'store']);
        Route::get('leave-requests/{leaveRequest}', [LeaveRequestController::class, 'show']);
        Route::post('leave-requests/{leaveRequest}/approve', [LeaveRequestController::class, 'approve']);
        Route::post('leave-requests/{leaveRequest}/reject', [LeaveRequestController::class, 'reject']);
        Route::post('leave-requests/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel']);
        Route::post('leave-requests/{leaveRequest}/reassign', [LeaveRequestController::class, 'reassign']);

        // Phase 8 — Permission Requests
        Route::get('permission-requests', [PermissionRequestController::class, 'index']);
        // UAT-21 / R3: administrative repair for a stuck workflow — diagnostic and terminate with a recorded reason.
        Route::get('approval-workflows/{workflow}/diagnostic', [ApprovalWorkflowLifecycleController::class, 'diagnostic']);
        Route::post('approval-workflows/{workflow}/terminate', [ApprovalWorkflowLifecycleController::class, 'terminate']);
        Route::post('permission-requests', [PermissionRequestController::class, 'store']);
        Route::get('permission-requests/{permissionRequest}', [PermissionRequestController::class, 'show']);
        Route::post('permission-requests/{permissionRequest}/approve', [PermissionRequestController::class, 'approve']);
        Route::post('permission-requests/{permissionRequest}/reject', [PermissionRequestController::class, 'reject']);
        Route::post('permission-requests/{permissionRequest}/cancel', [PermissionRequestController::class, 'cancel']);
        Route::post('permission-requests/{permissionRequest}/reassign', [PermissionRequestController::class, 'reassign']);
        Route::get('permission-balance', [PermissionRequestController::class, 'getBalance']);

        // Phase 8 — Compensatory Time
        Route::get('compensatory-balance', [CompensatoryTimeController::class, 'getBalance']);
        Route::post('compensatory-time/accrue', [CompensatoryTimeController::class, 'accrue']);
        Route::post('compensatory-time/convert', [CompensatoryTimeController::class, 'convert']);
        // UAT-09: the authorized HR conversion surface — ratio in force, preview, confirmation, history and reversal.
        Route::get('compensatory-conversions', [CompensatoryTimeController::class, 'conversions']);
        Route::post('compensatory-conversions/preview', [CompensatoryTimeController::class, 'previewConversion']);
        Route::post('compensatory-conversions', [CompensatoryTimeController::class, 'convertDays']);
        Route::post('compensatory-conversions/{conversion}/reverse', [CompensatoryTimeController::class, 'reverseConversion']);

        // Phase 8 — Notifications
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markAsRead']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead']);

        // Phase 3.2 — Roles & Permissions (authorization is permission-based, enforced in the service layer)
        Route::prefix('access')->group(function () {
            Route::get('permissions', [RoleController::class, 'permissions']);
            Route::get('roles', [RoleController::class, 'index']);
            Route::post('roles', [RoleController::class, 'store']);
            Route::get('roles/{role}', [RoleController::class, 'show']);
            Route::put('roles/{role}', [RoleController::class, 'update']);
            Route::delete('roles/{role}', [RoleController::class, 'destroy']);
            Route::get('users', [AccessUserController::class, 'index']);
            Route::get('users/{user}/permissions', [AccessUserController::class, 'permissions'])->whereNumber('user');
            Route::put('users/{user}/roles', [AccessUserController::class, 'syncRoles'])->whereNumber('user');
        });

        // Phase 8 — Audit Logs (audit_logs.view = everything; audit_logs.view_operational = operational events only)
        Route::get('audit-logs', [AuditLogController::class, 'index']);
        Route::get('audit-logs/{auditLog}', [AuditLogController::class, 'show'])->whereNumber('auditLog');
    });

    // ─── Super Admin Routes (system-level, no tenant middleware) ─────────
    Route::middleware(['auth:sanctum'])->prefix('super-admin')->group(function () {
        Route::get('tenants', [SuperAdminController::class, 'listTenants']);
        Route::post('override-workflow', [SuperAdminController::class, 'overrideWorkflow']);
    });
});
