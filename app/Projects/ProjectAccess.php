<?php

namespace App\Projects;

use App\Models\Employee;
use App\Models\User;
use App\Rbac\PermissionResolver;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3.5 authorization and visibility for projects.
 *
 * Rules (never cached beyond one call, always read from the database so an expired or ended assignment stops working at once):
 *  - ".any" permissions are tenant-wide and come only from explicit RBAC roles.
 *  - ".managed" needs the explicit RBAC permission AND a CURRENT management assignment (main, additional, deputy, assistant or acting manager)
 *    of an eligible employee, whose direct scope covers the target. Staffing inheritance is used only to compute that cover; it grants nothing else.
 *  - ".department" needs the explicit RBAC permission AND the actor being the head (is_hod) of the target employee's CURRENT department.
 *  - An assignment alone never grants a permission. Legacy Owner/Admin account types and Platform Super Admin grant nothing here.
 */
class ProjectAccess
{
    public const MANAGEMENT = ['main_manager', 'additional_manager', 'deputy_manager', 'assistant_manager', 'acting_manager'];

    public const MEMBER_CLASSES = ['discipline_lead', 'coordinator', 'member'];

    /** Managed authority exists only while the project is draft, active or on hold. Closed, archived, removed and legacy (no status) projects grant none. */
    public const AUTHORITY_PROJECT_STATUS = ['draft', 'active', 'on_hold'];

    public const ELIGIBLE_EMPLOYMENT = ['active', 'on_leave'];

