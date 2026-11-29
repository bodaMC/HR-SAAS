<?php

namespace App\Projects;

use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectAssignment;
use App\Models\User;
use App\Rbac\PermissionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Project master data and lifecycle (Phase 3.5). Every write: tenant lock first, project row lock, actor and permission re-checked under the lock.
 * status is the source of truth; is_active is a legacy mirror (true only for active and on_hold). A NULL status is a legacy project and is never rewritten here.
 */
class ProjectService extends ProjectBase
{
    public const CLOSED = ['completed', 'cancelled', 'archived'];

    public const MASTER = ['name', 'name_ar', 'client', 'project_type', 'location', 'description', 'notes'];

    /** action => [allowed from statuses, resulting status] */
    public const TRANSITIONS = [
        'activate' => [['draft'], 'active'],
        'hold' => [['active'], 'on_hold'],
        'resume' => [['on_hold'], 'active'],
        'complete' => [['active', 'on_hold'], 'completed'],
        'cancel' => [['draft', 'active', 'on_hold'], 'cancelled'],
        'reopen' => [['completed', 'cancelled'], 'active'],
        'archive' => [['draft', 'completed', 'cancelled'], 'archived'],
        'unarchive' => [['archived'], null],
    ];

    public static function mirror(?string $status): bool
    {
        return in_array($status, ['active', 'on_hold'], true);
    }

