<?php

namespace App\Projects;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Project;
use App\Models\User;
use App\Organization\OrgService;
use App\Rbac\PermissionResolver;
use App\Rbac\RbacDenied;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Shared transaction-safe helpers: tenant lock first, fresh actor and permission re-check under the lock, audit that rolls back on failure. */
abstract class ProjectBase
{
    public function __construct(protected AuditLogger $audit, protected ProjectAccess $access) {}

    public static function deny(int $status, string $code, array $meta = []): RbacDenied
    {
        return new RbacDenied($status, $code, __("projects.$code"), [], $meta);
    }

    public static function today(int $companyId): string
    {
        return OrgService::today($companyId);
    }

    /** Lock the tenant FIRST, then re-read the actor. Platform super admins and inactive accounts never act on projects. */
    protected function begin(User $actor): User
    {
        Company::withoutGlobalScopes()->whereKey($actor->company_id)->lockForUpdate()->first();
        PermissionResolver::flush();
        $fresh = User::withoutGlobalScopes()->whereKey($actor->id)->first();
        PermissionResolver::flush();
        if (! $fresh || ! $fresh->is_active || $fresh->trashed() || $fresh->isSuperAdmin() || $fresh->company_id !== $actor->company_id) {
            throw self::deny(403, 'forbidden');
        }

        return $fresh;
    }

    protected function requirePerm(User $actor, string $code): void
    {
        if (! PermissionResolver::has($actor, $code)) {
            throw self::deny(403, 'forbidden');
        }
    }

    protected function project(User $actor, int $id, bool $lock = true): Project
    {
        // Removed projects (soft-deleted tombstones) are never reachable through ordinary operations; the tombstone only keeps the code reserved and the audit trail.
        $q = Project::withoutGlobalScopes()->where('company_id', $actor->company_id)->whereNull('deleted_at')->whereKey($id);
        $p = ($lock ? $q->lockForUpdate() : $q)->first();
        if (! $p) {
            throw self::deny(404, 'not_found');
        }

        return $p;
    }

    protected function employee(User $actor, int $id, bool $lock = true): Employee
    {
        $q = Employee::withoutGlobalScopes()->where('company_id', $actor->company_id)->whereKey($id)->whereNull('deleted_at');
        $e = ($lock ? $q->lockForUpdate() : $q)->first();
        if (! $e) {
            throw ValidationException::withMessages(['employee_id' => [__('projects.employee_invalid')]]);
        }

        return $e;
    }

    protected function reason(?string $reason): ?string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            return null;
        }
        if (mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => [__('projects.reason_too_long')]]);
        }

        return $reason;
    }

    protected function confirmed(mixed $confirm): void
    {
        if ($confirm !== true && $confirm !== 'true' && $confirm !== 1 && $confirm !== '1') {
            throw ValidationException::withMessages(['confirm' => [__('projects.confirmation_required')]]);
        }
    }

    protected function auditOrFail(string $action, Model $model, ?array $before, ?array $after, User $actor, ?string $reason = null): void
    {
        if ($this->audit->log($action, $model, $before, $after, $actor, $reason) === null) {
            throw new RuntimeException('Audit record could not be written; the change was rolled back.');
        }
    }

    /** Audit snapshot: never includes notes or free text from employees. */
    protected function psnap(Project $p): array
    {
        return $p->only(['code', 'name', 'name_ar', 'client', 'project_type', 'location', 'start_date', 'expected_end_date', 'actual_end_date', 'status', 'is_active']);
    }

    protected static function d(mixed $v): ?string
    {
        return $v === null ? null : (is_string($v) ? substr($v, 0, 10) : $v->toDateString());
    }
}
