<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Projects\ProjectService;
use App\Projects\ProjectStructureService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cutover of legacy projects (status NULL) to the Phase 3.5 lifecycle. Dry run by default; nothing is written without --apply.
 *
 * ONE rule set: the dry run and the apply both call plan() with the same options, so the dry-run report is exactly what apply will do.
 * Apply locks every affected tenant row (in id order) and the legacy project rows, then recomputes the plan under those locks before writing,
 * so a change made between the dry run and the apply is picked up, never silently skipped or double-applied. Run it in a maintenance window.
 *
 * No date is invented: --cutover is the explicit, operator-chosen start of every converted membership, must be a real calendar date, and actual_end_date stays empty.
 * Active legacy projects become "active". Inactive ones need an explicit --inactive-status. Unresolved legacy records are counted by reason and never converted.
 * project_engineer_id, employee_projects and leave requests are never changed or deleted.
 */
class ProjectBackfillLegacy extends Command
{
    protected $signature = 'projects:backfill-legacy {--apply : Write the changes (default is a dry run)} {--cutover= : Start date (YYYY-MM-DD) for converted memberships} {--inactive-status= : draft|on_hold|completed|cancelled|archived for legacy projects with is_active=false} {--company= : Limit to one company id}';

    protected $description = 'Dry-run or apply the legacy project cutover (status, member assignments). Per environment; review the dry-run output first, apply inside a maintenance window.';

