<?php

namespace App\Console\Commands;

use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\Company;
use App\Models\Employee;
use App\Organization\OrgService;
use App\Services\Leave\BalanceAccountingService;
use App\Services\Leave\BalanceCutoverService;
use App\Services\Leave\SickLeaveService;
use App\Services\Permissions\RamadanCalendarService;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessBalanceEntitlements extends Command
{
    protected $signature = 'balances:process-due {--company=* : Explicit tenant IDs, otherwise only tenants with applied balance policies} {--as-of= : Tenant-local date, never in the future} {--dry-run : Roll back every previewed employee}';

    protected $description = 'Issue only due covered segments and close missed calendar years without duplicate grants.';

    public function handle(BalanceAccountingService $accounting, TenantContext $context): int
    {
        $previous = $context->get();
        $failed = 0;
        $processed = 0;
        $companies = Company::withoutGlobalScopes()->where('is_active', true)->whereIn('id', BalancePolicy::withoutGlobalScopes()->whereNull('cancelled_at')->select('company_id'))
            ->when($this->option('company'), fn ($q) => $q->whereIn('id', $this->option('company')))->get();
        try {
            foreach ($companies as $company) {
                $context->set($company);
                $today = OrgService::today($company->id);
                $date = $this->option('as-of') ?: $today;
                if (validator(['date' => $date], ['date' => ['date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.$today]])->fails()) {
                    $failed++;
                    $this->error("Invalid or future date for tenant {$company->id}.");

                    continue;
                }
                // D08: remind HR while the current or next Ramadan window is missing or still tentative. Read-only for balances.
                if (($todayPolicy = app(BalancePolicyService::class)->resolve($company->id, $today)) && ! $this->option('dry-run')) {
                    app(RamadanCalendarService::class)->raiseReadiness($company->id, $todayPolicy->rules, $today);
                }
                $firstPolicy = BalancePolicy::where('company_id', $company->id)->whereNull('cancelled_at')->min('effective_from');
                // D04: every employee is processed. A tenant-configured non-earning status only stops new grants; carryover and
                // settlement of closed years continue, and a terminated employee's history is still completed.
                // D16: nothing runs automatically for a tenant whose cutover has not been reviewed and activated.
                if (! app(BalanceCutoverService::class)->cutover($company->id)) {
                    $this->line("Tenant {$company->id}: cutover not activated; automatic accounting skipped.");

                    continue;
                }
                Employee::where('company_id', $company->id)->orderBy('id')->chunkById(100, function ($employees) use ($accounting, $date, $firstPolicy, &$failed, &$processed) {
                    foreach ($employees as $employee) {
                        $level = DB::transactionLevel();
                        try {
                            if (! $employee->hire_date) {
                                BalanceReviewItem::raise($employee->company_id, 'entitlement_job_hire_date_missing', "nightly:{$employee->id}:hire-date", ['step' => 'hire_date'], $employee->id);
                                $failed++;

                                continue;
                            }
                            // D16: uncovered adopted employees are never granted automatically; each is an actionable item until opening coverage exists.
                            $cutover = app(BalanceCutoverService::class);
                            if (($coverageYear = $cutover->firstAutomaticYear($employee->company_id, $employee)) === null) {
                                $cutover->raisePending($employee);
                                $this->line("Employee {$employee->id}: opening coverage pending; skipped.");

                                continue;
                            }
                            DB::beginTransaction();
                            $firstYear = max((int) substr($firstPolicy, 0, 4), $employee->hire_date->year, $coverageYear);
                            $lastYear = (int) substr($date, 0, 4);
                            $carryBlocked = false;
                            $problems = 0;
                            for ($year = $firstYear; $year <= $lastYear; $year++) {
                                // F5: each dependent step is its own savepoint, so one failing step blocks only what depends on it.
                                // D04/F7: eligibility comes from effective-dated status intervals inside grantDue, never from the current status.
                                $problems += $this->isolated($employee, $year, 'grant', fn () => $accounting->grantDue($employee, $year < $lastYear ? "$year-12-31" : $date)) ? 0 : 1;
                                if ($year < $lastYear && ! $carryBlocked) {
                                    $ok = $this->isolated($employee, $year, 'carryover', fn () => $accounting->carryover($employee, $year));
                                    $carryBlocked = ! $ok;
                                    $problems += $ok ? 0 : 1;
                                }
                            }
                            $this->option('dry-run') ? DB::rollBack() : DB::commit();
                            $problems ? $failed++ : $processed++;
                        } catch (\Throwable $e) {
                            if (DB::transactionLevel() > $level) {
                                DB::rollBack($level);
                            }
                            $failed++;
                            $this->error("Employee {$employee->id} requires reviewed reconciliation (".$e::class.').');
                        }
                    }
                });
            }
        } finally {
            $context->set($previous);
        }
        $this->info("Processed: $processed; unresolved: $failed; preview: ".($this->option('dry-run') ? 'yes' : 'no'));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Run one step in a savepoint. A failure leaves a deduplicated, private-detail-free review item and reports false. */
    private function isolated(Employee $employee, int $year, string $step, \Closure $work): bool
    {
        try {
            DB::transaction($work);

            return true;
        } catch (\Throwable $e) {
            if ($step === 'carryover') {
                // The rolled-back step may have discovered an imported sick-settlement discrepancy; keep its actionable item.
                app(SickLeaveService::class)->recordLegacyCorrectionItem($employee, $year);
            }
            BalanceReviewItem::raise($employee->company_id, 'entitlement_job_step_failed', "nightly:{$employee->id}:$year:$step", ['step' => $step, 'year' => $year, 'error' => $e::class], $employee->id, $year);
            $this->error("Employee {$employee->id} year $year $step needs review (".$e::class.').');

            return false;
        }
    }
}
