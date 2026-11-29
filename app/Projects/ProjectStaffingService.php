<?php

namespace App\Projects;

use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectAssignment;
use App\Models\User;
use App\Rbac\PermissionResolver;
use App\Rbac\RbacDenied;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Effective-dated staffing. There are no allocation percentages anywhere. Inheritance is DERIVED at read time (a project-wide assignment covers
 * every subproject and phase); nothing inherited is stored, so ending the project-wide row ends the inheritance with it.
 */
class ProjectStaffingService extends ProjectBase
{
    public const OPEN_STAFFING = ['draft', 'active'];

    public const OPEN_SCOPE = ['planned', 'active', 'on_hold'];

    private function fail(string $field, string $key, array $meta = []): never
    {
        throw ValidationException::withMessages([$field => [__("projects.$key", $meta)]]);
    }

    /**
     * Bulk or single assignment; all rows succeed or none do.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<ProjectAssignment>
     */
    public function assign(User $actor, int $projectId, array $rows): array
    {
        if (count($rows) < 1 || count($rows) > 200) {
            $this->fail('assignments', 'rows_limit');
        }

        return DB::transaction(function () use ($actor, $projectId, $rows) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $projectId);
            $today = self::today($actor->company_id);
            $this->assertVisible($actor, $p, $today);
            if (! in_array($p->status, self::OPEN_STAFFING, true)) {
                throw self::deny(409, $p->status === null ? 'legacy_project_not_migrated' : 'staffing_closed', ['status' => (string) $p->status]);
            }
            $ids = collect($rows)->pluck('employee_id')->map(fn ($v) => (int) $v)->unique()->sort()->values();
            $emps = Employee::withoutGlobalScopes()->where('company_id', $actor->company_id)->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $out = [];
            foreach ($rows as $i => $r) {
                $e = $emps[(int) ($r['employee_id'] ?? 0)] ?? null;
                if (! $e) {
                    $this->fail("assignments.$i.employee_id", 'employee_invalid');
                }
                $out[] = $this->createOne($actor, $p, $e, $r, $today, "assignments.$i");
            }

            return $out;
        });
    }

    private function assertVisible(User $actor, Project $p, string $today): void
    {
        if (! $this->access->canSee($actor, $p->id, $today) && ! PermissionResolver::has($actor, 'projects.members.manage.any') && ! PermissionResolver::has($actor, 'projects.managers.manage.any')) {
            throw self::deny(404, 'not_found');
        }
    }

    private function createOne(User $actor, Project $p, Employee $e, array $r, string $today, string $path): ProjectAssignment
    {
        $role = DB::table('project_roles')->where('company_id', $actor->company_id)->where('id', (int) ($r['project_role_id'] ?? 0))->first();
        if (! $role || ! $role->is_active) {
            $this->fail("$path.project_role_id", 'role_invalid');
        }
        $class = $role->functional_class;
        $scope = $r['scope_type'] ?? 'project';
        [$target, $sub, $ph] = $this->resolveScope($p, $scope, $r, $path);
        $this->authorizeStaffing($actor, $p, $e, $class, $target, $today);
        if (! ProjectAccess::employeeEligible($e)) {
            $this->fail("$path.employee_id", 'employee_ineligible');
        }
        if (in_array($class, ProjectAccess::MANAGEMENT, true) && $e->user_id && ! User::withoutGlobalScopes()->whereKey($e->user_id)->where('company_id', $actor->company_id)->where('is_active', true)->exists()) {
            $this->fail("$path.employee_id", 'account_ineligible');
        }
        $start = isset($r['starts_on']) && $r['starts_on'] !== '' ? substr((string) $r['starts_on'], 0, 10) : $today;
        $end = isset($r['ends_on']) && $r['ends_on'] !== '' ? substr((string) $r['ends_on'], 0, 10) : null;
        $this->checkWindow($p, $start, $end, $path);
        $this->checkSeats($p->company_id, $p->id, $e->id, $role->id, $class, $scope, $sub, $ph, $start, $end, null, $path);
        $a = new ProjectAssignment;
        $a->forceFill(['company_id' => $p->company_id, 'project_id' => $p->id, 'employee_id' => $e->id, 'project_role_id' => $role->id, 'role_class' => $class, 'scope_type' => $scope,
            'subproject_id' => $sub, 'phase_id' => $ph, 'starts_on' => $start, 'ends_on' => $end, 'notes' => isset($r['notes']) ? mb_substr((string) $r['notes'], 0, 1000) : null,
            'status' => 'active', 'source' => 'manual', 'created_by' => $actor->id])->save();
        $this->auditOrFail('project.assignment.created', $a, null, app(ProjectService::class)->asnap($a), $actor);

        return $a;
    }

    /** @return array{0: array<string,mixed>, 1: ?int, 2: ?int} target descriptor, subproject id, phase id */
    private function resolveScope(Project $p, string $scope, array $r, string $path): array
    {
        if ($scope === 'project') {
            return [['scope_type' => 'project'], null, null];
        }
        if ($scope === 'subproject') {
            $s = DB::table('project_subprojects')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('id', (int) ($r['subproject_id'] ?? 0))->first();
            if (! $s) {
                $this->fail("$path.subproject_id", 'scope_invalid');
            }
            if (! in_array($s->status, self::OPEN_SCOPE, true)) {
                $this->fail("$path.subproject_id", 'scope_closed');
            }

            return [['scope_type' => 'subproject', 'subproject_id' => $s->id], $s->id, null];
        }
        if ($scope === 'phase') {
            // Phases are discontinued: new assignments go to the whole project or a subproject. Existing phase assignments keep their history and can still be ended, corrected or replaced.
            $this->fail("$path.scope_type", 'phases_discontinued');
        }
        $this->fail("$path.scope_type", 'scope_invalid');
    }

    /** Explicit permissions only. An assignment alone grants nothing; management classes need the managers.* codes, never the members.* codes. */
    private function authorizeStaffing(User $actor, Project $p, Employee $target, string $class, array $targetScope, string $today, bool $ending = false): void
    {
        $mine = ProjectAccess::employeeOf($actor);
        $mgmt = in_array($class, ProjectAccess::MANAGEMENT, true);
        if ($mgmt) {
            // Nobody promotes themselves: creating, restoring, correcting or replacing into one's own management seat is refused for every permission level,
            // tenant-wide included. Only ENDING one's own seat is allowed, and only with the tenant-wide managers permission.
            if ($mine && $mine->id === $target->id && (! $ending || ! PermissionResolver::has($actor, 'projects.managers.manage.any'))) {
                throw self::deny(403, 'self_management_change');
            }
            $rootOnly = $class === 'main_manager' || ($class === 'acting_manager' && $targetScope['scope_type'] === 'project');
            $ok = PermissionResolver::has($actor, 'projects.managers.manage.any')
                || (! $rootOnly && PermissionResolver::has($actor, 'projects.managers.manage.managed') && ProjectAccess::covered($this->access->covers($actor, $p->id, $today), $targetScope));
            if (! $ok) {
                throw self::deny(403, 'forbidden');
            }

            return;
        }
        $ok = PermissionResolver::has($actor, 'projects.members.manage.any')
            || (PermissionResolver::has($actor, 'projects.members.manage.managed') && ProjectAccess::covered($this->access->covers($actor, $p->id, $today), $targetScope))
            || $this->access->departmentCan($actor, $p->id, $target->id, $today);
        if (! $ok) {
            throw self::deny(403, 'forbidden');
        }
    }

    private function checkWindow(Project $p, string $start, ?string $end, string $path): void
    {
        if ($end !== null && $end < $start) {
            $this->fail("$path.ends_on", 'dates_order');
        }
        $ps = self::d($p->start_date);
        if ($ps && $start < $ps) {
            $this->fail("$path.starts_on", 'before_project_start');
        }
    }

    /** Duplicate, excess and seat rules (the PostgreSQL exclusion constraints enforce the same on a race). */
    private function checkSeats(int $company, int $project, int $employee, int $roleId, string $class, string $scope, ?int $sub, ?int $ph, string $start, ?string $end, ?int $ignore, string $path): void
    {
        $base = fn () => DB::table('project_assignments')->where('company_id', $company)->where('project_id', $project)->where('status', 'active')
            ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $start))
            ->when($end !== null, fn ($q) => $q->where('starts_on', '<=', $end));
        $dup = $base()->where('employee_id', $employee)->where('project_role_id', $roleId)->where('scope_type', $scope)
            ->when($sub, fn ($q) => $q->where('subproject_id', $sub))->when($ph, fn ($q) => $q->where('phase_id', $ph))->exists();
        if ($dup) {
            $this->fail($path, 'duplicate_assignment');
        }
        if ($scope !== 'project' && $base()->where('employee_id', $employee)->where('project_role_id', $roleId)->where('scope_type', 'project')->exists()) {
            $this->fail($path, 'already_inherited');
        }
        if ($class === 'main_manager' && $base()->where('role_class', 'main_manager')->exists()) {
            throw self::deny(409, 'main_manager_seat_taken');
        }
        if ($class === 'acting_manager' && $base()->where('role_class', 'acting_manager')->where('scope_type', $scope)
            ->when($sub, fn ($q) => $q->where('subproject_id', $sub))->when($ph, fn ($q) => $q->where('phase_id', $ph))->exists()) {
            throw self::deny(409, 'acting_manager_seat_taken');
        }
    }

    private function lockedAssignment(User $actor, Project $p, int $id): ProjectAssignment
    {
        $a = ProjectAssignment::query()->where('company_id', $actor->company_id)->where('project_id', $p->id)->whereKey($id)->lockForUpdate()->first();
        if (! $a) {
            throw self::deny(404, 'not_found');
        }

        return $a;
    }

    /** End (or schedule the end of) a current assignment. A future-dated assignment that never started is cancelled. */
    public function end(User $actor, int $projectId, int $assignmentId, ?string $endsOn, ?string $reason): ProjectAssignment
    {
        return DB::transaction(function () use ($actor, $projectId, $assignmentId, $endsOn, $reason) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $projectId);
            $today = self::today($actor->company_id);
            $this->assertVisible($actor, $p, $today);
            if ($p->status === 'archived') {
                throw self::deny(409, 'staffing_closed');
            }
            $a = $this->lockedAssignment($actor, $p, $assignmentId);
            $this->requireLive($a, $today);
            $e = Employee::withoutGlobalScopes()->where('company_id', $actor->company_id)->whereKey($a->employee_id)->lockForUpdate()->first();
            [$target] = $this->resolveScopeOfRow($a);
            $this->authorizeStaffing($actor, $p, $e, $a->role_class, $target, $today, true);
            $reason = $this->reason($reason);
            $date = $endsOn ? substr($endsOn, 0, 10) : $today;
            $before = app(ProjectService::class)->asnap($a);
            if ($a->starts_on->toDateString() > $today && $date <= $a->starts_on->toDateString()) {
                $a->forceFill(['status' => 'cancelled', 'end_cause' => 'manual', 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => now()])->save();
            } else {
                if ($date < $a->starts_on->toDateString()) {
                    $this->fail('ends_on', 'dates_order');
                }
                if ($a->ends_on !== null && $a->ends_on->toDateString() < $date) {
                    $date = $a->ends_on->toDateString();
                }
                $done = $date <= $today;
                $a->forceFill(['ends_on' => $date, 'status' => $done ? 'ended' : 'active', 'end_cause' => $done ? 'manual' : null, 'end_reason' => $done ? $reason : null, 'ended_by' => $done ? $actor->id : null, 'ended_at' => $done ? now() : null])->save();
            }
            $this->auditOrFail('project.assignment.ended', $a, $before, app(ProjectService::class)->asnap($a) + ['cause' => 'manual'], $actor, $reason);

            return $a;
        });
    }

    /** Edit the note of a current assignment. Dates and roles change by ending and creating a new assignment so history stays intact. */
    public function updateNote(User $actor, int $projectId, int $assignmentId, ?string $notes): ProjectAssignment
    {
        return DB::transaction(function () use ($actor, $projectId, $assignmentId, $notes) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $projectId);
            $today = self::today($actor->company_id);
            $this->assertVisible($actor, $p, $today);
            $a = $this->lockedAssignment($actor, $p, $assignmentId);
            $this->requireLive($a, $today);
            $e = Employee::withoutGlobalScopes()->where('company_id', $actor->company_id)->whereKey($a->employee_id)->lockForUpdate()->first();
            [$target] = $this->resolveScopeOfRow($a);
            $this->authorizeStaffing($actor, $p, $e, $a->role_class, $target, $today);
            $a->forceFill(['notes' => $notes === null ? null : mb_substr($notes, 0, 1000)])->save();
            $this->auditOrFail('project.assignment.updated', $a, null, ['assignment_id' => $a->id, 'note_changed' => true], $actor);

            return $a;
        });
    }

    /** Only a current or scheduled active row may be changed. Naturally expired rows (end date passed) and lifecycle-closed rows are history and stay untouched. */
    private function requireLive(ProjectAssignment $a, string $today): void
    {
        if ($a->status !== 'active' || ($a->ends_on !== null && $a->ends_on->toDateString() < $today)) {
            throw self::deny(409, 'assignment_not_current');
        }
    }

    private function needReason(?string $reason): string
    {
        $r = $this->reason($reason);
        if ($r === null) {
            throw ValidationException::withMessages(['reason' => [__('projects.reason_required')]]);
        }

        return $r;
    }

    private function lockEmployees(User $actor, array $ids)
    {
        return Employee::withoutGlobalScopes()->where('company_id', $actor->company_id)->whereIn('id', collect($ids)->unique()->sort()->values())->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private function assertEmployeeAssignable(User $actor, Employee $e, string $class, string $path): void
    {
        if (! ProjectAccess::employeeEligible($e)) {
            $this->fail("$path.employee_id", 'employee_ineligible');
        }
        if (in_array($class, ProjectAccess::MANAGEMENT, true) && $e->user_id && ! User::withoutGlobalScopes()->whereKey($e->user_id)->where('company_id', $actor->company_id)->where('is_active', true)->exists()) {
            $this->fail("$path.employee_id", 'account_ineligible');
        }
    }

    private function activeRole(User $actor, int $id, string $path): object
    {
        $role = DB::table('project_roles')->where('company_id', $actor->company_id)->where('id', $id)->first();
        if (! $role || ! $role->is_active) {
            $this->fail("$path.project_role_id", 'role_invalid');
        }

        return $role;
    }

    private function void(ProjectAssignment $a, User $actor, string $reason, string $correctionId): void
    {
        $a->forceFill(['status' => 'voided', 'end_cause' => 'corrected', 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => now(), 'correction_id' => $correctionId])->save();
    }

    /**
     * Correction of an ERRONEOUS record (wrong dates, role or note): the original is voided (never edited or deleted) and a corrected record replaces it, atomically.
     * A correction is not an operational ending: it needs a reason, carries a correction id on both records and is audited as such.
     *
     * @param  array<string, mixed>  $d  project_role_id?, starts_on?, ends_on?, notes?, reason (required)
     */
    public function correct(User $actor, int $projectId, int $assignmentId, array $d): ProjectAssignment
    {
        return DB::transaction(function () use ($actor, $projectId, $assignmentId, $d) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $projectId);
            $today = self::today($actor->company_id);
            $this->assertVisible($actor, $p, $today);
            if (! in_array($p->status, self::OPEN_STAFFING, true)) {
                throw self::deny(409, $p->status === null ? 'legacy_project_not_migrated' : 'staffing_closed', ['status' => (string) $p->status]);
            }
            $reason = $this->needReason($d['reason'] ?? null);
            $a = $this->lockedAssignment($actor, $p, $assignmentId);
            $this->requireLive($a, $today);
            $e = $this->lockEmployees($actor, [$a->employee_id])[$a->employee_id] ?? null;
            if (! $e) {
                $this->fail('employee_id', 'employee_invalid');
            }
            [$oldTarget] = $this->resolveScopeOfRow($a);
            $this->authorizeStaffing($actor, $p, $e, $a->role_class, $oldTarget, $today);
            $role = $this->activeRole($actor, (int) ($d['project_role_id'] ?? $a->project_role_id), 'correction');
            if ($role->functional_class !== $a->role_class) {
                $this->authorizeStaffing($actor, $p, $e, $role->functional_class, $oldTarget, $today);
            }
            $this->assertEmployeeAssignable($actor, $e, $role->functional_class, 'correction');
            $start = array_key_exists('starts_on', $d) && $d['starts_on'] ? substr((string) $d['starts_on'], 0, 10) : $a->starts_on->toDateString();
            $end = array_key_exists('ends_on', $d) ? ($d['ends_on'] ? substr((string) $d['ends_on'], 0, 10) : null) : $a->ends_on?->toDateString();
            $this->checkWindow($p, $start, $end, 'correction');
            $before = app(ProjectService::class)->asnap($a);
            $cid = (string) Str::uuid();
            $this->void($a, $actor, $reason, $cid);
            $this->checkSeats($p->company_id, $p->id, $e->id, $role->id, $role->functional_class, $a->scope_type, $a->subproject_id, $a->phase_id, $start, $end, null, 'correction');
            $n = new ProjectAssignment;
            $n->forceFill(['company_id' => $p->company_id, 'project_id' => $p->id, 'employee_id' => $e->id, 'project_role_id' => $role->id, 'role_class' => $role->functional_class, 'scope_type' => $a->scope_type,
                'subproject_id' => $a->subproject_id, 'phase_id' => $a->phase_id, 'starts_on' => $start, 'ends_on' => $end,
                'notes' => array_key_exists('notes', $d) ? ($d['notes'] === null ? null : mb_substr((string) $d['notes'], 0, 1000)) : $a->notes,
                'status' => 'active', 'source' => 'correction', 'previous_assignment_id' => $a->id, 'correction_id' => $cid, 'created_by' => $actor->id])->save();
            $this->auditOrFail('project.assignment.corrected', $n, $before, app(ProjectService::class)->asnap($n) + ['correction_id' => $cid, 'replaces_assignment_id' => $a->id], $actor, $reason);

            return $n;
        });
    }

    /** Void an assignment recorded by mistake. It stays in history labelled as corrected; it is not an operational ending. */
    public function voidAssignment(User $actor, int $projectId, int $assignmentId, ?string $reason): ProjectAssignment
    {
        return DB::transaction(function () use ($actor, $projectId, $assignmentId, $reason) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $projectId);
            $today = self::today($actor->company_id);
            $this->assertVisible($actor, $p, $today);
            if (! in_array($p->status, self::OPEN_STAFFING, true)) {
                throw self::deny(409, $p->status === null ? 'legacy_project_not_migrated' : 'staffing_closed', ['status' => (string) $p->status]);
            }
            $reason = $this->needReason($reason);
            $a = $this->lockedAssignment($actor, $p, $assignmentId);
            $this->requireLive($a, $today);
            $e = $this->lockEmployees($actor, [$a->employee_id])[$a->employee_id] ?? null;
            [$target] = $this->resolveScopeOfRow($a);
            $this->authorizeStaffing($actor, $p, $e, $a->role_class, $target, $today);
            $before = app(ProjectService::class)->asnap($a);
            $cid = (string) Str::uuid();
            $this->void($a, $actor, $reason, $cid);
            $this->auditOrFail('project.assignment.voided', $a, $before, app(ProjectService::class)->asnap($a) + ['correction_id' => $cid], $actor, $reason);

            return $a;
        });
    }

    /**
     * Operational replacement: the outgoing person's assignment ends the day BEFORE the effective date and the incoming person's starts ON it, so inclusive
     * end dates never overlap and manager seats stay consistent. Both writes happen in one transaction. Back-dating is refused (that is a correction).
     *
     * @param  array<string, mixed>  $d  employee_id, effective_on?, project_role_id?, reason?
     */
    public function replace(User $actor, int $projectId, int $assignmentId, array $d): ProjectAssignment
    {
        return DB::transaction(function () use ($actor, $projectId, $assignmentId, $d) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $projectId);
            $today = self::today($actor->company_id);
            $this->assertVisible($actor, $p, $today);
            if (! in_array($p->status, self::OPEN_STAFFING, true)) {
                throw self::deny(409, $p->status === null ? 'legacy_project_not_migrated' : 'staffing_closed', ['status' => (string) $p->status]);
            }
            $a = $this->lockedAssignment($actor, $p, $assignmentId);
            $this->requireLive($a, $today);
            $on = isset($d['effective_on']) && $d['effective_on'] !== '' ? substr((string) $d['effective_on'], 0, 10) : $today;
            if ($on < $today) {
                $this->fail('effective_on', 'replace_date_past');
            }
            if ($on <= $a->starts_on->toDateString()) {
                $this->fail('effective_on', 'replace_before_start');
            }
            if ($a->ends_on !== null && $a->ends_on->toDateString() < $on) {
                $this->fail('effective_on', 'replace_after_end');
            }
            $emps = $this->lockEmployees($actor, [$a->employee_id, (int) ($d['employee_id'] ?? 0)]);
            $old = $emps[$a->employee_id] ?? null;
            $new = $emps[(int) ($d['employee_id'] ?? 0)] ?? null;
            if (! $old || ! $new) {
                $this->fail('employee_id', 'employee_invalid');
            }
            if ($new->id === $old->id) {
                $this->fail('employee_id', 'replace_same_employee');
            }
            [$target] = $this->resolveScopeOfRow($a);
            $this->authorizeStaffing($actor, $p, $old, $a->role_class, $target, $today, true);
            $role = $this->activeRole($actor, (int) ($d['project_role_id'] ?? $a->project_role_id), 'replacement');
            $this->authorizeStaffing($actor, $p, $new, $role->functional_class, $target, $today);
            $this->assertEmployeeAssignable($actor, $new, $role->functional_class, 'replacement');
            $reason = $this->reason($d['reason'] ?? null);
            $before = app(ProjectService::class)->asnap($a);
            $lastDay = Carbon::parse($on)->subDay()->toDateString();
            $done = $lastDay < $today; // inclusive last day: the incumbent keeps the seat and its authority through that day
            $a->forceFill(['ends_on' => $lastDay, 'status' => $done ? 'ended' : 'active', 'end_cause' => 'replaced', 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => $done ? now() : null])->save();
            $end = isset($d['ends_on']) && $d['ends_on'] ? substr((string) $d['ends_on'], 0, 10) : null;
            $this->checkWindow($p, $on, $end, 'replacement');
            $this->checkSeats($p->company_id, $p->id, $new->id, $role->id, $role->functional_class, $a->scope_type, $a->subproject_id, $a->phase_id, $on, $end, null, 'replacement');
            $n = new ProjectAssignment;
            $n->forceFill(['company_id' => $p->company_id, 'project_id' => $p->id, 'employee_id' => $new->id, 'project_role_id' => $role->id, 'role_class' => $role->functional_class, 'scope_type' => $a->scope_type,
                'subproject_id' => $a->subproject_id, 'phase_id' => $a->phase_id, 'starts_on' => $on, 'ends_on' => $end, 'status' => 'active', 'source' => 'replacement', 'previous_assignment_id' => $a->id, 'created_by' => $actor->id])->save();
            $this->auditOrFail('project.assignment.replaced', $n, $before, app(ProjectService::class)->asnap($n) + ['replaces_assignment_id' => $a->id, 'effective_on' => $on], $actor, $reason);

            return $n;
        });
    }

    // ---- restoration after a project or scope reopens (shared by ProjectService and ProjectStructureService) ----

    /** Why this closed assignment cannot be restored for this actor right now (null = it can). Runs the same authorization and validation as a new assignment. */
    public function restoreProblem(User $actor, Project $p, object $old, string $today, ?array $reopening = null): ?string
    {
        if (DB::table('project_assignments')->where('company_id', $p->company_id)->where('previous_assignment_id', $old->id)->whereIn('status', ['active', 'ended'])->exists()) {
            return 'already_restored';
        }
        $e = Employee::withoutGlobalScopes()->where('company_id', $p->company_id)->whereKey($old->employee_id)->whereNull('deleted_at')->first();
        if (! ProjectAccess::employeeEligible($e)) {
            return 'employee_ineligible';
        }
        $role = DB::table('project_roles')->where('company_id', $p->company_id)->where('id', $old->project_role_id)->first();
        if (! $role || ! $role->is_active) {
            return 'role_invalid';
        }
        if (in_array($old->role_class, ProjectAccess::MANAGEMENT, true) && $e->user_id && ! User::withoutGlobalScopes()->whereKey($e->user_id)->where('company_id', $p->company_id)->where('is_active', true)->exists()) {
            return 'account_ineligible';
        }
        // The scope that is being reopened right now counts as open; every other scope must really be open.
        $open = fn (?string $st, string $kind = '', int $id = 0) => ($reopening && $reopening[0] === $kind && (int) $reopening[1] === $id) || ($st !== null && in_array($st, self::OPEN_SCOPE, true));
        if ($old->scope_type === 'subproject' && ! $open(DB::table('project_subprojects')->where('company_id', $p->company_id)->where('id', $old->subproject_id)->value('status'), 'subproject', (int) $old->subproject_id)) {
            return 'scope_closed';
        }
        if ($old->scope_type === 'phase') {
            $ph = DB::table('project_phases')->where('company_id', $p->company_id)->where('id', $old->phase_id)->first();
            if (! $ph || ! $open($ph->status, 'phase', (int) $ph->id) || ($ph->subproject_id !== null && ! $open(DB::table('project_subprojects')->where('id', $ph->subproject_id)->value('status'), 'subproject', (int) $ph->subproject_id))) {
                return 'scope_closed';
            }
        }
        [$target] = $this->resolveScopeOfRow($old);
        try {
            $this->authorizeStaffing($actor, $p, $e, $old->role_class, $target, $today);
            $this->checkWindow($p, $today, null, 'restore');
            $this->checkSeats($p->company_id, $p->id, $e->id, $role->id, $old->role_class, $old->scope_type, $old->subproject_id, $old->phase_id, $today, null, null, 'restore');
        } catch (RbacDenied $x) {
            return $x->errorCode;
        } catch (ValidationException) {
            return 'not_allowed';
        }

        return null;
    }

    /** Create the restored assignment after re-running every check under the lock. Never copies the old end date, notes or any privilege. */
    public function restoreOne(User $actor, Project $p, int $oldId, string $today, ?array $reopening = null): ProjectAssignment
    {
        $old = ProjectAssignment::query()->where('company_id', $p->company_id)->where('project_id', $p->id)->whereKey($oldId)->lockForUpdate()->first();
        if (! $old || $old->status !== 'ended') {
            throw ValidationException::withMessages(['restore_assignment_ids' => [__('projects.restore_not_possible')]]);
        }
        $this->lockEmployees($actor, [$old->employee_id]);
        if ($this->restoreProblem($actor, $p, $old, $today, $reopening) !== null) {
            throw ValidationException::withMessages(['restore_assignment_ids' => [__('projects.restore_not_possible')]]);
        }
        $new = new ProjectAssignment;
        $new->forceFill(['company_id' => $p->company_id, 'project_id' => $p->id, 'employee_id' => $old->employee_id, 'project_role_id' => $old->project_role_id, 'role_class' => $old->role_class,
            'scope_type' => $old->scope_type, 'subproject_id' => $old->subproject_id, 'phase_id' => $old->phase_id, 'starts_on' => $today, 'status' => 'active', 'source' => 'reopen',
            'previous_assignment_id' => $old->id, 'created_by' => $actor->id])->save();
        $this->auditOrFail('project.assignment.created', $new, null, app(ProjectService::class)->asnap($new) + ['cause' => 'reopen'], $actor);

        return $new;
    }

    private function resolveScopeOfRow(object $a): array
    {
        if ($a->scope_type === 'project') {
            return [['scope_type' => 'project']];
        }
        if ($a->scope_type === 'subproject') {
            return [['scope_type' => 'subproject', 'subproject_id' => $a->subproject_id]];
        }
        $sp = DB::table('project_phases')->where('id', $a->phase_id)->value('subproject_id');

        return [['scope_type' => 'phase', 'phase_id' => $a->phase_id, 'phase_subproject_id' => $sp]];
    }
}