    private static function realDate(?string $d): bool
    {
        if ($d === null || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @return array{projects: list<object>, final: array<int, ?string>, create: list<array<string, mixed>>, unresolved: array<string, int>, inactive: int} */
    private function plan(?string $cut, ?string $inactive, ?int $company): array
    {
        $projects = DB::table('projects')->whereNull('deleted_at')->whereNull('status')->when($company, fn ($q) => $q->where('company_id', $company))->orderBy('company_id')->orderBy('id')->get();
        $final = [];
        $unresolved = [];
        $bump = function (string $k) use (&$unresolved) {
            $unresolved[$k] = ($unresolved[$k] ?? 0) + 1;
        };
        foreach ($projects as $p) {
            $final[$p->id] = $p->is_active ? 'active' : $inactive;
        }
        $create = [];
        $members = DB::table('employee_projects as m')->join('projects as p', 'p.id', '=', 'm.project_id')->whereNull('p.deleted_at')->whereNull('p.status')
            ->when($company, fn ($q) => $q->where('p.company_id', $company))->orderBy('m.company_id')->orderBy('m.id')->get(['m.id', 'm.company_id', 'm.project_id', 'm.employee_id', 'm.is_active', 'p.company_id as p_company', 'p.start_date']);
        foreach ($members as $m) {
            $st = $final[$m->project_id] ?? null;
            if (! $m->is_active) {
                $bump('inactive_membership');
            } elseif ((int) $m->company_id !== (int) $m->p_company) {
                $bump('cross_tenant_membership');
            } elseif (! ($e = DB::table('employees')->where('id', $m->employee_id)->first()) || (int) $e->company_id !== (int) $m->company_id || $e->deleted_at !== null) {
                $bump('employee_missing_or_other_tenant');
            } elseif (! in_array($e->employment_status, ['active', 'on_leave'], true)) {
                $bump('employee_not_eligible');
            } elseif ($st === null) {
                $bump('project_status_undecided');
            } elseif (! in_array($st, ['active', 'draft'], true)) {
                $bump('project_not_open_for_staffing');
            } elseif (DB::table('project_assignments')->where('legacy_employee_project_id', $m->id)->exists()) {
                $bump('already_converted');
            } elseif ($cut !== null && $m->start_date !== null && $cut < substr((string) $m->start_date, 0, 10)) {
                $bump('cutover_before_project_start');
            } else {
                $create[] = ['id' => $m->id, 'company_id' => $m->company_id, 'project_id' => $m->project_id, 'employee_id' => $m->employee_id];
            }
        }
        ksort($unresolved);

        return ['projects' => $projects->all(), 'final' => $final, 'create' => $create, 'unresolved' => $unresolved, 'inactive' => $projects->where('is_active', false)->count()];
    }

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $cut = $this->option('cutover');
        $inactive = $this->option('inactive-status');
        $company = $this->option('company') !== null ? (int) $this->option('company') : null;
        if ($cut !== null && ! self::realDate((string) $cut)) {
            $this->error('--cutover must be a real calendar date in the form YYYY-MM-DD.');

            return self::FAILURE;
        }
        if ($inactive !== null && ! in_array($inactive, ['draft', 'on_hold', 'completed', 'cancelled', 'archived'], true)) {
            $this->error('--inactive-status must be one of draft, on_hold, completed, cancelled, archived.');

            return self::FAILURE;
        }
        $report = fn (array $pl, string $mode) => ['mode' => $mode, 'legacy_projects' => count($pl['projects']), 'to_active' => count(array_filter($pl['projects'], fn ($p) => $p->is_active)), 'inactive' => $pl['inactive'],
            'memberships_to_convert' => count($pl['create']), 'unresolved' => $pl['unresolved'], 'engineer_references_untouched' => collect($pl['projects'])->whereNotNull('project_engineer_id')->count()];
        $first = $this->plan($cut, $inactive, $company);
        if (! $apply) {
            $this->line(json_encode($report($first, 'dry-run')));

            return self::SUCCESS;
        }
        if ($cut === null || ($first['inactive'] > 0 && $inactive === null)) {
            $this->line(json_encode($report($first, 'apply') + ['error' => 'apply needs --cutover and, when inactive legacy projects exist, --inactive-status']));

            return self::FAILURE;
        }
        $done = DB::transaction(function () use ($cut, $inactive, $company) {
            // Lock protocol: tenant rows in id order first (the same first lock every project operation takes), then the legacy projects, then recompute and write.
            $ids = DB::table('projects')->whereNull('deleted_at')->whereNull('status')->when($company, fn ($q) => $q->where('company_id', $company))->distinct()->orderBy('company_id')->pluck('company_id');
            foreach ($ids as $cid) {
                Company::withoutGlobalScopes()->whereKey($cid)->lockForUpdate()->first();
            }
            DB::table('projects')->whereNull('deleted_at')->whereNull('status')->when($company, fn ($q) => $q->where('company_id', $company))->orderBy('id')->lockForUpdate()->get(['id']);
            $pl = $this->plan($cut, $inactive, $company);
            $n = ['projects' => 0, 'assignments' => 0];
            foreach ($pl['projects'] as $p) {
                $status = $pl['final'][$p->id];
                ProjectStructureService::ensureDefaults((int) $p->company_id);
                DB::table('projects')->where('id', $p->id)->update(['status' => $status, 'is_active' => ProjectService::mirror($status), 'updated_at' => now()]);
                DB::table('project_transitions')->insert(['company_id' => $p->company_id, 'project_id' => $p->id, 'action' => 'legacy_backfill', 'from_status' => null, 'to_status' => $status, 'effective_on' => $cut, 'cycle' => 1,
                    'summary' => json_encode(['source' => 'legacy', 'is_active_before' => (bool) $p->is_active]), 'created_at' => now(), 'updated_at' => now()]);
                $n['projects']++;
            }
            foreach ($pl['create'] as $m) {
                $role = DB::table('project_roles')->where('company_id', $m['company_id'])->where('code', 'member')->first();
                DB::table('project_assignments')->insert(['uuid' => (string) Str::uuid(), 'company_id' => $m['company_id'], 'project_id' => $m['project_id'], 'employee_id' => $m['employee_id'],
                    'project_role_id' => $role->id, 'role_class' => 'member', 'scope_type' => 'project', 'starts_on' => $cut, 'status' => 'active', 'source' => 'legacy', 'legacy_employee_project_id' => $m['id'], 'created_at' => now(), 'updated_at' => now()]);
                $n['assignments']++;
            }

            return ['plan' => $pl, 'written' => $n];
        });
        $this->line(json_encode($report($done['plan'], 'apply') + ['applied' => $done['written']]));

        return self::SUCCESS;
    }
}