    /** Employee profile of the acting account, when it has an eligible one. */
    public static function employeeOf(User $user): ?Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $user->company_id)->where('user_id', $user->id)->whereNull('deleted_at')->first();
    }

    public static function employeeEligible(?Employee $e): bool
    {
        return $e !== null && $e->deleted_at === null && in_array($e->employment_status->value, self::ELIGIBLE_EMPLOYMENT, true);
    }

    /** Current (today) management assignments of the actor on a project, as cover descriptors. @return list<array<string, mixed>> */
    public function covers(User $user, int $projectId, string $today): array
    {
        $e = self::employeeOf($user);
        if (! self::employeeEligible($e) || ! $user->is_active) {
            return [];
        }
        $rows = DB::table('project_assignments as a')
            ->join('projects as pr', fn ($j) => $j->on('pr.id', '=', 'a.project_id')->on('pr.company_id', '=', 'a.company_id'))
            ->leftJoin('project_subprojects as sp', 'sp.id', '=', 'a.subproject_id')
            ->leftJoin('project_phases as ph', 'ph.id', '=', 'a.phase_id')
            ->leftJoin('project_subprojects as psp', 'psp.id', '=', 'ph.subproject_id')
            ->where('a.company_id', $user->company_id)->where('a.project_id', $projectId)->where('a.employee_id', $e->id)
            ->whereNull('pr.deleted_at')->whereIn('pr.status', self::AUTHORITY_PROJECT_STATUS)
            ->where('a.status', 'active')->whereIn('a.role_class', self::MANAGEMENT)
            ->where('a.starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))
            ->get(['a.scope_type', 'a.subproject_id', 'a.phase_id', 'sp.status as sp_status', 'ph.status as ph_status', 'psp.status as psp_status']);
        $open = fn (?string $st) => $st === null || ! in_array($st, ['completed', 'cancelled'], true);

        // A closed subproject or phase never leaves operational authority behind, whatever the assignment row still says.
        return $rows->filter(fn ($r) => $open($r->sp_status) && $open($r->ph_status) && $open($r->psp_status))
            ->map(fn ($r) => ['scope_type' => $r->scope_type, 'subproject_id' => $r->subproject_id, 'phase_id' => $r->phase_id])->values()->all();
    }

    /**
     * Does a set of covers include a target scope? target: [scope_type, subproject_id, phase_id, phase_subproject_id]
     *
     * @param  list<array<string, mixed>>  $covers
     * @param  array<string, mixed>  $target
     */
    public static function covered(array $covers, array $target): bool
    {
        foreach ($covers as $c) {
            if ($c['scope_type'] === 'project') {
                return true;
            }
            if ($c['scope_type'] === 'subproject' && $target['scope_type'] !== 'project'
                && ((int) $c['subproject_id'] === (int) ($target['subproject_id'] ?? 0) || (int) $c['subproject_id'] === (int) ($target['phase_subproject_id'] ?? 0)) && $c['subproject_id']) {
                return true;
            }
            if ($c['scope_type'] === 'phase' && $target['scope_type'] === 'phase' && (int) $c['phase_id'] === (int) $target['phase_id']) {
                return true;
            }
        }

        return false;
    }

    /** True when the actor holds "<base>.any", or "<base>.managed" with a covering current management assignment. */
    public function can(User $user, string $base, int $projectId, string $today, array $target = ['scope_type' => 'project']): bool
    {
        if (PermissionResolver::has($user, "$base.any")) {
            return true;
        }
        if (PermissionResolver::has($user, "$base.managed")) {
            return self::covered($this->covers($user, $projectId, $today), $target);
        }

        return false;
    }

    /**
     * The scopes of one project where the actor holds a permission base ("projects.members.manage", "projects.managers.manage", "projects.structure.manage").
     * ".any" covers everything. ".managed" covers exactly what the actor's current management assignments cover (a project-wide seat covers all;
     * a subproject seat covers that subproject and its phases; a phase seat covers that phase), never a parent or a sibling.
     *
     * @return array{project: bool, subproject_ids: list<int>, phase_ids: list<int>}
     */
    public function manageableScopes(User $user, int $projectId, string $base, string $today): array
    {
        $none = ['project' => false, 'subproject_ids' => [], 'phase_ids' => []];
        $all = fn () => ['project' => true, 'subproject_ids' => DB::table('project_subprojects')->where('company_id', $user->company_id)->where('project_id', $projectId)->whereNotIn('status', ['completed', 'cancelled'])->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'phase_ids' => DB::table('project_phases')->where('company_id', $user->company_id)->where('project_id', $projectId)->whereNotIn('status', ['completed', 'cancelled'])->pluck('id')->map(fn ($v) => (int) $v)->all()];
        if (PermissionResolver::has($user, "$base.any")) {
            return $all();
        }
        if (! PermissionResolver::has($user, "$base.managed")) {
            return $none;
        }
        $out = $none;
        foreach ($this->covers($user, $projectId, $today) as $c) {
            if ($c['scope_type'] === 'project') {
                return $all();
            }
            if ($c['scope_type'] === 'subproject') {
                $out['subproject_ids'][] = (int) $c['subproject_id'];
                $kids = DB::table('project_phases')->where('company_id', $user->company_id)->where('subproject_id', $c['subproject_id'])->whereNotIn('status', ['completed', 'cancelled'])->pluck('id')->map(fn ($v) => (int) $v)->all();
                $out['phase_ids'] = array_merge($out['phase_ids'], $kids);
            } elseif ($c['scope_type'] === 'phase') {
                $out['phase_ids'][] = (int) $c['phase_id'];
            }
        }
        $out['subproject_ids'] = array_values(array_unique($out['subproject_ids']));
        $out['phase_ids'] = array_values(array_unique($out['phase_ids']));

        return $out;
    }

    /** Current participation of the actor of ANY role class: used to decide which team members and scopes an ordinary participant may see. @return list<array<string, mixed>> */
    public function participationScopes(User $user, int $projectId, string $today): array
    {
        $e = self::employeeOf($user);
        if (! self::employeeEligible($e) || ! $user->is_active) {
            return [];
        }

        return DB::table('project_assignments as a')->leftJoin('project_phases as ph', 'ph.id', '=', 'a.phase_id')
            ->where('a.company_id', $user->company_id)->where('a.project_id', $projectId)->where('a.employee_id', $e->id)->where('a.status', 'active')
            ->where('a.starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))
            ->get(['a.scope_type', 'a.subproject_id', 'a.phase_id', 'ph.subproject_id as phase_subproject_id'])
            ->map(fn ($r) => ['scope_type' => $r->scope_type, 'subproject_id' => $r->subproject_id ? (int) $r->subproject_id : null, 'phase_id' => $r->phase_id ? (int) $r->phase_id : null, 'phase_subproject_id' => $r->phase_subproject_id ? (int) $r->phase_subproject_id : null])->all();
    }

    /**
     * Do two scopes share ground (one contains the other)? A project-wide scope relates to everything; a subproject relates to itself, its phases and the project;
     * a phase relates to itself, its subproject and the project. Sibling subprojects and sibling phases are unrelated.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function related(array $a, array $b): bool
    {
        if ($a['scope_type'] === 'project' || $b['scope_type'] === 'project') {
            return true;
        }
        $sub = fn (array $x) => $x['scope_type'] === 'subproject' ? ($x['subproject_id'] ?? null) : ($x['phase_subproject_id'] ?? null);
        if ($a['scope_type'] === 'phase' && $b['scope_type'] === 'phase') {
            return (int) $a['phase_id'] === (int) $b['phase_id'];
        }
        if ($a['scope_type'] === 'subproject' && $b['scope_type'] === 'subproject') {
            return (int) $a['subproject_id'] === (int) $b['subproject_id'];
        }

        return $sub($a) !== null && $sub($b) !== null && (int) $sub($a) === (int) $sub($b);
    }

    public function hasAnyView(User $user): bool
    {
        foreach (['projects.view.any', 'projects.view.managed', 'projects.view.department'] as $p) {
            if (PermissionResolver::has($user, $p)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the account may call project reads at all (an explicit view permission or an eligible employee profile for self-service). */
    public function hasReadCapability(User $user): bool
    {
        return $this->hasAnyView($user) || self::employeeOf($user) !== null;
    }

    /**
     * Project ids the actor may SEE, or null when every tenant project is visible. The same set drives list, summary, counts, detail, team, matrix, history.
     * Union of: tenant-wide view, managed projects, department projects, and projects the actor's own employee record currently participates in.
     *
     * @return list<int>|null
     */
    public function visibleProjectIds(User $user, string $today): ?array
    {
        if (PermissionResolver::has($user, 'projects.view.any')) {
            return null;
        }
        $ids = [];
        $e = self::employeeOf($user);
        $live = fn ($q) => $q->where('a.status', 'active')->where('a.starts_on', '<=', $today)->where(fn ($x) => $x->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today));
        if ($e) {
            $own = DB::table('project_assignments as a')->where('a.company_id', $user->company_id)->where('a.employee_id', $e->id);
            if (self::employeeEligible($e)) {
                $ids = array_merge($ids, $live(clone $own)->pluck('a.project_id')->all());
            }
            if (PermissionResolver::has($user, 'projects.view.managed') && self::employeeEligible($e)) {
                $ids = array_merge($ids, $live(clone $own)->whereIn('a.role_class', self::MANAGEMENT)->pluck('a.project_id')->all());
            }
            if (PermissionResolver::has($user, 'projects.view.department') && $e->is_hod && $e->department_id && self::employeeEligible($e)) {
                $ids = array_merge($ids, $live(DB::table('project_assignments as a')->join('employees as te', function ($j) {
                    $j->on('te.id', '=', 'a.employee_id')->on('te.company_id', '=', 'a.company_id');
                })->where('a.company_id', $user->company_id)->where('te.department_id', $e->department_id))->pluck('a.project_id')->all());
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function canSee(User $user, int $projectId, string $today): bool
    {
        $ids = $this->visibleProjectIds($user, $today);

        return $ids === null || in_array($projectId, $ids, true);
    }

    /** Own participation of any date (self-service history), independent of current eligibility. */
    public function hasOwnParticipation(User $user, int $projectId): bool
    {
        $e = self::employeeOf($user);

        return $e !== null && DB::table('project_assignments')->where('company_id', $user->company_id)->where('project_id', $projectId)->where('employee_id', $e->id)->whereIn('status', ['active', 'ended'])->exists();
    }

    /** Department-scoped staffing: actor heads the target's CURRENT department and the project already has a current participant from it. */
    public function departmentCan(User $user, int $projectId, int $targetEmployeeId, string $today): bool
    {
        if (! PermissionResolver::has($user, 'projects.members.manage.department')) {
            return false;
        }
        $e = self::employeeOf($user);
        if (! self::employeeEligible($e) || ! $e->is_hod || ! $e->department_id) {
            return false;
        }
        $target = Employee::withoutGlobalScopes()->where('company_id', $user->company_id)->whereKey($targetEmployeeId)->first();
        if (! $target || (int) $target->department_id !== (int) $e->department_id) {
            return false;
        }

        return DB::table('project_assignments as a')->join('employees as te', function ($j) {
            $j->on('te.id', '=', 'a.employee_id')->on('te.company_id', '=', 'a.company_id');
        })->where('a.company_id', $user->company_id)->where('a.project_id', $projectId)->where('te.department_id', $e->department_id)
            ->where('a.status', 'active')->where('a.starts_on', '<=', $today)->where(fn ($x) => $x->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))->exists();
    }
}
