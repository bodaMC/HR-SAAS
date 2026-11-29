<?php

namespace App\Projects;

use App\Models\Employee;
use App\Models\User;
use App\Rbac\PermissionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read side. Every query is filtered by the SAME visibility set (ProjectAccess::visibleProjectIds) so list, counts, detail, team, matrix and history cannot disagree.
 * Privacy: no employee numbers, contact details or notes appear in any read; employees appear only as id, display name, department and title, and only
 * to someone who can see that project's team. Assignment notes are never returned. Project notes are returned only to people who can edit the project.
 */
class ProjectReadModel
{
    public function __construct(private ProjectAccess $access) {}

    private function today(User $u): string
    {
        return ProjectBase::today($u->company_id);
    }

    public function project(User $u, int $id): ?object
    {
        return DB::table('projects')->where('company_id', $u->company_id)->where('id', $id)->whereNull('deleted_at')->first();
    }

    /** Returns the project row if the actor can see it, else null. */
    public function visible(User $u, int $id): ?object
    {
        $p = $this->project($u, $id);

        return $p && $this->access->canSee($u, $id, $this->today($u)) ? $p : null;
    }

    private function brief(object $p): array
    {
        return ['id' => $p->id, 'uuid' => $p->uuid, 'code' => $p->code, 'name' => $p->name, 'name_ar' => $p->name_ar, 'client' => $p->client, 'project_type' => $p->project_type, 'location' => $p->location,
            'start_date' => $p->start_date, 'end_date' => $p->expected_end_date, 'actual_end_date' => $p->actual_end_date, 'status' => $p->status, 'legacy' => $p->status === null, 'is_active' => (bool) $p->is_active];
    }

