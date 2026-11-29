<?php

namespace App\Projects;

use App\Models\Project;
use App\Models\ProjectAssignment;
use App\Models\ProjectPhaseTemplate;
use App\Models\ProjectRole;
use App\Models\User;
use App\Rbac\PermissionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Optional subprojects (one level only), optional phases, tenant project roles and phase templates. */
class ProjectStructureService extends ProjectBase
{
    public const OPEN_SCOPE = ['planned', 'active', 'on_hold'];

    public const DEFAULT_ROLES = [
        ['main_project_manager', 'Main Project Manager', 'مدير المشروع الرئيسي', 'main_manager'],
        ['additional_manager', 'Additional Project Manager', 'مدير مشروع إضافي', 'additional_manager'],
        ['deputy_manager', 'Deputy Project Manager', 'نائب مدير المشروع', 'deputy_manager'],
        ['assistant_manager', 'Assistant Project Manager', 'مساعد مدير المشروع', 'assistant_manager'],
        ['acting_manager', 'Acting Project Manager', 'قائم بأعمال مدير المشروع', 'acting_manager'],
        ['discipline_lead', 'Discipline Lead', 'رئيس تخصص', 'discipline_lead'],
        ['coordinator', 'Coordinator', 'منسق', 'coordinator'],
        ['member', 'Project Member', 'عضو في المشروع', 'member'],
    ];

    /** Idempotent: inserts only missing default roles, never edits an existing one. */
    public static function ensureDefaults(int $companyId): int
    {
        $n = 0;
        foreach (self::DEFAULT_ROLES as [$code, $name, $ar, $class]) {
            if (! DB::table('project_roles')->where('company_id', $companyId)->where('code', $code)->exists()) {
                DB::table('project_roles')->insert(['company_id' => $companyId, 'code' => $code, 'name' => $name, 'name_ar' => $ar, 'functional_class' => $class, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
                $n++;
            }
        }

        return $n;
    }

    private function bad(string $field, string $key): never
    {
        throw ValidationException::withMessages([$field => [__("projects.$key")]]);
    }

    /** @param array<string, mixed> $target the scope being changed; a scoped manager can act only inside the scope their own seat covers */
    private function authorizeStructure(User $actor, Project $p, array $target = ['scope_type' => 'project']): void
    {
        $today = self::today($actor->company_id);
        if (! $this->access->can($actor, 'projects.structure.manage', $p->id, $today, $target)) {
            $see = $this->access->canSee($actor, $p->id, $today);
            throw self::deny($see ? 403 : 404, $see ? 'forbidden' : 'not_found');
        }
        if ($p->status === null) {
            throw self::deny(409, 'legacy_project_not_migrated');
        }
        if (in_array($p->status, ['completed', 'cancelled', 'archived'], true)) {
            throw self::deny(409, 'project_closed');
        }
    }

    private function code(?string $c): string
    {
        $c = trim((string) $c);
        if ($c === '' || mb_strlen($c) > 50) {
            $this->bad('code', 'code_invalid');
        }

        return $c;
    }

    // ---- subprojects ----
    public function createSubproject(User $actor, int $pid, array $d): int
    {
        return DB::transaction(function () use ($actor, $pid, $d) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            $this->authorizeStructure($actor, $p);
            $code = $this->code($d['code'] ?? null);
            if (DB::table('project_subprojects')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('code', $code)->exists()) {
                $this->bad('code', 'code_taken');
            }
            $id = DB::table('project_subprojects')->insertGetId(['company_id' => $p->company_id, 'project_id' => $p->id, 'code' => $code, 'name' => $d['name'], 'name_ar' => $d['name_ar'] ?? null, 'status' => 'planned', 'created_at' => now(), 'updated_at' => now()]);
            $this->auditOrFail('project.subproject.created', $p, null, ['subproject_id' => $id, 'code' => $code], $actor);

            return $id;
        });
    }

    public function updateSubproject(User $actor, int $pid, int $sid, array $d): void
    {
        DB::transaction(function () use ($actor, $pid, $sid, $d) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            $this->authorizeStructure($actor, $p, ['scope_type' => 'subproject', 'subproject_id' => $sid]);
            $s = DB::table('project_subprojects')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('id', $sid)->lockForUpdate()->first();
            if (! $s) {
                throw self::deny(404, 'not_found');
            }
            if (in_array($s->status, ['completed', 'cancelled'], true)) {
                throw self::deny(409, 'scope_closed');
            }
            $upd = array_intersect_key($d, array_flip(['name', 'name_ar']));
            if (isset($d['status']) && $d['status'] !== $s->status) {
                $upd['status'] = $this->plainStatus($d['status']);
            }
            if ($upd) {
                DB::table('project_subprojects')->where('id', $sid)->update($upd + ['updated_at' => now()]);
            }
            $this->auditOrFail('project.subproject.updated', $p, ['subproject_id' => $sid, 'status' => $s->status], ['subproject_id' => $sid] + array_diff_key($upd, ['name' => 1, 'name_ar' => 1]), $actor);
        });
    }

