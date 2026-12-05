<?php

namespace App\Console\Commands;

use App\Models\BalancePolicy;
use App\Models\Company;
use App\Models\LeaveType;
use App\Models\User;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use App\WorkPolicies\WorkPolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MisrconsultSetup extends Command
{
    protected $signature = 'misrconsult:setup {company : Explicit tenant ID} {actor : Authorized tenant user ID}
        {--from= : Date for the balance preset when none exists} {--reason= : Approval reference for this setup}
        {--retrospective : Allow historical balance initialization} {--confirm : Apply the reviewed setup}
        {--schedule-from= : Standard schedule start date} {--replace-default : End the previous default on the day before the new start}
        {--configuration= : JSON with approved schedule, work policy and Ramadan inputs} {--executive-position= : Reviewed tenant executive position ID}';

    protected $description = 'Preview or prepare missing Misrconsult configuration while preserving existing tenant policies';

    public function handle(BalancePolicyService $balances, WorkPolicyService $work, AuditLogger $audit, TenantContext $context): int
    {
        $previous = $context->get();
        $level = DB::transactionLevel();
        $confirm = (bool) $this->option('confirm');
        try {
            $reason = trim((string) $this->option('reason'));
            abort_unless(mb_strlen($reason) >= 5 && mb_strlen($reason) <= 500, 422, 'Supply a reviewed setup reason of 5–500 characters.');
            $input = $this->configuration();
            $company = Company::withoutGlobalScopes()->findOrFail($this->argument('company'));
            $context->set($company);
            DB::beginTransaction();
            $actor = User::where('company_id', $company->id)->findOrFail($this->argument('actor'));
            $actor = $balances->authorize($actor, 'balances.policies.manage', true);
            foreach (['work_policies.manage', 'leave_types.manage', 'approval_routes.manage'] as $ability) {
                abort_unless(PermissionResolver::has($actor, $ability), 403, 'The setup actor requires '.$ability.'.');
            }
            $changes = [];
            if (BalancePolicy::where('company_id', $company->id)->exists()) {
                $this->line('Balance policies and existing presets preserved. Use the reviewed policy correction workflow for changes.');
            } else {
                abort_unless($this->option('from'), 422, 'Specify the reviewed balance policy effective date with --from.');
                $status = $this->call('balances:initialize', ['company' => $company->id, 'actor' => $actor->id, '--preset' => 'misrconsult',
                    '--from' => $this->option('from'), '--reason' => $reason, '--retrospective' => $this->option('retrospective'), '--confirm' => true]);
                abort_unless($status === 0, 409, 'The existing balance initializer refused this setup.');
                $changes[] = 'balance policy';
            }

            foreach (['ANNUAL' => 'Annual leave', 'CASUAL' => 'Casual leave', 'SICK' => 'Sick leave'] as $category => $name) {
                if (LeaveType::where('company_id', $company->id)->where(fn ($query) => $query->accountingCategory($category)->orWhere('code', $category))->exists()) {
                    $this->line($name.' already exists. Preserved.');

                    continue;
                }
                $leave = LeaveType::create(['name' => $name, 'code' => $category, 'accounting_category' => $category,
                    'is_active' => true, 'is_paid' => true, 'deducts_from_annual_balance' => $category !== 'SICK']);
                $audit->record('create_leave_type', $leave, null, $leave->toArray(), $actor, $reason);
                $changes[] = $name;
            }

            $this->standardSchedule($actor, $work, $input['schedule'] ?? [], $reason, $changes);
            $families = ['lateness' => 'lateness_policies', 'overtime' => 'overtime_policies',
                'midday' => 'midday_departure_policies', 'hourly' => 'hourly_policies'];
            foreach ($families as $key => $table) {
                if (DB::table($table)->where('company_id', $company->id)->exists()) {
                    $this->line($key.(isset($input[$key]) ? ': existing versions conflict with bulk initialization; preserved for explicit review.' : ': existing versions preserved.'));
                } elseif (isset($input[$key])) {
                    $values = ['reason' => $reason] + $input[$key];
                    $work->savePolicyVersion($actor, $key, $values);
                    $changes[] = $key;
                } else {
                    $this->warn($key.': missing approved configuration.');
                }
            }
            $this->line('Employee-specific assignments and pay basis are preserved. The existing default schedule applies where there is no individual assignment.');

            foreach ($input['ramadan'] ?? [] as $window) {
                $existing = DB::table('company_holidays')->where('company_id', $company->id)->where('kind', 'ramadan')->whereNull('deleted_at')
                    ->where('is_active', true)->where('start_date', '<=', $window['end_date'])->where('end_date', '>=', $window['start_date'])->first();
                if ($existing) {
                    $this->line('Ramadan '.substr($window['start_date'], 0, 4).': existing overlapping window preserved.');
                } else {
                    $work->saveHoliday($actor, null, ['kind' => 'ramadan', 'reason' => $reason] + $window);
                    $changes[] = 'Ramadan '.substr($window['start_date'], 0, 4);
                }
                if ($existing && ($existing->start_date !== $window['start_date'] || $existing->end_date !== $window['end_date'])) {
                    $this->warn('The seasonal schedule was not created because the existing calendar dates differ.');

                    continue;
                }
                $seasonal = DB::table('work_schedules')->where('company_id', $company->id)->where('kind', 'temporary')->where('is_active', true)
                    ->where('effective_from', '<=', $window['end_date'])->where('effective_to', '>=', $window['start_date'])->exists();
                if ($seasonal) {
                    $this->line('Existing seasonal schedule overlaps this calendar window. Preserved.');
                } else {
                    $work->saveSchedule($actor, null, ['effective_from' => $window['start_date'], 'effective_to' => $window['end_date'],
                        'reason' => $reason] + config('misrconsult_work.ramadan'));
                    $changes[] = 'seasonal schedule '.substr($window['start_date'], 0, 4);
                }
            }
            $this->line(json_encode(['ramadan_readiness' => $work->ramadanReadiness($actor)], JSON_THROW_ON_ERROR));
            $this->warn('Review reliable Ramadan dates for each relevant year before production.');

            $executive = $this->option('executive-position');
            if ($executive !== null) {
                abort_unless(DB::table('org_positions')->where('company_id', $company->id)->where('id', $executive)->where('status', 'active')->exists(), 422,
                    'The reviewed executive position must belong to this company and be active.');
            }
            $routes = ['--company' => $company->id, '--executive-position' => $executive, '--dry-run' => ! $confirm];
            abort_unless($this->call('approvals:initialize', $routes) === 0, 409, 'The approval initializer refused this setup.');

            $this->line(($confirm ? 'Applied: ' : 'Preview, would apply: ').($changes ? implode(', ', $changes) : 'no new work or balance records'));
            $confirm ? DB::commit() : DB::rollBack($level);

            return self::SUCCESS;
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->error($field.' — '.implode(' ', $messages));
            }
        } catch (HttpExceptionInterface $e) {
            $this->error($e->getMessage() ?: 'The tenant or actor is not authorized for this setup.');
        } catch (\Throwable $e) {
            report($e);
            $this->error('Setup failed. Check the local application log for details.');
        } finally {
            if (DB::transactionLevel() > $level) {
                DB::rollBack($level);
            }
            $previous ? $context->set($previous) : $context->clear();
        }

        return self::FAILURE;
    }

    private function configuration(): array
    {
        if (! $path = $this->option('configuration')) {
            return [];
        }
        abort_unless(is_readable($path), 422, 'The approved configuration file is not readable.');

        return validator(['configuration' => json_decode(file_get_contents($path), true)], [
            'configuration' => 'array:schedule,lateness,overtime,midday,hourly,ramadan',
            'configuration.schedule' => 'sometimes|array', 'configuration.lateness' => 'sometimes|array',
            'configuration.overtime' => 'sometimes|array', 'configuration.midday' => 'sometimes|array',
            'configuration.hourly' => 'sometimes|array', 'configuration.ramadan' => 'sometimes|array',
            'configuration.ramadan.*' => 'array:name,name_ar,start_date,end_date,confirmation_status',
            'configuration.ramadan.*.start_date' => 'required|date_format:Y-m-d', 'configuration.ramadan.*.end_date' => 'required|date_format:Y-m-d',
        ])->validate()['configuration'];
    }

    private function standardSchedule(User $actor, WorkPolicyService $work, array $override, string $reason, array &$changes): void
    {
        $today = WorkPolicyService::today($actor->company_id);
        $from = $this->option('schedule-from') ?? $override['effective_from'] ?? $today;
        validator(['from' => $from], ['from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today]])->validate();
        $values = ['effective_from' => $from, 'reason' => $reason, 'kind' => 'standard', 'is_default' => true] + $override + config('misrconsult_work.standard');
        $overlaps = DB::table('work_schedules')->where('company_id', $actor->company_id)->where('kind', 'standard')->where('is_default', true)
            ->where('is_active', true)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))->orderBy('effective_from')->get();
        $existing = $overlaps->first();
        if ($existing && $existing->effective_from === $from && $existing->start_time === $values['start_time']
            && $existing->earliest_start_time === $values['earliest_start_time'] && $existing->attendance_type === $values['attendance_type']
            && (int) $existing->daily_minutes === (int) $values['daily_minutes'] && (int) $existing->break_minutes === (int) $values['break_minutes']
            && json_decode($existing->working_days, true) === $values['working_days'] && $existing->effective_to === ($values['effective_to'] ?? null)) {
            $this->line('The reviewed standard schedule already exists. Preserved.');

            return;
        }
        if ($existing && ! $this->option('replace-default')) {
            $this->warn('Existing default schedule preserved. To review a prospective replacement, supply an explicit --schedule-from and --replace-default.');

            return;
        }
        if ($existing) {
            abort_unless($this->option('schedule-from') && $from > $today && $overlaps->count() === 1 && $existing->effective_from < $from, 409,
                'A replacement needs an explicit future date and one predecessor covering that date. Review overlapping default schedules first.');
            $end = CarbonImmutable::parse($from)->subDay()->toDateString();
            $work->saveSchedule($actor, $existing->id, ['effective_to' => $end, 'reason' => $reason]);
            $this->line('Previous default schedule retained through '.$end.'.');
        }
        $work->saveSchedule($actor, null, $values);
        $changes[] = 'standard work schedule from '.$from;
    }
}
