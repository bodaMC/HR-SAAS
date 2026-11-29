<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProjectLegacyPreflight extends Command
{
    protected $signature = 'projects:legacy-preflight';

    protected $description = 'Report aggregate legacy project migration risks without changing any records.';

    public function handle(): int
    {
        $projects = DB::table('projects');
        $memberships = DB::table('employee_projects');
        $leaves = DB::table('leave_requests')->whereNotNull('project_id');

        $review = [
            'inactive_unarchived_projects' => (clone $projects)->whereNull('deleted_at')->where('is_active', false)->count(),
            'memberships_without_effective_dates' => $memberships->count(),
            'unmatched_membership_links' => (clone $memberships)
                ->leftJoin('projects as p', fn ($join) => $join->on('p.id', '=', 'employee_projects.project_id')->on('p.company_id', '=', 'employee_projects.company_id'))
                ->leftJoin('employees as e', fn ($join) => $join->on('e.id', '=', 'employee_projects.employee_id')->on('e.company_id', '=', 'employee_projects.company_id'))
                ->where(fn ($q) => $q->whereNull('p.id')->orWhereNull('e.id'))->count(),
            'unmatched_engineer_links' => (clone $projects)->whereNotNull('project_engineer_id')
                ->leftJoin('employees as e', fn ($join) => $join->on('e.id', '=', 'projects.project_engineer_id')->on('e.company_id', '=', 'projects.company_id'))
                ->whereNull('e.id')->count(),
            'unmatched_leave_project_links' => (clone $leaves)
                ->leftJoin('projects as p', fn ($join) => $join->on('p.id', '=', 'leave_requests.project_id')->on('p.company_id', '=', 'leave_requests.company_id'))
                ->whereNull('p.id')->count(),
        ];

        $this->line(json_encode([
            'projects' => $projects->count(),
            'soft_deleted_projects' => (clone $projects)->whereNotNull('deleted_at')->count(),
            'legacy_engineer_references' => (clone $projects)->whereNotNull('project_engineer_id')->count(),
            'leave_project_references' => $leaves->count(),
            'review' => $review,
        ], JSON_THROW_ON_ERROR));

        return array_sum($review) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