    /** Plain status edits cover only the open states. Closing and reopening are consequential and always go through the preview and confirm endpoints. */
    private function plainStatus(string $to): string
    {
        if (! in_array($to, ['planned', 'active', 'on_hold'], true)) {
            throw ValidationException::withMessages(['status' => [__('projects.scope_transition_required')]]);
        }

        return $to;
    }

    public function removeSubproject(User $actor, int $pid, int $sid): void
    {
        DB::transaction(function () use ($actor, $pid, $sid) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            $this->authorizeStructure($actor, $p, ['scope_type' => 'subproject', 'subproject_id' => $sid]);
            $s = DB::table('project_subprojects')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('id', $sid)->lockForUpdate()->first();
            if (! $s) {
                throw self::deny(404, 'not_found');
            }
            // An unused subproject (no assignment of any status and no lifecycle history, its own or its phases') can be removed together with its empty phases.
            $phaseIds = DB::table('project_phases')->where('company_id', $p->company_id)->where('subproject_id', $sid)->pluck('id')->all();
            $blockers = [];
            if (DB::table('project_assignments')->where('company_id', $p->company_id)->where(fn ($q) => $q->where('subproject_id', $sid)->orWhereIn('phase_id', $phaseIds ?: [0]))->exists()) {
                $blockers[] = 'has_assignments';
            }
            if (DB::table('project_transitions')->where('company_id', $p->company_id)->where('project_id', $p->id)->where(fn ($q) => $q->where(fn ($w) => $w->where('scope_type', 'subproject')->where('scope_id', $sid))->orWhere(fn ($w) => $w->where('scope_type', 'phase')->whereIn('scope_id', $phaseIds ?: [0])))->exists()) {
                $blockers[] = 'has_history';
            }
            if ($blockers) {
                throw self::deny(409, 'scope_in_use', ['blockers' => implode(',', $blockers)]);
            }
            foreach ($phaseIds as $phid) {
                DB::table('project_phases')->where('id', $phid)->delete();
                $this->auditOrFail('project.phase.removed', $p, ['phase_id' => $phid, 'with_subproject' => $sid], null, $actor);
            }
            DB::table('project_subprojects')->where('id', $sid)->delete();
            $this->auditOrFail('project.subproject.removed', $p, ['subproject_id' => $sid, 'code' => $s->code], null, $actor);
        });
    }

    // ---- phases ----
    public function createPhase(User $actor, int $pid, array $d): int
    {
        return DB::transaction(function () use ($actor, $pid, $d) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            $sub = isset($d['subproject_id']) && $d['subproject_id'] !== null ? (int) $d['subproject_id'] : null;
            $this->authorizeStructure($actor, $p, $sub === null ? ['scope_type' => 'project'] : ['scope_type' => 'subproject', 'subproject_id' => $sub]);

            return $this->insertPhase($actor, $p, $d);
        });
    }

    private function insertPhase(User $actor, Project $p, array $d): int
    {
        $code = $this->code($d['code'] ?? null);
        $sub = $d['subproject_id'] ?? null;
        if ($sub !== null) {
            $s = DB::table('project_subprojects')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('id', (int) $sub)->first();
            if (! $s) {
                $this->bad('subproject_id', 'scope_invalid');
            }
            if (in_array($s->status, ['completed', 'cancelled'], true)) {
                $this->bad('subproject_id', 'scope_closed');
            }
        }
        $dup = DB::table('project_phases')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('code', $code)
            ->when($sub !== null, fn ($q) => $q->where('subproject_id', (int) $sub), fn ($q) => $q->whereNull('subproject_id'))->exists();
        if ($dup) {
            $this->bad('code', 'code_taken');
        }
        $ps = $d['planned_start'] ?? null;
        $pe = $d['planned_end'] ?? null;
        if ($ps && $pe && substr($ps, 0, 10) > substr($pe, 0, 10)) {
            $this->bad('planned_end', 'dates_order');
        }
        $id = DB::table('project_phases')->insertGetId(['company_id' => $p->company_id, 'project_id' => $p->id, 'subproject_id' => $sub, 'code' => $code, 'name' => $d['name'], 'name_ar' => $d['name_ar'] ?? null,
            'sequence' => (int) ($d['sequence'] ?? 0), 'planned_start' => $ps, 'planned_end' => $pe, 'status' => 'planned', 'created_at' => now(), 'updated_at' => now()]);
        $this->auditOrFail('project.phase.created', $p, null, ['phase_id' => $id, 'code' => $code, 'subproject_id' => $sub], $actor);

        return $id;
    }

    public function updatePhase(User $actor, int $pid, int $phid, array $d): void
    {
        DB::transaction(function () use ($actor, $pid, $phid, $d) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            $ph = DB::table('project_phases')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('id', $phid)->lockForUpdate()->first();
            if (! $ph) {
                $this->authorizeStructure($actor, $p);
                throw self::deny(404, 'not_found');
            }
            $this->authorizeStructure($actor, $p, ['scope_type' => 'phase', 'phase_id' => $phid, 'phase_subproject_id' => $ph->subproject_id]);
            if (in_array($ph->status, ['completed', 'cancelled'], true)) {
                throw self::deny(409, 'scope_closed');
            }
            $upd = array_intersect_key($d, array_flip(['name', 'name_ar', 'sequence', 'planned_start', 'planned_end', 'actual_start', 'actual_end', 'notes']));
            $ps = array_key_exists('planned_start', $upd) ? $upd['planned_start'] : $ph->planned_start;
            $pe = array_key_exists('planned_end', $upd) ? $upd['planned_end'] : $ph->planned_end;
            if ($ps && $pe && substr($ps, 0, 10) > substr($pe, 0, 10)) {
                $this->bad('planned_end', 'dates_order');
            }
            $as = array_key_exists('actual_start', $upd) ? $upd['actual_start'] : $ph->actual_start;
            $ae = array_key_exists('actual_end', $upd) ? $upd['actual_end'] : $ph->actual_end;
            if ($as && $ae && substr($as, 0, 10) > substr($ae, 0, 10)) {
                $this->bad('actual_end', 'dates_order');
            }
            if (isset($d['status']) && $d['status'] !== $ph->status) {
                $upd['status'] = $this->plainStatus($d['status']);
            }
            if ($upd) {
                DB::table('project_phases')->where('id', $phid)->update($upd + ['updated_at' => now()]);
            }
            $this->auditOrFail('project.phase.updated', $p, ['phase_id' => $phid, 'status' => $ph->status], ['phase_id' => $phid] + array_diff_key($upd, ['notes' => 1]), $actor);
        });
    }

    public function removePhase(User $actor, int $pid, int $phid): void
    {
        DB::transaction(function () use ($actor, $pid, $phid) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            $ph = DB::table('project_phases')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('id', $phid)->lockForUpdate()->first();
            if (! $ph) {
                $this->authorizeStructure($actor, $p);
                throw self::deny(404, 'not_found');
            }
            $this->authorizeStructure($actor, $p, ['scope_type' => 'phase', 'phase_id' => $phid, 'phase_subproject_id' => $ph->subproject_id]);
            if (DB::table('project_assignments')->where('company_id', $p->company_id)->where('phase_id', $phid)->exists()) {
                throw self::deny(409, 'scope_in_use', ['blockers' => 'has_assignments']);
            }
            DB::table('project_phases')->where('id', $phid)->delete();
            $this->auditOrFail('project.phase.removed', $p, ['phase_id' => $phid, 'code' => $ph->code], null, $actor);
        });
    }

    // ---- subproject and phase lifecycle (preview, then confirm) ----

    public const SCOPE_TRANSITIONS = [
        'complete' => [['planned', 'active', 'on_hold'], 'completed'],
        'cancel' => [['planned', 'active', 'on_hold'], 'cancelled'],
        'reopen' => [['completed', 'cancelled'], 'active'],
    ];

    /** @return array{0: object, 1: array<string, mixed>} the locked scope row and its authorization target */
    private function lockScope(User $actor, Project $p, string $kind, int $id): array
    {
        if ($kind === 'subproject') {
            $row = DB::table('project_subprojects')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('id', $id)->lockForUpdate()->first();
            $target = ['scope_type' => 'subproject', 'subproject_id' => $id];
        } else {
            $row = DB::table('project_phases')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('id', $id)->lockForUpdate()->first();
            $target = ['scope_type' => 'phase', 'phase_id' => $id, 'phase_subproject_id' => $row->subproject_id ?? null];
        }
        $this->authorizeStructure($actor, $p, $target);
        if (! $row) {
            throw self::deny(404, 'not_found');
        }

        return [$row, $target];
    }

    private function scopeTable(string $kind): string
    {
        return $kind === 'subproject' ? 'project_subprojects' : 'project_phases';
    }

    /** Phases that a subproject closure would take with it. @return list<object> */
    private function openPhasesOf(Project $p, string $kind, object $row): array
    {
        return $kind === 'subproject' ? DB::table('project_phases')->where('company_id', $p->company_id)->where('subproject_id', $row->id)->whereIn('status', self::OPEN_SCOPE)->orderBy('id')->get()->all() : [];
    }

    private function scopePlan(User $actor, Project $p, string $kind, object $row, string $action): array
    {
        if (! isset(self::SCOPE_TRANSITIONS[$action])) {
            throw ValidationException::withMessages(['action' => [__('projects.action_invalid')]]);
        }
        [$from, $to] = self::SCOPE_TRANSITIONS[$action];
        if (! in_array($row->status, $from, true)) {
            throw self::deny(409, 'transition_not_allowed', ['from' => $row->status, 'action' => $action]);
        }
        $today = self::today($p->company_id);
        $plan = ['kind' => $kind, 'scope_id' => (int) $row->id, 'action' => $action, 'from_status' => $row->status, 'to_status' => $to, 'effective_on' => $today, 'ending_assignment_ids' => [], 'cancelling_assignment_ids' => [],
            'child_phase_ids' => [], 'inherited_preserved' => 0, 'restorable' => [], 'ineligible' => [], 'ineligible_reasons' => []];
        $aq = fn () => DB::table('project_assignments')->where('company_id', $p->company_id)->where('project_id', $p->id);
        if ($action === 'reopen') {
            if (! in_array($p->status, ['draft', 'active', 'on_hold'], true)) {
                throw self::deny(409, 'project_closed');
            }
            if ($kind === 'phase' && $row->subproject_id !== null && in_array(DB::table('project_subprojects')->where('id', $row->subproject_id)->value('status'), ['completed', 'cancelled'], true)) {
                throw self::deny(409, 'parent_scope_closed');
            }
            $last = DB::table('project_transitions')->where('company_id', $p->company_id)->where('project_id', $p->id)->where('scope_type', $kind)->where('scope_id', $row->id)->whereIn('to_status', ['completed', 'cancelled'])->orderByDesc('id')->first();
            $col = $kind === 'subproject' ? 'subproject_id' : 'phase_id';
            $rows = $last ? $aq()->where('status', 'ended')->where('end_cause', 'scope_closed')->where('end_event_id', $last->id)->where($col, $row->id)->orderBy('id')->get() : collect();
            foreach ($rows as $a) {
                $problem = app(ProjectStaffingService::class)->restoreProblem($actor, $p, $a, $today, [$kind, (int) $row->id]);
                $plan[$problem === null ? 'restorable' : 'ineligible'][] = $a->id;
                if ($problem !== null) {
                    $plan['ineligible_reasons'][$a->id] = $problem;
                }
            }
        } else {
            $plan['child_phase_ids'] = array_map(fn ($x) => (int) $x->id, $this->openPhasesOf($p, $kind, $row));
            $q = $aq()->where('status', 'active')->where(fn ($x) => $x->whereNull('ends_on')->orWhere('ends_on', '>=', $today));
            $kind === 'subproject' ? $q->where(fn ($x) => $x->where('subproject_id', $row->id)->orWhereIn('phase_id', DB::table('project_phases')->where('company_id', $p->company_id)->where('subproject_id', $row->id)->select('id'))) : $q->where('phase_id', $row->id);
            foreach ($q->orderBy('id')->get(['id', 'starts_on']) as $a) {
                $plan[$a->starts_on > $today ? 'cancelling_assignment_ids' : 'ending_assignment_ids'][] = (int) $a->id;
            }
            // Parent assignments (project-wide, and for a phase the subproject-wide ones) are never touched; they only stop counting for this closed scope.
            $inh = $aq()->where('status', 'active')->where('scope_type', 'project');
            if ($kind === 'phase' && $row->subproject_id !== null) {
                $inh = $aq()->where('status', 'active')->where(fn ($x) => $x->where('scope_type', 'project')->orWhere(fn ($y) => $y->where('scope_type', 'subproject')->where('subproject_id', $row->subproject_id)));
            }
            $plan['inherited_preserved'] = $inh->count();
        }
        $plan['version'] = sha1(json_encode(['scope-transition', $kind, $action, $to, (array) $row, $plan['ending_assignment_ids'], $plan['cancelling_assignment_ids'], $plan['child_phase_ids'], $plan['restorable'], $plan['ineligible'], $today, $actor->id, $p->status]));

        return $plan;
    }

    public function previewScope(User $actor, int $pid, string $kind, int $id, string $action): array
    {
        return DB::transaction(function () use ($actor, $pid, $kind, $id, $action) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            [$row] = $this->lockScope($actor, $p, $kind, $id);

            return $this->scopePlan($actor, $p, $kind, $row, $action);
        });
    }

    /** @param array<string, mixed> $o version, confirm, reason?, restore_assignment_ids? */
    public function confirmScope(User $actor, int $pid, string $kind, int $id, string $action, array $o): void
    {
        DB::transaction(function () use ($actor, $pid, $kind, $id, $action, $o) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            [$row] = $this->lockScope($actor, $p, $kind, $id);
            $this->confirmed($o['confirm'] ?? null);
            $reason = $this->reason($o['reason'] ?? null);
            $plan = $this->scopePlan($actor, $p, $kind, $row, $action);
            if (($o['version'] ?? null) !== $plan['version']) {
                throw self::deny(409, 'preview_stale');
            }
            $today = $plan['effective_on'];
            $to = $plan['to_status'];
            $table = $this->scopeTable($kind);
            $summary = ['ended' => 0, 'cancelled' => 0, 'restored' => 0, 'child_phases' => 0, 'ineligible_not_restored' => count($plan['ineligible']), 'inherited_preserved' => $plan['inherited_preserved']];
            $event = fn (string $k, int $sid, string $from, string $status, array $sum) => DB::table('project_transitions')->insertGetId(['company_id' => $p->company_id, 'project_id' => $p->id, 'scope_type' => $k, 'scope_id' => $sid,
                'action' => $action, 'from_status' => $from, 'to_status' => $status, 'effective_on' => $today, 'cycle' => 1, 'actor_id' => $actor->id, 'reason' => $reason, 'summary' => json_encode($sum), 'created_at' => now(), 'updated_at' => now()]);
            if ($action === 'reopen') {
                $eid = $event($kind, (int) $row->id, $row->status, $to, $summary);
                foreach (array_values(array_unique(array_map('intval', $o['restore_assignment_ids'] ?? []))) as $aid) {
                    if (! in_array($aid, $plan['restorable'], true)) {
                        throw ValidationException::withMessages(['restore_assignment_ids' => [__('projects.restore_not_possible')]]);
                    }
                    app(ProjectStaffingService::class)->restoreOne($actor, $p, $aid, $today, [$kind, (int) $row->id]);
                    $summary['restored']++;
                }
                DB::table($table)->where('id', $row->id)->update(['status' => $to, 'updated_at' => now()] + ($kind === 'phase' ? ['actual_end' => null] : []));
                DB::table('project_transitions')->where('id', $eid)->update(['summary' => json_encode($summary)]);
            } else {
                // Child phases of a closing subproject close with it, each with its OWN event so each can be reopened and restored on its own.
                foreach ($plan['child_phase_ids'] as $phid) {
                    $ph = DB::table('project_phases')->where('id', $phid)->lockForUpdate()->first();
                    $cs = ['cascade_of' => 'subproject', 'ended' => 0, 'cancelled' => 0];
                    $ceid = $event('phase', $phid, $ph->status, $to, $cs);
                    $r = $this->endScopedAssignments($actor, $p, 'phase_id', $phid, $today, $reason, $ceid);
                    DB::table('project_transitions')->where('id', $ceid)->update(['summary' => json_encode(array_merge($cs, $r))]);
                    DB::table('project_phases')->where('id', $phid)->update(['status' => $to, 'actual_end' => $to === 'completed' ? ($ph->actual_end ?: $today) : $ph->actual_end, 'updated_at' => now()]);
                    $summary['child_phases']++;
                    $summary['ended'] += $r['ended'];
                    $summary['cancelled'] += $r['cancelled'];
                }
                $eid = $event($kind, (int) $row->id, $row->status, $to, $summary);
                $r = $this->endScopedAssignments($actor, $p, $kind === 'subproject' ? 'subproject_id' : 'phase_id', (int) $row->id, $today, $reason, $eid);
                $summary['ended'] += $r['ended'];
                $summary['cancelled'] += $r['cancelled'];
                DB::table($table)->where('id', $row->id)->update(['status' => $to, 'updated_at' => now()] + ($kind === 'phase' && $to === 'completed' ? ['actual_end' => $row->actual_end ?: $today] : []));
                DB::table('project_transitions')->where('id', $eid)->update(['summary' => json_encode($summary)]);
            }
            $this->auditOrFail("project.$kind.status_changed", $p, [$kind.'_id' => (int) $row->id, 'status' => $row->status], [$kind.'_id' => (int) $row->id, 'status' => $to, 'action' => $action, 'event_id' => $eid, 'summary' => $summary], $actor, $reason);
        });
    }

    /**
     * A project closure that also closes its open phases and subprojects does it through real scope events, one per scope, so each scope can later be reopened
     * and its own assignments restored from its own event. Called inside the project closure transaction, before the project-wide rows are ended.
     *
     * @return array{children:int, ended:int, cancelled:int} scopes closed and the direct assignments they ended or cancelled
     */
    public function closeOpenChildren(User $actor, Project $p, string $decision, string $today, ?string $reason, int $projectEventId): array
    {
        $action = $decision === 'complete' ? 'complete' : 'cancel';
        $to = $decision === 'complete' ? 'completed' : 'cancelled';
        $n = ['children' => 0, 'ended' => 0, 'cancelled' => 0];
        foreach (['phase' => ['project_phases', 'phase_id'], 'subproject' => ['project_subprojects', 'subproject_id']] as $kind => [$table, $col]) {
            $rows = DB::table($table)->where('company_id', $p->company_id)->where('project_id', $p->id)->whereIn('status', ['planned', 'active', 'on_hold'])->orderBy('id')->lockForUpdate()->get();
            foreach ($rows as $row) {
                $sum = ['cascade_of' => 'project', 'project_event_id' => $projectEventId, 'ended' => 0, 'cancelled' => 0];
                $eid = DB::table('project_transitions')->insertGetId(['company_id' => $p->company_id, 'project_id' => $p->id, 'scope_type' => $kind, 'scope_id' => $row->id, 'action' => $action, 'from_status' => $row->status,
                    'to_status' => $to, 'effective_on' => $today, 'cycle' => 1, 'actor_id' => $actor->id, 'reason' => $reason, 'summary' => null, 'created_at' => now(), 'updated_at' => now()]);
                $r = $this->endScopedAssignments($actor, $p, $col, (int) $row->id, $today, $reason, $eid);
                DB::table('project_transitions')->where('id', $eid)->update(['summary' => json_encode(array_merge($sum, $r))]);
                DB::table($table)->where('id', $row->id)->update(['status' => $to, 'updated_at' => now()] + ($kind === 'phase' ? ['actual_end' => $decision === 'complete' ? $today : null] : []));
                $n['children']++;
                $n['ended'] += $r['ended'];
                $n['cancelled'] += $r['cancelled'];
            }
        }

        return $n;
    }

    /** Ends or cancels the direct assignments of one scope for a closure event. Naturally expired rows are left alone. @return array{ended:int, cancelled:int} */
    private function endScopedAssignments(User $actor, Project $p, string $col, int $scopeId, string $today, ?string $reason, int $eventId): array
    {
        $out = ['ended' => 0, 'cancelled' => 0];
        $rows = ProjectAssignment::query()->where('company_id', $p->company_id)->where('project_id', $p->id)->where($col, $scopeId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $a) {
            if ($a->ends_on !== null && $a->ends_on->toDateString() < $today) {
                continue;
            }
            $b = app(ProjectService::class)->asnap($a);
            if ($a->starts_on->toDateString() > $today) {
                $a->forceFill(['status' => 'cancelled', 'end_cause' => 'scope_closed', 'end_event_id' => $eventId, 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => now()])->save();
                $out['cancelled']++;
            } else {
                $a->forceFill(['status' => 'ended', 'ends_on' => $today, 'end_cause' => 'scope_closed', 'end_event_id' => $eventId, 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => now()])->save();
                $out['ended']++;
            }
            $this->auditOrFail('project.assignment.ended', $a, $b, app(ProjectService::class)->asnap($a) + ['cause' => 'scope_closed', 'event_id' => $eventId], $actor, $reason);
        }

        return $out;
    }

    // ---- templates ----
    public function applyTemplate(User $actor, int $pid, int $tid, ?int $subprojectId): int
    {
        return DB::transaction(function () use ($actor, $pid, $tid, $subprojectId) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $pid);
            $this->authorizeStructure($actor, $p, $subprojectId === null ? ['scope_type' => 'project'] : ['scope_type' => 'subproject', 'subproject_id' => $subprojectId]);
            $t = DB::table('project_phase_templates')->where('company_id', $p->company_id)->where('id', $tid)->where('is_active', true)->first();
            if (! $t) {
                throw self::deny(404, 'not_found');
            }
            $n = 0;
            foreach (DB::table('project_phase_template_items')->where('company_id', $p->company_id)->where('template_id', $tid)->orderBy('sequence')->orderBy('id')->get() as $it) {
                $this->insertPhase($actor, $p, ['code' => $it->code, 'name' => $it->name, 'name_ar' => $it->name_ar, 'sequence' => $it->sequence, 'subproject_id' => $subprojectId]);
                $n++;
            }
            $this->auditOrFail('project.template.applied', $p, null, ['template_id' => $tid, 'phases_created' => $n], $actor);

            return $n;
        });
    }

    public function saveTemplate(User $actor, ?int $id, array $d): int
    {
        return DB::transaction(function () use ($actor, $id, $d) {
            $actor = $this->begin($actor);
            $this->requirePerm($actor, 'projects.templates.configure');
            $items = $d['items'] ?? [];
            $codes = array_map(fn ($i) => $this->code($i['code'] ?? null), $items);
            if (count($codes) !== count(array_unique($codes))) {
                $this->bad('items', 'code_taken');
            }
            if ($id === null) {
                $code = $this->code($d['code'] ?? null);
                if (DB::table('project_phase_templates')->where('company_id', $actor->company_id)->where('code', $code)->exists()) {
                    $this->bad('code', 'code_taken');
                }
                $id = DB::table('project_phase_templates')->insertGetId(['company_id' => $actor->company_id, 'code' => $code, 'name' => $d['name'], 'name_ar' => $d['name_ar'] ?? null, 'is_active' => $d['is_active'] ?? true, 'created_at' => now(), 'updated_at' => now()]);
                $action = 'project.template.created';
            } else {
                $row = DB::table('project_phase_templates')->where('company_id', $actor->company_id)->where('id', $id)->lockForUpdate()->first();
                if (! $row) {
                    throw self::deny(404, 'not_found');
                }
                DB::table('project_phase_templates')->where('id', $id)->update(array_intersect_key($d, array_flip(['name', 'name_ar', 'is_active'])) + ['updated_at' => now()]);
                $action = 'project.template.updated';
            }
            if (array_key_exists('items', $d)) {
                DB::table('project_phase_template_items')->where('company_id', $actor->company_id)->where('template_id', $id)->delete();
                foreach (array_values($items) as $k => $i) {
                    DB::table('project_phase_template_items')->insert(['company_id' => $actor->company_id, 'template_id' => $id, 'code' => $codes[$k], 'name' => $i['name'], 'name_ar' => $i['name_ar'] ?? null, 'sequence' => $k + 1, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $tm = new ProjectPhaseTemplate;
            $tm->forceFill(['id' => $id, 'company_id' => $actor->company_id]);
            $this->auditOrFail($action, $tm, null, ['template_id' => $id, 'items' => count($items)], $actor);

            return $id;
        });
    }

    // ---- roles ----
    public function saveRole(User $actor, ?int $id, array $d): int
    {
        return DB::transaction(function () use ($actor, $id, $d) {
            $actor = $this->begin($actor);
            $this->requirePerm($actor, 'projects.roles.configure');
            $pm = new ProjectRole;
            if ($id === null) {
                $code = $this->code($d['code'] ?? null);
                if (DB::table('project_roles')->where('company_id', $actor->company_id)->where('code', $code)->exists()) {
                    $this->bad('code', 'code_taken');
                }
                $id = DB::table('project_roles')->insertGetId(['company_id' => $actor->company_id, 'code' => $code, 'name' => $d['name'], 'name_ar' => $d['name_ar'] ?? null, 'functional_class' => $d['functional_class'], 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
                $action = 'project.role.created';
            } else {
                $row = DB::table('project_roles')->where('company_id', $actor->company_id)->where('id', $id)->lockForUpdate()->first();
                if (! $row) {
                    throw self::deny(404, 'not_found');
                }
                if (isset($d['functional_class']) && $d['functional_class'] !== $row->functional_class
                    && DB::table('project_assignments')->where('company_id', $actor->company_id)->where('project_role_id', $id)->exists()) {
                    throw self::deny(409, 'role_class_locked');
                }
                if (($d['is_active'] ?? true) === false && PermissionResolver::has($actor, 'projects.roles.configure') && DB::table('project_assignments')->where('company_id', $actor->company_id)->where('project_role_id', $id)->where('status', 'active')->exists()) {
                    throw self::deny(409, 'role_in_use');
                }
                DB::table('project_roles')->where('id', $id)->update(array_intersect_key($d, array_flip(['name', 'name_ar', 'functional_class', 'is_active'])) + ['updated_at' => now()]);
                $action = 'project.role.updated';
            }
            $pm->forceFill(['id' => $id, 'company_id' => $actor->company_id]);
            $this->auditOrFail($action, $pm, null, ['role_id' => $id] + array_intersect_key($d, array_flip(['code', 'functional_class', 'is_active'])), $actor);

            return $id;
        });
    }
}