    public function list(User $u, array $f): array
    {
        $today = $this->today($u);
        $ids = $this->access->visibleProjectIds($u, $today);
        $q = DB::table('projects')->where('company_id', $u->company_id)->whereNull('deleted_at');
        if ($ids !== null) {
            $q->whereIn('id', $ids ?: [0]);
        }
        $summary = (clone $q)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->all();
        $counts = ['total' => array_sum($summary), 'legacy' => (int) ($summary[''] ?? 0)];
        foreach (['draft', 'active', 'on_hold', 'completed', 'cancelled', 'archived'] as $s) {
            $counts[$s] = (int) ($summary[$s] ?? 0);
        }
        $counts['legacy'] = (int) (clone $q)->whereNull('status')->count();
        if (! empty($f['status'])) {
            $f['status'] === 'legacy' ? $q->whereNull('status') : $q->where('status', $f['status']);
        } elseif (array_key_exists('active_only', $f) ? filter_var($f['active_only'], FILTER_VALIDATE_BOOLEAN) : false) {
            $q->where('is_active', true);
        }
        if (! empty($f['q'])) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower(trim((string) $f['q']))).'%';
            $q->where(fn ($x) => $x->whereRaw('lower(name) like ?', [$term])->orWhereRaw('lower(code) like ?', [$term])->orWhereRaw('lower(coalesce(name_ar, \'\')) like ?', [$term])->orWhereRaw('lower(coalesce(client, \'\')) like ?', [$term]));
        }
        $per = max(1, min(100, (int) ($f['per_page'] ?? 25)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $total = (clone $q)->count();
        $rows = $q->orderBy('code')->forPage($page, $per)->get();
        $mains = DB::table('project_assignments as a')->join('employees as e', fn ($j) => $j->on('e.id', '=', 'a.employee_id')->on('e.company_id', '=', 'a.company_id'))
            ->where('a.company_id', $u->company_id)->whereIn('a.project_id', $rows->pluck('id'))->where('a.role_class', 'main_manager')->where('a.status', 'active')
            ->where('a.starts_on', '<=', $today)->where(fn ($x) => $x->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))->get(['a.project_id', 'e.id', 'e.first_name', 'e.last_name'])->keyBy('project_id');

        $teamCounts = $this->teamCounts($u->company_id, $rows->pluck('id')->all(), $today);
        foreach ($rows as $row) {
            $teamCounts[$row->id] = $this->visibleTeamCount($u, $row, $teamCounts[$row->id] ?? 0);
        }

        return ['data' => $rows->map(fn ($p) => $this->brief($p) + ['team_count' => $teamCounts[$p->id] ?? 0, 'main_manager' => isset($mains[$p->id]) ? ['id' => $mains[$p->id]->id, 'name' => trim($mains[$p->id]->first_name.' '.$mains[$p->id]->last_name)] : null, 'manager_vacant' => ! isset($mains[$p->id]) && $p->status !== null])->all(),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'counts' => $counts]];
    }

    /** Unique people with a current assignment per project. A count only: no names, no roles. @param list<int> $ids @return array<int, int> */
    private function teamCounts(int $company, array $ids, string $today): array
    {
        if (! $ids) {
            return [];
        }

        return DB::table('project_assignments')->where('company_id', $company)->whereIn('project_id', $ids)->where('status', 'active')->where('starts_on', '<=', $today)
            ->where(fn ($x) => $x->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->selectRaw('project_id, count(distinct employee_id) as c')->groupBy('project_id')->pluck('c', 'project_id')->map(fn ($v) => (int) $v)->all();
    }

    /** The unique-people count the viewer is entitled to: everyone for full viewers, otherwise only the people in the rows that viewer can actually see. */
    private function visibleTeamCount(User $u, object $p, int $full): int
    {
        $scope = $this->teamScope($u, $p);
        if ($scope['mode'] === 'all') {
            return $full;
        }
        if ($scope['mode'] === 'none') {
            return 0;
        }
        $rows = $this->team($u, (int) $p->id, ['show' => 'current'])['data'] ?? [];

        return count(array_unique(array_map(fn ($r) => $r['employee']['id'], $rows)));
    }

    /** Department-authorized staffing may target any open scope of a project the department already works in; the employee restriction is enforced separately. @return array{project: bool, subproject_ids: list<int>, phase_ids: list<int>} */
    private function openScopeChoices(User $u, object $p): array
    {
        // Only open scopes the viewer may see are offered; a hidden sibling branch is never enumerated.
        $vis = $this->visibleScopes($u, $p);
        $ids = fn (string $table, string $key) => DB::table($table)->where('company_id', $u->company_id)->where('project_id', $p->id)->whereNotIn('status', ['completed', 'cancelled'])->pluck('id')
            ->map(fn ($v) => (int) $v)->filter(fn ($v) => $vis === null || in_array($v, $vis[$key], true))->values()->all();

        return ['project' => true, 'subproject_ids' => $ids('project_subprojects', 'subproject_ids'), 'phase_ids' => $ids('project_phases', 'phase_ids')];
    }

    /** What the actor may do on this project; the UI shows only these controls. */
    public function abilities(User $u, object $p): array
    {
        $today = $this->today($u);
        $a = fn (string $b) => $this->access->can($u, $b, $p->id, $today);
        $open = in_array($p->status, ['draft', 'active'], true);
        $closed = in_array($p->status, ['completed', 'cancelled', 'archived'], true);
        $sc = fn (string $b) => $this->access->manageableScopes($u, $p->id, $b, $today);
        $any = fn (array $x) => $x['project'] || $x['subproject_ids'] || $x['phase_ids'];
        $members = $sc('projects.members.manage');
        $managers = $sc('projects.managers.manage');
        $structure = $sc('projects.structure.manage');
        // Department-scoped staffing: the actor heads a department that already has a current participant on this project.
        $dept = false;
        $e = ProjectAccess::employeeOf($u);
        if ($open && $e && $e->is_hod && $e->department_id && PermissionResolver::has($u, 'projects.members.manage.department') && ProjectAccess::employeeEligible($e)) {
            $dept = DB::table('project_assignments as a')->join('employees as te', fn ($j) => $j->on('te.id', '=', 'a.employee_id')->on('te.company_id', '=', 'a.company_id'))
                ->where('a.company_id', $u->company_id)->where('a.project_id', $p->id)->where('te.department_id', $e->department_id)->where('a.status', 'active')
                ->where('a.starts_on', '<=', $today)->where(fn ($x) => $x->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))->exists();
        }
        $mm = $open && $any($members);
        $mg = $open && $any($managers);

        return [
            'edit' => $p->status !== null && ! $closed && $a('projects.edit'),
            'change_status' => $p->status !== null && $a('projects.status'),
            'archive' => $p->status !== null && PermissionResolver::has($u, 'projects.archive'),
            'delete' => PermissionResolver::has($u, 'projects.delete') && $p->status === 'draft',
            'manage_managers' => $mg,
            'manage_members' => $mm || $dept,
            'manage_structure' => $p->status !== null && ! $closed && $any($structure),
            'view_history' => $this->canHistory($u, $p),
            'view_team' => $this->teamScope($u, $p)['mode'] !== 'none',
            'scopes' => ['members' => $open ? ($dept && ! $mm ? $this->openScopeChoices($u, $p) : $members) : ['project' => false, 'subproject_ids' => [], 'phase_ids' => []], 'managers' => $open ? $managers : ['project' => false, 'subproject_ids' => [], 'phase_ids' => []],
                'structure' => $closed ? ['project' => false, 'subproject_ids' => [], 'phase_ids' => []] : $structure,
                'department_only' => $dept && ! $mm, 'managers_root' => $mg && PermissionResolver::has($u, 'projects.managers.manage.any')],
        ];
    }

    private function canHistory(User $u, object $p): bool
    {
        return $this->historyScope($u, $p) !== null;
    }

    /** null = no history; ['mode' => 'all'] = whole project; ['mode' => 'covers', 'covers' => [...]] = only the scopes the actor manages (never a parent or sibling). */
    private function historyScope(User $u, object $p): ?array
    {
        if (PermissionResolver::has($u, 'projects.history.view.any')) {
            return ['mode' => 'all'];
        }
        if (PermissionResolver::has($u, 'projects.history.view.managed')) {
            $covers = $this->access->covers($u, $p->id, $this->today($u));
            if (ProjectAccess::covered($covers, ['scope_type' => 'project'])) {
                return ['mode' => 'all'];
            }
            if ($covers) {
                return ['mode' => 'covers', 'covers' => $covers];
            }
        }

        return null;
    }

    /** @return array{mode: string, department_id?: int, employee_id?: int} */
    private function teamScope(User $u, object $p): array
    {
        $today = $this->today($u);
        if (PermissionResolver::has($u, 'projects.view.any')) {
            return ['mode' => 'all'];
        }
        $e = ProjectAccess::employeeOf($u);
        if (PermissionResolver::has($u, 'projects.view.managed') && ProjectAccess::covered($this->access->covers($u, $p->id, $today), ['scope_type' => 'project'])) {
            return ['mode' => 'all'];
        }
        if ($e && PermissionResolver::has($u, 'projects.view.department') && $e->is_hod && $e->department_id && ProjectAccess::employeeEligible($e)) {
            return ['mode' => 'department', 'department_id' => (int) $e->department_id, 'employee_id' => $e->id, 'scopes' => $this->departmentScopes($u->company_id, $p->id, (int) $e->department_id, $today)];
        }
        // Approved default: people see the team inside their own participation scope (privacy-safe fields only).
        $mine = $e ? $this->access->participationScopes($u, $p->id, $today) : [];
        if ($e && $mine) {
            return ['mode' => 'participant', 'employee_id' => $e->id, 'scopes' => $mine];
        }
        if ($e && $this->access->hasOwnParticipation($u, $p->id)) {
            return ['mode' => 'self', 'employee_id' => $e->id];
        }

        return ['mode' => 'none'];
    }

    /** Scopes where the department's people currently work. A department head sees these branches only, never unrelated siblings. @return list<array<string, mixed>> */
    private function departmentScopes(int $company, int $project, int $departmentId, string $today): array
    {
        return DB::table('project_assignments as a')->join('employees as te', fn ($j) => $j->on('te.id', '=', 'a.employee_id')->on('te.company_id', '=', 'a.company_id'))
            ->leftJoin('project_phases as ph', 'ph.id', '=', 'a.phase_id')
            ->where('a.company_id', $company)->where('a.project_id', $project)->where('te.department_id', $departmentId)->where('a.status', 'active')
            ->where('a.starts_on', '<=', $today)->where(fn ($x) => $x->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))
            ->get(['a.scope_type', 'a.subproject_id', 'a.phase_id', 'ph.subproject_id as phase_subproject_id'])
            ->map(fn ($r) => ['scope_type' => $r->scope_type, 'subproject_id' => $r->subproject_id ? (int) $r->subproject_id : null, 'phase_id' => $r->phase_id ? (int) $r->phase_id : null, 'phase_subproject_id' => $r->phase_subproject_id ? (int) $r->phase_subproject_id : null])->all();
    }

    /**
     * ONE rule for whether a viewer may see an assignment row (team, management, matrix cells, counts). mode 'all' sees everything the query returned.
     * Everyone else sees: their own rows (any state), department mode adds the department's own people, and CURRENT rows that sit inside the viewer's scopes
     * (project-wide management is always inside). Future, ended, cancelled and corrected rows of other people are never shown to them.
     *
     * @param  array<string, mixed>  $scope  teamScope() result
     * @param  array<string, mixed>  $r  rowOut() result
     */
    private function rowVisible(array $scope, array $r): bool
    {
        if ($scope['mode'] === 'all') {
            return true;
        }
        if ($scope['mode'] === 'none') {
            return false;
        }
        if ((int) $r['employee']['id'] === (int) ($scope['employee_id'] ?? 0)) {
            return true;
        }
        if ($scope['mode'] === 'department' && (int) ($r['employee']['department_id'] ?? 0) === (int) $scope['department_id']) {
            return true;
        }
        if ($r['state'] !== 'current') {
            return false;
        }
        if ($r['scope_type'] === 'project' && in_array($r['role']['class'], ProjectAccess::MANAGEMENT, true)) {
            return true;
        }
        foreach ($scope['scopes'] ?? [] as $mine) {
            if (ProjectAccess::related($mine, $this->rowTarget($r))) {
                return true;
            }
        }

        return false;
    }

    public function detail(User $u, int $id): ?array
    {
        $p = $this->visible($u, $id);
        if (! $p) {
            return null;
        }
        $ab = $this->abilities($u, $p);
        $d = $this->brief($p) + ['description' => $p->description, 'created_at' => $p->created_at, 'updated_at' => $p->updated_at, 'abilities' => $ab];
        if ($ab['edit']) {
            $d['notes'] = $p->notes;
        }
        $d['management'] = $this->management($u, $id, $p);
        $d['team_count'] = $this->visibleTeamCount($u, $p, $this->teamCounts($u->company_id, [$id], $this->today($u))[$id] ?? 0);
        $vis = $this->visibleScopes($u, $p);
        $subCount = DB::table('project_subprojects')->where('company_id', $u->company_id)->where('project_id', $id)->count();
        $phCount = DB::table('project_phases')->where('company_id', $u->company_id)->where('project_id', $id)->count();
        $d['counts'] = $vis === null ? ['subprojects' => $subCount, 'phases' => $phCount] : ['subprojects' => count($vis['subproject_ids']), 'phases' => count($vis['phase_ids'])];

        return $d;
    }

    /** current, scheduled, ended (including natural expiry), cancelled or corrected. One definition for every screen. */
    public static function stateOf(object $r, string $today): string
    {
        return match ($r->status) {
            'cancelled' => 'cancelled',
            'voided' => 'corrected',
            'ended' => 'ended',
            default => $r->starts_on > $today ? 'scheduled' : (($r->ends_on !== null && $r->ends_on < $today) ? 'ended' : 'current'),
        };
    }

    private function rowOut(object $r, string $today): array
    {
        $state = self::stateOf($r, $today);
        $scope = ['type' => $r->scope_type, 'id' => $r->scope_type === 'subproject' ? $r->subproject_id : ($r->scope_type === 'phase' ? $r->phase_id : null),
            'name' => $r->scope_type === 'subproject' ? $r->sp_name : ($r->scope_type === 'phase' ? $r->ph_name : null), 'name_ar' => $r->scope_type === 'subproject' ? $r->sp_name_ar : ($r->scope_type === 'phase' ? $r->ph_name_ar : null),
            'parent_name' => $r->scope_type === 'phase' ? $r->psp_name : null, 'parent_name_ar' => $r->scope_type === 'phase' ? $r->psp_name_ar : null];

        return ['id' => $r->id, 'employee' => ['id' => $r->e_id, 'department_id' => $r->department_id, 'name' => trim($r->first_name.' '.$r->last_name), 'department' => $r->department_name ?? null, 'job_title' => $r->job_title_name ?? null],
            'role' => ['id' => $r->project_role_id, 'name' => $r->role_name, 'name_ar' => $r->role_name_ar, 'class' => $r->role_class], 'scope_type' => $r->scope_type, 'subproject_id' => $r->subproject_id, 'phase_id' => $r->phase_id,
            'phase_subproject_id' => $r->ph_subproject_id ?? null, 'scope' => $scope,
            'starts_on' => $r->starts_on, 'ends_on' => $r->ends_on, 'status' => $r->status, 'state' => $state, 'end_cause' => $r->end_cause ?? ($state === 'ended' && $r->status === 'active' ? 'expired' : null),
            'is_current' => $state === 'current', 'is_scheduled' => $state === 'scheduled'];
    }

    private function assignmentQuery(int $company, int $project)
    {
        return DB::table('project_assignments as a')
            ->join('employees as e', fn ($j) => $j->on('e.id', '=', 'a.employee_id')->on('e.company_id', '=', 'a.company_id'))
            ->join('project_roles as r', fn ($j) => $j->on('r.id', '=', 'a.project_role_id')->on('r.company_id', '=', 'a.company_id'))
            ->leftJoin('departments as d', 'd.id', '=', 'e.department_id')->leftJoin('job_titles as jt', 'jt.id', '=', 'e.job_title_id')
            ->leftJoin('project_subprojects as sp', 'sp.id', '=', 'a.subproject_id')->leftJoin('project_phases as ph', 'ph.id', '=', 'a.phase_id')->leftJoin('project_subprojects as psp', 'psp.id', '=', 'ph.subproject_id')
            ->where('a.company_id', $company)->where('a.project_id', $project)
            ->select(['a.*', 'e.id as e_id', 'e.first_name', 'e.last_name', 'e.department_id', 'd.name as department_name', 'jt.name as job_title_name', 'r.name as role_name', 'r.name_ar as role_name_ar',
                'sp.name as sp_name', 'sp.name_ar as sp_name_ar', 'ph.name as ph_name', 'ph.name_ar as ph_name_ar', 'ph.subproject_id as ph_subproject_id', 'psp.name as psp_name', 'psp.name_ar as psp_name_ar']);
    }

    public function management(User $u, int $id, ?object $p = null): array
    {
        $p ??= $this->project($u, $id);
        $today = $this->today($u);
        $rows = $this->assignmentQuery($u->company_id, $id)->whereIn('a.role_class', ProjectAccess::MANAGEMENT)->where('a.status', 'active')
            ->where(fn ($x) => $x->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))->orderBy('a.role_class')->orderBy('a.id')->get();
        $scope = $this->teamScope($u, $p);
        $out = $rows->map(fn ($r) => $this->rowOut($r, $today))->filter(fn ($r) => $this->rowVisible($scope, $r))->values()->all();
        $main = collect($out)->first(fn ($r) => $r['role']['class'] === 'main_manager' && $r['is_current']);

        $main = $main ? $this->stripInternal($main) : null;
        $out = array_map(fn ($r) => $this->stripInternal($r), $out);

        return ['main_manager' => $main, 'vacant' => $main === null && $p?->status !== null, 'assignments' => $out];
    }

    /** The department id is used only to decide visibility; it is not part of the privacy-safe employee shape. @param array<string, mixed> $r @return array<string, mixed> */
    private function stripInternal(array $r): array
    {
        unset($r['employee']['department_id']);

        return $r;
    }

    /** Scope descriptor of an output row, for relation checks. @param array<string, mixed> $r */
    private function rowTarget(array $r): array
    {
        return ['scope_type' => $r['scope_type'], 'subproject_id' => $r['subproject_id'], 'phase_id' => $r['phase_id'], 'phase_subproject_id' => $r['phase_subproject_id'] ?? null];
    }

    private function scopeClosed(int $company, ?int $sub, ?int $ph): bool
    {
        $closed = fn (?string $st) => in_array($st, ['completed', 'cancelled'], true);
        if ($ph !== null) {
            $row = DB::table('project_phases')->where('company_id', $company)->where('id', $ph)->first(['status', 'subproject_id']);

            return $row && ($closed($row->status) || ($row->subproject_id !== null && $closed(DB::table('project_subprojects')->where('id', $row->subproject_id)->value('status'))));
        }

        return $sub !== null && $closed(DB::table('project_subprojects')->where('company_id', $company)->where('id', $sub)->value('status'));
    }

    public function team(User $u, int $id, array $f): ?array
    {
        $p = $this->visible($u, $id);
        if (! $p) {
            return null;
        }
        $today = $this->today($u);
        $scope = $this->teamScope($u, $p);
        $q = $this->assignmentQuery($u->company_id, $id)->orderBy('a.scope_type')->orderBy('e.first_name')->orderBy('a.id');
        $show = $f['show'] ?? 'current';
        $live = fn ($x) => $x->where('a.status', 'active')->where('a.starts_on', '<=', $today)->where(fn ($y) => $y->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today));
        if ($show === 'current') {
            $live($q);
        } elseif ($show === 'scheduled') {
            $q->where('a.status', 'active')->where('a.starts_on', '>', $today);
        } elseif ($show !== 'all') {
            $q->where('a.status', 'active');
        }
        if ($scope['mode'] === 'none') {
            return ['data' => [], 'meta' => ['scope' => 'none']];
        }
        if (! empty($f['role_class'])) {
            $q->where('a.role_class', $f['role_class']);
        }
        if (! empty($f['department_id'])) {
            $q->where('e.department_id', (int) $f['department_id']);
        }
        if (! empty($f['q'])) {
            $t = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower(trim((string) $f['q']))).'%';
            $q->where(fn ($x) => $x->whereRaw("lower(e.first_name || ' ' || e.last_name) like ?", [$t]));
        }
        $rows = $q->get()->map(fn ($r) => $this->rowOut($r, $today));
        $rows = $rows->filter(fn ($r) => $this->rowVisible($scope, $r))->values();
        // Derived inheritance: a project-wide row covers every subproject and phase. It is flagged, never stored twice.
        $sp = isset($f['subproject_id']) && $f['subproject_id'] !== '' ? (int) $f['subproject_id'] : null;
        $ph = isset($f['phase_id']) && $f['phase_id'] !== '' ? (int) $f['phase_id'] : null;
        if ($sp !== null || $ph !== null) {
            $this->assertScopeFilter($u, $p, $scope, $sp, $ph);
            $parentSub = $ph !== null ? DB::table('project_phases')->where('company_id', $u->company_id)->where('id', $ph)->value('subproject_id') : null;
            $closed = $this->scopeClosed($u->company_id, $sp, $ph);
            $rows = $rows->map(function ($r) use ($sp, $ph, $parentSub, $closed) {
                $direct = ($ph !== null && $r['scope_type'] === 'phase' && (int) $r['phase_id'] === $ph) || ($sp !== null && $r['scope_type'] === 'subproject' && (int) $r['subproject_id'] === $sp);
                // A closed scope is not "staffed" by its parents: only its own (ended) records remain, and only when history is requested.
                $inh = ! $closed && ($r['scope_type'] === 'project' || ($ph !== null && $r['scope_type'] === 'subproject' && (int) $r['subproject_id'] === (int) $parentSub));

                return $direct ? $r + ['inherited' => false] : ($inh ? $r + ['inherited' => true, 'inherited_from' => $r['scope_type']] : null);
            })->filter()->values();
        } else {
            $rows = $rows->map(fn ($r) => $r + ['inherited' => false]);
        }

        return ['data' => $rows->map(fn ($r) => $this->stripInternal($r))->values()->all(), 'meta' => ['scope' => $scope['mode'], 'today' => $today]];
    }

    /** A scope filter must name a subproject or phase OF THIS project that the viewer may see. Anything else answers the same way, so nothing is revealed. */
    private function assertScopeFilter(User $u, object $p, array $scope, ?int $sp, ?int $ph): void
    {
        $ok = true;
        if ($sp !== null) {
            $ok = $ok && DB::table('project_subprojects')->where('company_id', $u->company_id)->where('project_id', $p->id)->where('id', $sp)->exists();
        }
        if ($ph !== null) {
            $phase = DB::table('project_phases')->where('company_id', $u->company_id)->where('project_id', $p->id)->where('id', $ph)->first(['id', 'subproject_id']);
            $ok = $ok && $phase !== null && ($sp === null || (int) $phase->subproject_id === $sp);
        }
        if ($ok) {
            $vis = $this->visibleScopes($u, $p);
            if ($vis !== null) {
                $ok = ($sp === null || in_array($sp, $vis['subproject_ids'], true)) && ($ph === null || in_array($ph, $vis['phase_ids'], true));
            }
        }
        if (! $ok) {
            throw ValidationException::withMessages(['scope' => [__('projects.scope_filter_invalid')]]);
        }
    }

    /** null = the viewer sees every scope; otherwise the subproject and phase ids related to the viewer's own participation. */
    private function visibleScopes(User $u, object $p): ?array
    {
        $scope = $this->teamScope($u, $p);
        if ($scope['mode'] === 'all') {
            return null;
        }
        $mine = $scope['scopes'] ?? [];
        $subs = DB::table('project_subprojects')->where('company_id', $u->company_id)->where('project_id', $p->id)->get(['id'])->filter(fn ($x) => collect($mine)->contains(fn ($m) => ProjectAccess::related($m, ['scope_type' => 'subproject', 'subproject_id' => (int) $x->id])))->pluck('id')->map(fn ($v) => (int) $v)->all();
        $phs = DB::table('project_phases')->where('company_id', $u->company_id)->where('project_id', $p->id)->get(['id', 'subproject_id'])->filter(fn ($x) => collect($mine)->contains(fn ($m) => ProjectAccess::related($m, ['scope_type' => 'phase', 'phase_id' => (int) $x->id, 'phase_subproject_id' => $x->subproject_id ? (int) $x->subproject_id : null])))->pluck('id')->map(fn ($v) => (int) $v)->all();

        return ['subproject_ids' => $subs, 'phase_ids' => $phs];
    }

    /** Phase matrix: who is effectively on each open subproject and phase today, direct or inherited. Closed scopes show no staffing. */
    public function matrix(User $u, int $id): ?array
    {
        $p = $this->visible($u, $id);
        if (! $p) {
            return null;
        }
        $team = $this->team($u, $id, ['show' => 'current'])['data'];
        $vis = $this->visibleScopes($u, $p);
        $subs = DB::table('project_subprojects')->where('company_id', $u->company_id)->where('project_id', $id)->orderBy('code')->get(['id', 'code', 'name', 'name_ar', 'status']);
        $phases = DB::table('project_phases')->where('company_id', $u->company_id)->where('project_id', $id)->orderBy('sequence')->orderBy('id')->get(['id', 'subproject_id', 'code', 'name', 'name_ar', 'status', 'sequence']);
        if ($vis !== null) {
            $subs = $subs->filter(fn ($x) => in_array((int) $x->id, $vis['subproject_ids'], true))->values();
            $phases = $phases->filter(fn ($x) => in_array((int) $x->id, $vis['phase_ids'], true))->values();
        }
        $closedSub = $subs->filter(fn ($x) => in_array($x->status, ['completed', 'cancelled'], true))->pluck('id')->map(fn ($v) => (int) $v)->all();
        $cells = [];
        foreach ($phases as $ph) {
            if (in_array($ph->status, ['completed', 'cancelled'], true) || ($ph->subproject_id !== null && in_array((int) $ph->subproject_id, $closedSub, true))) {
                continue;
            }
            foreach ($team as $r) {
                $direct = $r['scope_type'] === 'phase' && (int) $r['phase_id'] === (int) $ph->id;
                $inh = $r['scope_type'] === 'project' || ($r['scope_type'] === 'subproject' && $ph->subproject_id !== null && (int) $r['subproject_id'] === (int) $ph->subproject_id);
                if ($direct || $inh) {
                    $cells[] = ['phase_id' => $ph->id, 'employee_id' => $r['employee']['id'], 'role_class' => $r['role']['class'], 'direct' => $direct, 'inherited' => ! $direct];
                }
            }
        }
        $employees = collect($team)->pluck('employee')->unique('id')->values()->all();

        return ['subprojects' => $subs->all(), 'phases' => $phases->all(), 'members' => $employees, 'cells' => $cells];
    }

    public function structure(User $u, int $id): ?array
    {
        $p = $this->visible($u, $id);
        if (! $p) {
            return null;
        }
        $vis = $this->visibleScopes($u, $p);
        $subs = DB::table('project_subprojects')->where('company_id', $u->company_id)->where('project_id', $id)->orderBy('code')->get(['id', 'code', 'name', 'name_ar', 'status']);
        $phases = DB::table('project_phases')->where('company_id', $u->company_id)->where('project_id', $id)->orderBy('sequence')->orderBy('id')->get(['id', 'subproject_id', 'code', 'name', 'name_ar', 'status', 'sequence', 'planned_start', 'planned_end', 'actual_start', 'actual_end']);
        if ($vis !== null) {
            // A participant sees only the subprojects and phases inside their own participation scope, never unrelated siblings.
            $subs = $subs->filter(fn ($x) => in_array((int) $x->id, $vis['subproject_ids'], true))->values();
            $phases = $phases->filter(fn ($x) => in_array((int) $x->id, $vis['phase_ids'], true))->values();
        }
        $today = $this->today($u);
        $ab = $this->abilities($u, $p);

        // Applying a template is a structure action, so its managers get the active template names without needing the configuration permission.
        $tpl = $ab['manage_structure'] ? DB::table('project_phase_templates')->where('company_id', $u->company_id)->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'name_ar'])->all() : [];

        return ['subprojects' => $subs->all(), 'phases' => $phases->all(), 'manageable' => $ab['scopes']['structure'], 'staffable' => $ab['scopes']['members'], 'today' => $today, 'templates' => $tpl];
    }

    public function history(User $u, int $id): ?array
    {
        $p = $this->visible($u, $id);
        if (! $p) {
            return null;
        }
        $h = $this->historyScope($u, $p);
        if ($h === null) {
            return ['forbidden' => true];
        }
        $inside = fn (array $target) => $h['mode'] === 'all' || ProjectAccess::covered($h['covers'], $target);
        $tr = DB::table('project_transitions')->where('company_id', $u->company_id)->where('project_id', $id)->orderByDesc('id')
            ->get(['id', 'action', 'scope_type', 'scope_id', 'from_status', 'to_status', 'effective_on', 'cycle', 'reason', 'summary', 'created_at'])
            ->filter(function ($r) use ($inside, $u) {
                if ($r->scope_type === null) {
                    return $inside(['scope_type' => 'project']);
                }
                if ($r->scope_type === 'subproject') {
                    return $inside(['scope_type' => 'subproject', 'subproject_id' => (int) $r->scope_id]);
                }
                $sub = DB::table('project_phases')->where('company_id', $u->company_id)->where('id', $r->scope_id)->value('subproject_id');

                return $inside(['scope_type' => 'phase', 'phase_id' => (int) $r->scope_id, 'phase_subproject_id' => $sub ? (int) $sub : null]);
            })->map(function ($r) use ($u) {
                $name = null;
                if ($r->scope_type === 'subproject') {
                    $name = DB::table('project_subprojects')->where('company_id', $u->company_id)->where('id', $r->scope_id)->first(['name', 'name_ar']);
                } elseif ($r->scope_type === 'phase') {
                    $name = DB::table('project_phases')->where('company_id', $u->company_id)->where('id', $r->scope_id)->first(['name', 'name_ar']);
                }

                return (array) $r + ['kind' => 'transition', 'scope_name' => $name->name ?? null, 'scope_name_ar' => $name->name_ar ?? null];
            })->values()->all();
        $today = $this->today($u);
        $as = $this->assignmentQuery($u->company_id, $id)->orderByDesc('a.id')->limit(500)->get()->map(fn ($r) => $this->rowOut($r, $today) + ['kind' => 'assignment', 'source' => $r->source, 'end_reason' => $r->end_reason, 'created_at' => $r->created_at, 'previous_assignment_id' => $r->previous_assignment_id])
            ->filter(fn ($r) => $inside($this->rowTarget($r)))->values()->all();

        return ['transitions' => $tr, 'assignments' => $as];
    }

    /**
     * Narrow lookup for the staffing forms: needs a search term (2+ characters) or a department or job-title filter, never lists the whole company.
     * A department-only staffer is always limited to their own department, whatever filter they send.
     */
    public function eligibleEmployees(User $u, int $id, array $f): ?array
    {
        $p = $this->visible($u, $id);
        $ab = $p ? $this->abilities($u, $p) : null;
        if (! $p || ! ($ab['manage_members'] || $ab['manage_managers'])) {
            return null;
        }
        $q = trim((string) ($f['q'] ?? ''));
        $dep = isset($f['department_id']) && $f['department_id'] !== '' ? (int) $f['department_id'] : null;
        $jt = isset($f['job_title_id']) && $f['job_title_id'] !== '' ? (int) $f['job_title_id'] : null;
        $me = ProjectAccess::employeeOf($u);
        $deptOnly = $ab['scopes']['department_only'] && ! $ab['manage_managers'];
        if ($deptOnly) {
            $dep = $me?->department_id ? (int) $me->department_id : -1;
        }
        // Filter choices come from the people the actor may actually staff, so no separate directory permission is needed and nothing outside the actor's reach is listed.
        $pool = DB::table('employees as e')->where('e.company_id', $u->company_id)->whereNull('e.deleted_at')->whereIn('e.employment_status', ProjectAccess::ELIGIBLE_EMPLOYMENT);
        if ($deptOnly) {
            $pool->where('e.department_id', $dep);
        }
        $filters = [
            'departments' => (clone $pool)->join('departments as d', 'd.id', '=', 'e.department_id')->distinct()->orderBy('d.name')->limit(200)->get(['d.id', 'd.name'])->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->all(),
            'roles' => DB::table('project_roles')->where('company_id', $u->company_id)->where('is_active', true)->orderBy('id')->get(['id', 'code', 'name', 'name_ar', 'functional_class'])->map(fn ($r) => (array) $r)->all(),
            'job_titles' => (clone $pool)->join('job_titles as j', 'j.id', '=', 'e.job_title_id')->distinct()->orderBy('j.name')->limit(200)->get(['j.id', 'j.name'])->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->all(),
        ];
        if (mb_strlen($q) < 2 && $dep === null && $jt === null) {
            return ['data' => [], 'meta' => ['more' => false, 'filters' => $filters]];
        }
        $query = DB::table('employees as e')->leftJoin('departments as d', 'd.id', '=', 'e.department_id')->leftJoin('job_titles as jt', 'jt.id', '=', 'e.job_title_id')
            ->where('e.company_id', $u->company_id)->whereNull('e.deleted_at')->whereIn('e.employment_status', ProjectAccess::ELIGIBLE_EMPLOYMENT);
        if (mb_strlen($q) >= 2) {
            $t = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower($q)).'%';
            $query->whereRaw("lower(e.first_name || ' ' || e.last_name) like ?", [$t]);
        }
        if ($dep !== null) {
            $query->where('e.department_id', $dep);
        }
        if ($jt !== null) {
            $query->where('e.job_title_id', $jt);
        }
        $rows = $query->orderBy('e.first_name')->orderBy('e.id')->limit(51)->get(['e.id', 'e.first_name', 'e.last_name', 'e.department_id', 'd.name as department', 'jt.name as job_title']);

        return ['data' => $rows->take(50)->map(fn ($r) => ['id' => $r->id, 'name' => trim($r->first_name.' '.$r->last_name), 'department' => $r->department, 'department_id' => $r->department_id, 'job_title' => $r->job_title])->values()->all(), 'meta' => ['more' => $rows->count() > 50, 'filters' => $filters]];
    }

    /** The actor's own participation (self-service). */
    public function mine(User $u): array
    {
        $e = ProjectAccess::employeeOf($u);
        if (! $e) {
            return ['data' => []];
        }

        return ['data' => $this->employeeProjects($u->company_id, $e->id)];
    }

    private function employeeProjects(int $company, int $employeeId): array
    {
        $today = ProjectBase::today($company);

        return DB::table('project_assignments as a')->join('projects as p', fn ($j) => $j->on('p.id', '=', 'a.project_id')->on('p.company_id', '=', 'a.company_id'))
            ->join('project_roles as r', fn ($j) => $j->on('r.id', '=', 'a.project_role_id')->on('r.company_id', '=', 'a.company_id'))
            ->leftJoin('project_subprojects as sp', 'sp.id', '=', 'a.subproject_id')->leftJoin('project_phases as ph', 'ph.id', '=', 'a.phase_id')->leftJoin('project_subprojects as psp', 'psp.id', '=', 'ph.subproject_id')
            ->where('a.company_id', $company)->where('a.employee_id', $employeeId)->whereNull('p.deleted_at')
            ->orderByDesc('a.starts_on')->orderByDesc('a.id')
            ->get(['a.id', 'a.project_id', 'p.code', 'p.name', 'p.name_ar', 'p.status as project_status', 'r.name as role_name', 'r.name_ar as role_name_ar', 'a.role_class', 'a.scope_type', 'a.subproject_id', 'a.phase_id', 'a.starts_on', 'a.ends_on', 'a.status', 'a.end_cause',
                'sp.name as sp_name', 'sp.name_ar as sp_name_ar', 'ph.name as ph_name', 'ph.name_ar as ph_name_ar', 'psp.name as psp_name', 'psp.name_ar as psp_name_ar'])
            ->map(function ($r) use ($today) {
                $state = self::stateOf($r, $today);

                return ['id' => $r->id, 'project_id' => $r->project_id, 'code' => $r->code, 'name' => $r->name, 'name_ar' => $r->name_ar, 'project_status' => $r->project_status, 'role_name' => $r->role_name, 'role_name_ar' => $r->role_name_ar,
                    'role_class' => $r->role_class, 'scope_type' => $r->scope_type, 'subproject_id' => $r->subproject_id, 'phase_id' => $r->phase_id, 'starts_on' => $r->starts_on, 'ends_on' => $r->ends_on, 'status' => $r->status, 'end_cause' => $r->end_cause,
                    'state' => $state, 'is_current' => $state === 'current',
                    'scope' => ['type' => $r->scope_type, 'name' => $r->scope_type === 'subproject' ? $r->sp_name : ($r->scope_type === 'phase' ? $r->ph_name : null), 'name_ar' => $r->scope_type === 'subproject' ? $r->sp_name_ar : ($r->scope_type === 'phase' ? $r->ph_name_ar : null),
                        'parent_name' => $r->scope_type === 'phase' ? $r->psp_name : null, 'parent_name_ar' => $r->scope_type === 'phase' ? $r->psp_name_ar : null]];
            })->all();
    }

    /** What ending an employee's employment (or deleting the employee) would do to their project assignments. Counts and the projects the actor may see; nothing else. */
    public function employeeImpact(User $u, int $employeeId, ?string $date = null): ?array
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $u->company_id)->whereKey($employeeId)->whereNull('deleted_at')->first();
        if (! $e) {
            return null;
        }
        // The same date the personnel action will execute with (the selected termination date; today for deletion), so preview and execution classify identically.
        $today = $date ?? $this->today($u);
        $vis = $this->access->visibleProjectIds($u, $this->today($u));
        $rows = DB::table('project_assignments as a')->join('projects as p', fn ($j) => $j->on('p.id', '=', 'a.project_id')->on('p.company_id', '=', 'a.company_id'))
            ->where('a.company_id', $u->company_id)->where('a.employee_id', $e->id)->where('a.status', 'active')->whereNull('p.deleted_at')
            ->where(fn ($x) => $x->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))->orderBy('p.code')->orderBy('a.id')
            ->get(['a.id', 'a.project_id', 'a.role_class', 'a.scope_type', 'a.starts_on', 'p.code', 'p.name', 'p.name_ar']);
        $byProject = [];
        foreach ($rows as $r) {
            $x = $byProject[$r->project_id] ?? ['project_id' => (int) $r->project_id, 'code' => $r->code, 'name' => $r->name, 'name_ar' => $r->name_ar, 'ending' => 0, 'cancelling' => 0, 'main_manager' => false];
            $r->starts_on > $today ? $x['cancelling']++ : $x['ending']++;
            if ($r->role_class === 'main_manager' && $r->starts_on <= $today) {
                $x['main_manager'] = true;
            }
            $byProject[$r->project_id] = $x;
        }
        $visible = array_values(array_filter($byProject, fn ($x) => $vis === null || in_array($x['project_id'], $vis, true)));

        return ['data' => ['ending' => $rows->filter(fn ($r) => $r->starts_on <= $today)->count(), 'cancelling' => $rows->filter(fn ($r) => $r->starts_on > $today)->count(), 'projects_count' => count($byProject),
            'vacated_main_manager' => collect($byProject)->where('main_manager', true)->count(), 'projects' => $visible, 'hidden_projects' => count($byProject) - count($visible), 'reactivation_restores' => false]];
    }

    /** Employee profile Projects tab: self, tenant-wide viewers, the department head, or a manager (only on projects they manage). */
    public function employeeTab(User $u, int $employeeId): ?array
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $u->company_id)->whereKey($employeeId)->whereNull('deleted_at')->first();
        if (! $e) {
            return null;
        }
        $me = ProjectAccess::employeeOf($u);
        $rows = $this->employeeProjects($u->company_id, $e->id);
        if ($me && $me->id === $e->id) {
            return ['data' => $rows];
        }
        if (PermissionResolver::has($u, 'projects.view.any')) {
            return ['data' => $rows];
        }
        $today = $this->today($u);
        $ids = $this->access->visibleProjectIds($u, $today) ?? [];
        $dept = $me && $me->is_hod && $me->department_id && (int) $me->department_id === (int) $e->department_id && PermissionResolver::has($u, 'projects.view.department');
        $rows = array_values(array_filter($rows, fn ($r) => $dept || (PermissionResolver::has($u, 'projects.view.managed') && in_array((int) $r['project_id'], $ids, true) && ProjectAccess::covered($this->access->covers($u, $r['project_id'], $today), ['scope_type' => 'project']))));
        if (! $rows && ! $dept) {
            return null;
        }

        return ['data' => $rows];
    }

    public function roles(User $u): array
    {
        return ['data' => DB::table('project_roles')->where('company_id', $u->company_id)->orderBy('functional_class')->orderBy('code')->get(['id', 'code', 'name', 'name_ar', 'functional_class', 'is_active'])->all()];
    }

    public function templates(User $u): array
    {
        $t = DB::table('project_phase_templates')->where('company_id', $u->company_id)->orderBy('code')->get(['id', 'code', 'name', 'name_ar', 'is_active']);
        $items = DB::table('project_phase_template_items')->where('company_id', $u->company_id)->orderBy('sequence')->get(['template_id', 'code', 'name', 'name_ar', 'sequence'])->groupBy('template_id');

        return ['data' => $t->map(fn ($x) => (array) $x + ['items' => ($items[$x->id] ?? collect())->map(fn ($i) => ['code' => $i->code, 'name' => $i->name, 'name_ar' => $i->name_ar, 'sequence' => $i->sequence])->values()->all()])->all()];
    }
}