    public function create(User $actor, array $d): Project
    {
        return DB::transaction(function () use ($actor, $d) {
            $actor = $this->begin($actor);
            $this->requirePerm($actor, 'projects.create');
            $status = $d['status'] ?? 'draft';
            if (! in_array($status, ['draft', 'active'], true)) {
                throw ValidationException::withMessages(['status' => [__('projects.status_invalid')]]);
            }
            $code = trim((string) $d['code']);
            if (Project::withoutGlobalScopes()->withTrashed()->where('company_id', $actor->company_id)->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => [__('projects.code_taken')]]);
            }
            $this->checkDates($d['start_date'] ?? null, $d['expected_end_date'] ?? null);
            $p = new Project;
            $p->forceFill(['company_id' => $actor->company_id, 'uuid' => (string) Str::uuid(), 'code' => $code, 'status' => $status, 'is_active' => self::mirror($status)]);
            $p->forceFill(array_intersect_key($d, array_flip([...self::MASTER, 'start_date', 'expected_end_date'])));
            $p->save();
            $this->auditOrFail('project.created', $p, null, $this->psnap($p), $actor);

            return $p;
        });
    }

    public function update(User $actor, int $id, array $d): Project
    {
        return DB::transaction(function () use ($actor, $id, $d) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $id);
            $today = self::today($actor->company_id);
            if (! $this->access->can($actor, 'projects.edit', $p->id, $today)) {
                throw self::deny($this->access->canSee($actor, $p->id, $today) ? 403 : 404, $this->access->canSee($actor, $p->id, $today) ? 'forbidden' : 'not_found');
            }
            if (in_array($p->status, self::CLOSED, true)) {
                throw self::deny(409, 'project_closed');
            }
            $before = $this->psnap($p);
            $fill = array_intersect_key($d, array_flip([...self::MASTER, 'start_date', 'expected_end_date']));
            $start = array_key_exists('start_date', $fill) ? $fill['start_date'] : self::d($p->start_date);
            $end = array_key_exists('expected_end_date', $fill) ? $fill['expected_end_date'] : self::d($p->expected_end_date);
            $this->checkDates($start, $end);
            if (array_key_exists('start_date', $fill) && $fill['start_date'] !== null) {
                $early = DB::table('project_assignments')->where('company_id', $p->company_id)->where('project_id', $p->id)->whereIn('status', ['active', 'ended'])->where('starts_on', '<', $fill['start_date'])->exists();
                if ($early) {
                    throw ValidationException::withMessages(['start_date' => [__('projects.start_after_assignments')]]);
                }
            }
            $p->forceFill($fill)->save();
            $this->auditOrFail('project.updated', $p, $before, $this->psnap($p), $actor);

            return $p;
        });
    }

    private function checkDates(?string $start, ?string $end): void
    {
        if ($start && $end && substr($start, 0, 10) > substr($end, 0, 10)) {
            throw ValidationException::withMessages(['end_date' => [__('projects.dates_order')]]);
        }
    }

    // ---- lifecycle ----

    /** Compute what a transition would do. Read-only apart from the locks the caller holds. */
    private function plan(User $actor, Project $p, string $action, array $o): array
    {
        if (! isset(self::TRANSITIONS[$action])) {
            throw ValidationException::withMessages(['action' => [__('projects.action_invalid')]]);
        }
        if ($p->status === null) {
            throw self::deny(409, 'legacy_project_not_migrated');
        }
        [$from, $to] = self::TRANSITIONS[$action];
        if (! in_array($p->status, $from, true)) {
            throw self::deny(409, 'transition_not_allowed', ['from' => $p->status, 'action' => $action]);
        }
        $today = self::today($p->company_id);
        if ($action === 'unarchive') {
            $to = DB::table('project_transitions')->where('company_id', $p->company_id)->where('project_id', $p->id)->whereNull('scope_type')->where('to_status', 'archived')->orderByDesc('id')->value('from_status') ?: 'completed';
        }
        // Archiving a project that is not yet closed (a draft) closes its staffing exactly like completing or cancelling it: no assignment can outlive it.
        $closing = $action !== 'unarchive' && (in_array($to, ['completed', 'cancelled'], true) || ($to === 'archived' && ! in_array($p->status, self::CLOSED, true)));
        $q = fn () => DB::table('project_assignments')->where('company_id', $p->company_id)->where('project_id', $p->id);
        $plan = ['action' => $action, 'from_status' => $p->status, 'to_status' => $to, 'effective_on' => $today, 'ending_assignment_ids' => [], 'cancelling_assignment_ids' => [], 'open_children' => [], 'restorable' => [], 'ineligible' => [], 'ineligible_reasons' => []];
        if ($closing) {
            // Naturally expired rows (end date already passed) are not part of the closure: they keep their own history and are never restorable.
            $live = $q()->where('status', 'active')->where(fn ($x) => $x->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->get(['id', 'starts_on']);
            foreach ($live as $a) {
                $plan[$a->starts_on > $today ? 'cancelling_assignment_ids' : 'ending_assignment_ids'][] = $a->id;
            }
            sort($plan['ending_assignment_ids']);
            sort($plan['cancelling_assignment_ids']);
            $plan['open_children'] = [
                'subprojects' => DB::table('project_subprojects')->where('company_id', $p->company_id)->where('project_id', $p->id)->whereIn('status', ['planned', 'active', 'on_hold'])->orderBy('id')->pluck('id')->all(),
                'phases' => DB::table('project_phases')->where('company_id', $p->company_id)->where('project_id', $p->id)->whereIn('status', ['planned', 'active', 'on_hold'])->orderBy('id')->pluck('id')->all(),
            ];
            // Phases are discontinued in the product: an open phase never needs a decision of its own, it closes with the project (completed or cancelled like the project).
            $plan['children_decision_required'] = (bool) $plan['open_children']['subprojects'];
        }
        if ($action === 'reopen') {
            $last = DB::table('project_transitions')->where('company_id', $p->company_id)->where('project_id', $p->id)->whereNull('scope_type')->where('action', '!=', 'unarchive')->whereIn('to_status', ['completed', 'cancelled'])->orderByDesc('id')->first();
            // Only assignments ended by THIS closure event (matched by event id, never by timestamp) are candidates. Expired, manually ended and earlier-cycle rows are not.
            $rows = $last ? $q()->where('status', 'ended')->where('end_cause', 'project_closed')->where('end_event_id', $last->id)->orderBy('id')->get() : collect();
            foreach ($rows as $a) {
                $problem = app(ProjectStaffingService::class)->restoreProblem($actor, $p, $a, $today);
                $plan[$problem === null ? 'restorable' : 'ineligible'][] = $a->id;
                if ($problem !== null) {
                    $plan['ineligible_reasons'][$a->id] = $problem;
                }
            }
        }
        $plan['version'] = sha1(json_encode(['project-transition', $action, $p->status, $to, $p->getAttributes(), $plan['ending_assignment_ids'], $plan['cancelling_assignment_ids'], $plan['open_children'], $plan['restorable'], $plan['ineligible'], $today, $actor->id]));

        return $plan;
    }

    private function authorizeTransition(User $actor, Project $p, string $action): void
    {
        $perm = $action === 'archive' || $action === 'unarchive' ? 'projects.archive' : 'projects.status';
        $today = self::today($actor->company_id);
        $ok = $perm === 'projects.archive' ? PermissionResolver::has($actor, 'projects.archive') : $this->access->can($actor, 'projects.status', $p->id, $today);
        if (! $ok) {
            $see = $this->access->canSee($actor, $p->id, $today);
            throw self::deny($see ? 403 : 404, $see ? 'forbidden' : 'not_found');
        }
    }

    public function previewTransition(User $actor, int $id, string $action, array $o = []): array
    {
        return DB::transaction(function () use ($actor, $id, $action, $o) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $id);
            $this->authorizeTransition($actor, $p, $action);

            return $this->plan($actor, $p, $action, $o);
        });
    }

    public function confirmTransition(User $actor, int $id, string $action, array $o): Project
    {
        return DB::transaction(function () use ($actor, $id, $action, $o) {
            $actor = $this->begin($actor);
            $p = $this->project($actor, $id);
            $this->authorizeTransition($actor, $p, $action);
            $this->confirmed($o['confirm'] ?? null);
            $reason = $this->reason($o['reason'] ?? null);
            $plan = $this->plan($actor, $p, $action, $o);
            if (($o['version'] ?? null) !== $plan['version']) {
                throw self::deny(409, 'preview_stale');
            }
            $decision = $o['children_decision'] ?? null;
            if (($plan['children_decision_required'] ?? false) && ! in_array($decision, ['complete', 'cancel'], true)) {
                throw ValidationException::withMessages(['children_decision' => [__('projects.children_decision_required')]]);
            }
            $before = $this->psnap($p);
            $today = $plan['effective_on'];
            $to = $plan['to_status'];
            $summary = ['ended' => 0, 'cancelled' => 0, 'restored' => 0, 'children' => 0, 'ineligible_not_restored' => count($plan['ineligible'])];
            $cycle = (int) DB::table('project_transitions')->where('company_id', $p->company_id)->where('project_id', $p->id)->whereNull('scope_type')->max('cycle');
            $closing = $action !== 'unarchive' && (in_array($to, ['completed', 'cancelled'], true) || ($to === 'archived' && ! in_array($p->status, self::CLOSED, true)));
            if ($action === 'reopen') {
                $cycle++;
            }
            // The lifecycle event row exists BEFORE the assignments it ends, so each of them can point at its exact event.
            $eventId = DB::table('project_transitions')->insertGetId(['company_id' => $p->company_id, 'project_id' => $p->id, 'action' => $action, 'from_status' => $plan['from_status'], 'to_status' => $to,
                'effective_on' => $today, 'cycle' => max($cycle, 1), 'actor_id' => $actor->id, 'reason' => $reason, 'summary' => null, 'created_at' => now(), 'updated_at' => now()]);
            if ($closing) {
                $summary = array_merge($summary, $this->closeStaffing($actor, $p, $plan, $reason, $decision, $eventId));
            }
            if ($action === 'reopen') {
                $summary['restored'] = $this->restore($actor, $p, $plan, $o['restore_assignment_ids'] ?? [], $today);
            }
            $p->forceFill(['status' => $to, 'is_active' => self::mirror($to)]);
            if ($action === 'unarchive') {
                // Archiving and unarchiving never touch the completion date or the closure cycle.
            } elseif ($to === 'completed' || $to === 'cancelled') {
                $p->actual_end_date = $today;
            } elseif ($action === 'reopen') {
                $p->actual_end_date = null;
            }
            $p->save();
            DB::table('project_transitions')->where('id', $eventId)->update(['summary' => json_encode($summary)]);
            $this->auditOrFail($action === 'reopen' ? 'project.reopened' : 'project.transitioned', $p, $before, $this->psnap($p) + ['summary' => $summary], $actor, $reason);

            return $p;
        });
    }

    private function closeStaffing(User $actor, Project $p, array $plan, ?string $reason, ?string $decision, int $eventId): array
    {
        $today = $plan['effective_on'];
        $out = ['ended' => 0, 'cancelled' => 0, 'children' => 0];
        $decision = $decision ?? ($plan['to_status'] === 'completed' ? 'complete' : 'cancel');
        // Open phases and subprojects close through their own scope events first, so their direct assignments can be restored from those events when a scope is reopened.
        // Assignments ended by a child closure are counted once here; the project-wide loop below only sees rows that are still active.
        $c = app(ProjectStructureService::class)->closeOpenChildren($actor, $p, $decision, $today, $reason, $eventId);
        $out['children'] += $c['children'];
        $out['ended'] += $c['ended'];
        $out['cancelled'] += $c['cancelled'];
        $rows = ProjectAssignment::query()->where('company_id', $p->company_id)->where('project_id', $p->id)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $a) {
            $b = $this->asnap($a);
            if ($a->ends_on !== null && $a->ends_on->toDateString() < $today) {
                // Natural expiry is not a closure: record it as such and keep its own end date.
                $a->forceFill(['status' => 'ended', 'end_cause' => 'expired', 'ended_at' => now()])->save();
                $this->auditOrFail('project.assignment.ended', $a, $b, $this->asnap($a) + ['cause' => 'expired'], $actor, null);

                continue;
            }
            if ($a->starts_on->toDateString() > $today) {
                $a->forceFill(['status' => 'cancelled', 'end_cause' => 'project_closed', 'end_event_id' => $eventId, 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => now()])->save();
                $out['cancelled']++;
            } else {
                $a->forceFill(['status' => 'ended', 'ends_on' => $today, 'end_cause' => 'project_closed', 'end_event_id' => $eventId, 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => now()])->save();
                $out['ended']++;
            }
            $this->auditOrFail('project.assignment.ended', $a, $b, $this->asnap($a) + ['cause' => 'project_closed', 'event_id' => $eventId], $actor, $reason);
        }

        return $out;
    }

    /** Restoration goes through the full staffing authorization and validation (see ProjectStaffingService::restoreOne); a status permission alone never recreates a management seat. */
    private function restore(User $actor, Project $p, array $plan, array $requested, string $today): int
    {
        $n = 0;
        foreach (array_values(array_unique(array_map('intval', $requested))) as $id) {
            if (! in_array($id, $plan['restorable'], true)) {
                throw ValidationException::withMessages(['restore_assignment_ids' => [__('projects.restore_not_possible')]]);
            }
            app(ProjectStaffingService::class)->restoreOne($actor, $p, $id, $today);
            $n++;
        }

        return $n;
    }

    public function asnap(ProjectAssignment $a): array
    {
        return [
            'project_id' => $a->project_id, 'employee_id' => $a->employee_id, 'project_role_id' => $a->project_role_id, 'role_class' => $a->role_class, 'scope_type' => $a->scope_type,
            'subproject_id' => $a->subproject_id, 'phase_id' => $a->phase_id, 'starts_on' => $a->starts_on?->toDateString(), 'ends_on' => $a->ends_on?->toDateString(), 'status' => $a->status, 'end_cause' => $a->end_cause,
        ];
    }

    // ---- deletion (unused drafts only) ----

    /** @return array{deletable:bool, blockers:list<string>, version:string} */
    private function removalPlan(Project $p): array
    {
        $b = [];
        if ($p->status !== 'draft') {
            $b[] = 'not_draft';
        }
        $c = fn (string $t) => DB::table($t)->where('company_id', $p->company_id)->where('project_id', $p->id)->exists();
        // Empty subprojects (and any hidden phase rows) belong to the unused draft; they do not block its removal. Assignments and history do.
        foreach (['project_assignments' => 'has_assignments', 'project_transitions' => 'has_history'] as $t => $k) {
            if ($c($t)) {
                $b[] = $k;
            }
        }
        if (DB::table('leave_requests')->where('project_id', $p->id)->exists()) {
            $b[] = 'has_leave_requests';
        }
        if (DB::table('employee_projects')->where('project_id', $p->id)->exists()) {
            $b[] = 'has_legacy_assignments';
        }

        return ['deletable' => ! $b, 'blockers' => $b, 'version' => sha1(json_encode(['project-removal', $p->getAttributes(), $b]))];
    }

    public function previewRemoval(User $actor, int $id): array
    {
        return DB::transaction(function () use ($actor, $id) {
            $actor = $this->begin($actor);
            $this->requirePerm($actor, 'projects.delete');

            return $this->removalPlan($this->project($actor, $id));
        });
    }

    public function confirmRemoval(User $actor, int $id, array $o): void
    {
        DB::transaction(function () use ($actor, $id, $o) {
            $actor = $this->begin($actor);
            $this->requirePerm($actor, 'projects.delete');
            $p = $this->project($actor, $id);
            $this->confirmed($o['confirm'] ?? null);
            $plan = $this->removalPlan($p);
            if (! isset($o['version']) || ! is_string($o['version']) || $o['version'] === '') {
                throw ValidationException::withMessages(['version' => [__('projects.preview_version_required')]]);
            }
            if ($o['version'] !== $plan['version']) {
                throw self::deny(409, 'preview_stale');
            }
            if (! $plan['deletable']) {
                throw self::deny(409, 'project_not_deletable', ['blockers' => implode(',', $plan['blockers'])]);
            }
            $before = $this->psnap($p);
            $p->delete(); // soft delete: the tombstone keeps the code reserved
            $this->auditOrFail('project.removed', $p, $before, ['removed' => true], $actor, $this->reason($o['reason'] ?? null));
        });
    }

    /** Ends current project assignments when employment ends. Runs inside the caller's transaction (company then employee lock already held). */
    public function endForEmployee(User $actor, Employee $employee, string $cause, string $date, ?string $reason): int
    {
        $ids = ProjectAssignment::query()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('status', 'active')->orderBy('project_id')->orderBy('id')->lockForUpdate()->get();
        $n = 0;
        foreach ($ids as $a) {
            $b = $this->asnap($a);
            if ($a->ends_on !== null && $a->ends_on->toDateString() < $date) {
                // Natural expiry is history, not a consequence of the employee event: keep its own end date and record it as expired.
                $a->forceFill(['status' => 'ended', 'end_cause' => 'expired', 'ended_at' => now()])->save();
                $this->auditOrFail('project.assignment.ended', $a, $b, $this->asnap($a) + ['cause' => 'expired'], $actor, null);

                continue;
            }
            if ($a->starts_on->toDateString() > $date) {
                $a->forceFill(['status' => 'cancelled', 'end_cause' => $cause, 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => now()])->save();
            } else {
                $end = ($a->ends_on !== null && $a->ends_on->toDateString() < $date) ? $a->ends_on->toDateString() : $date;
                $a->forceFill(['status' => 'ended', 'ends_on' => $end, 'end_cause' => $cause, 'end_reason' => $reason, 'ended_by' => $actor->id, 'ended_at' => now()])->save();
            }
            $this->auditOrFail('project.assignment.ended', $a, $b, $this->asnap($a) + ['cause' => $cause], $actor, $reason);
            $n++;
        }

        return $n;
    }
}
