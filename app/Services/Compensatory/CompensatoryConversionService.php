<?php

namespace App\Services\Compensatory;

use App\Models\BalanceMovement;
use App\Models\Company;
use App\Models\CompanyWorkSchedule;
use App\Models\CompensatoryBalance;
use App\Models\CompensatoryConversion;
use App\Models\CompensatoryLog;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\User;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use App\WorkPolicies\BalancePolicyService;
use App\WorkPolicies\WorkPolicyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CompensatoryConversionService
{
    /**
     * UAT-09 (owner decision): how many hours of compensatory time one annual leave day costs.
     *
     * The tenant policy wins when it sets compensatory_conversion_minutes (Misrconsult: 540), so the ratio never drifts
     * with the schedule. A policy that does not set it keeps the previous behaviour: the effective scheduled workday,
     * and a caller-supplied override only when it matches that workday. Historical conversions are never recomputed.
     */
    public static function conversionHours(array $rules, float $effectiveWorkdayHours, ?float $requestedHours = null): float
    {
        if (isset($rules['compensatory_conversion_minutes'])) {
            $minutes = (int) $rules['compensatory_conversion_minutes'];
            abort_if($minutes < 1 || $minutes > 1440, 422, 'The configured compensatory conversion ratio must be between 1 and 1440 minutes.');

            return $minutes / 60;
        }
        abort_if($requestedHours !== null && abs($requestedHours - $effectiveWorkdayHours) > 0.000001, 422, 'Use the effective scheduled workday rather than an unreviewed conversion override.');

        return $effectiveWorkdayHours;
    }

    /**
     * Convert compensatory hours into an Annual Leave Day (manual HR action only).
     */
    public function convertHoursToLeaveDay(
        Employee $employee,
        int $year,
        User $actionedBy,
        ?float $customHoursThreshold = null,
        ?string $sourceKey = null,
        ?string $reason = null
    ): CompensatoryConversion {
        return DB::transaction(function () use ($employee, $year, $actionedBy, $customHoursThreshold, $sourceKey, $reason) {
            $this->lockSubject($employee);

            return $this->postDay($employee, $year, $actionedBy, OrgService::today($employee->company_id), $customHoursThreshold, $sourceKey, $reason);
        });
    }

    private function lockSubject(Employee $employee): void
    {
        // Follow the tenant → employee order used by policy, approvals and accounting writers.
        Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
        Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
        // Existing legacy catalogue and schedule rows can be edited without the tenant lock.
        LeaveType::withoutGlobalScopes()->where('company_id', $employee->company_id)->orderBy('id')->sharedLock()->get(['id']);
        CompanyWorkSchedule::withoutGlobalScopes()->where('company_id', $employee->company_id)->orderBy('id')->sharedLock()->get(['id']);
    }

    private function legacyWorkdayHours(Employee $employee): float
    {
        $schedule = $employee->company->activeWorkSchedule();

        return $schedule ? (float) $schedule->standard_daily_hours : 9.0;
    }

    private function postDay(
        Employee $employee,
        int $year,
        User $actionedBy,
        string $date,
        ?float $customHoursThreshold,
        ?string $sourceKey,
        ?string $reason,
        ?string $requestHash = null
    ): CompensatoryConversion {
        // Idempotency: the same source key returns the conversion it already made, policy or no policy.
        if ($sourceKey !== null) {
            $existing = CompensatoryConversion::where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)->where('source_key', $sourceKey)->first();
            if ($existing) {
                return $existing;
            }
        }
        $policies = app(BalancePolicyService::class);
        $policy = $policies->resolve($employee->company_id, $date);
        if ($policies->requiresPolicy($employee->company_id, $date)) {
            $policies->authorize($actionedBy, 'balances.manage', true);
            abort_unless($policy && $actionedBy->company_id === $employee->company_id, 409);
            validator(['source_key' => $sourceKey, 'reason' => $reason], ['source_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();
            if ($prior = BalanceMovement::where('company_id', $employee->company_id)->where('source_key', 'conversion:'.$sourceKey.':annual')->first()) {
                abort_unless($prior->employee_id === $employee->id && $prior->metadata['year'] === $year, 409);

                return CompensatoryConversion::where('company_id', $employee->company_id)->findOrFail($prior->metadata['conversion_id']);
            }
            $context = app(WorkPolicyService::class)->effectiveFor($employee->company_id, $employee->id, $date);
            abort_unless(in_array($context['payment_basis'], $policy->rules['eligible_payment_bases'], true) && $context['schedule'], 422, 'An eligible effective work schedule is required for converting time into a leave day.');
            // UAT-09 (owner decision): the conversion ratio is a tenant policy value and does not follow the schedule,
            // so a company that converts every 540 minutes keeps 540 even when its workday changes. A policy that does
            // not set the value keeps today's behaviour: the effective scheduled workday.
            $effectiveHours = $context['schedule']['daily_minutes'] / 60;
            $customHoursThreshold = self::conversionHours($policy->rules, $effectiveHours, $customHoursThreshold);
        }
        $annualType = LeaveType::where('company_id', $employee->company_id)->accountingCategory('ANNUAL')->firstOrFail();
        $this->allocationForRead($employee, $year, true);
        $balance = CompensatoryBalance::where('employee_id', $employee->id)
            ->where('company_id', $employee->company_id)
            ->lockForUpdate()
            ->first();

        if (! $balance) {
            throw new InvalidArgumentException('Employee has no compensatory balance record.');
        }

        // Determine conversion rate from active schedule or default 9.0 hours
        $requiredHours = $customHoursThreshold ?? $this->legacyWorkdayHours($employee);

        if (bccomp($balance->availableExact(), (string) $requiredHours, 12) < 0) {
            throw new InvalidArgumentException("Insufficient compensatory hours ({$balance->available_hours}h available, {$requiredHours}h required).");
        }

        $allocation = LeaveAllocation::firstOrCreate(
            [
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'leave_type_id' => $annualType->id,
                'year' => $year,
            ],
            [
                'allocated_days' => $policy ? 0 : 21.00,
                'carried_over_days' => 0.00,
                'converted_from_compensatory_days' => 0.00,
                'used_days' => 0.00,
                'pending_days' => 0.00,
            ]
        );

        // Update balances
        $balance->converted_to_leave_hours = bcadd($balance->converted_to_leave_hours, (string) $requiredHours, 12);
        $balance->save();

        $allocation->converted_from_compensatory_days = bcadd($allocation->converted_from_compensatory_days, '1', 12);
        $allocation->save();

        // Create conversion record
        $conversion = CompensatoryConversion::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'hours_converted' => $requiredHours,
            'leave_days_added' => 1.00,
            'leave_allocation_id' => $allocation->id,
            'daily_work_hours_snapshot' => $requiredHours,
            'actioned_by_user_id' => $actionedBy->id,
            'source_key' => $sourceKey,
            'request_hash' => $requestHash,
        ]);

        // Create log entry
        CompensatoryLog::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'type' => 'converted_to_leave',
            'hours' => $requiredHours,
            'notes' => "Manually converted {$requiredHours} compensatory hours into 1 Annual Leave Day.",
            'reference_type' => CompensatoryConversion::class,
            'reference_id' => $conversion->id,
            'recorded_by_user_id' => $actionedBy->id,
        ]);

        if ($policy) {
            foreach (['annual' => ['days', '1'], 'compensatory' => ['minutes', bcsub('0', bcmul((string) $requiredHours, '60', 12), 12)]] as $bucket => [$unit,$amount]) {
                $movement = BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy->id, 'leave_allocation_id' => $bucket === 'annual' ? $allocation->id : null, 'source_key' => 'conversion:'.$sourceKey.':'.$bucket,
                    'kind' => 'compensatory_conversion', 'bucket' => $bucket, 'unit' => $unit, 'amount' => $amount, 'effective_date' => $date, 'created_by' => $actionedBy->id, 'reason' => $reason,
                    'metadata' => ['conversion_id' => $conversion->id, 'year' => $year, 'scheduled_minutes' => (int) round($requiredHours * 60)]]);
                app(AuditLogger::class)->record('balance.compensatory_conversion', $movement, null, ['conversion_id' => $conversion->id], $actionedBy, $movement->reason);
            }
        }

        return $conversion;
    }

    /**
     * UAT-09 (owner decision): the ratio actually in force, and where it comes from.
     *
     * The HR screen has to show the number it will use and whether that number is tenant policy or the scheduled
     * workday, so the same resolution is exposed here instead of being recomputed in the UI.
     */
    public function ratio(Employee $employee, ?string $date = null): array
    {
        $date ??= OrgService::today($employee->company_id);
        $policy = app(BalancePolicyService::class)->resolve($employee->company_id, $date);
        $rules = $policy->rules ?? [];
        if ($policy) {
            $schedule = app(WorkPolicyService::class)->effectiveFor($employee->company_id, $employee->id, $date)['schedule'];
            $scheduleHours = $schedule ? $schedule['daily_minutes'] / 60 : 9.0;
        } else {
            $scheduleHours = $this->legacyWorkdayHours($employee);
        }
        $hours = self::conversionHours($rules, $scheduleHours);

        return ['hours' => $hours, 'minutes' => (int) round($hours * 60),
            'source' => isset($rules['compensatory_conversion_minutes']) ? 'policy' : 'schedule',
            'policy_id' => $policy?->id, 'policy_name' => $policy?->name];
    }

    /**
     * UAT-09: what converting this many days would do, before anything is written.
     */
    public function previewConversion(Employee $employee, int $year, int $days): array
    {
        return $this->preview($employee, $year, $days, OrgService::today($employee->company_id));
    }

    private function preview(Employee $employee, int $year, int $days, string $date, bool $lock = false): array
    {
        $allocation = $this->allocationForRead($employee, $year, $lock);
        $balance = CompensatoryBalance::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->when($lock, fn ($query) => $query->withTrashed()->lockForUpdate())->first();
        $available = $balance && ! $balance->trashed() ? $balance->availableExact() : '0';
        $ratio = $this->ratio($employee, $date);
        $hoursNeeded = bcmul((string) $ratio['hours'], (string) $days, 12);
        $before = $allocation?->remainingExact() ?? '0';
        $blocked = [];
        if ($days < 1) {
            $blocked[] = ['code' => 'compensatory_conversion_days_invalid'];
        }
        // Both quantities are hours: the available compensatory hours against the hours the conversion needs.
        if (bccomp($available, $hoursNeeded, 12) < 0) {
            $blocked[] = ['code' => 'compensatory_balance_insufficient'];
        }

        return ['days' => $days, 'hours_needed' => $hoursNeeded, 'available_hours' => $available,
            'ratio' => $ratio, 'annual_before' => $before, 'annual_after' => bcadd($before, (string) $days, 12),
            'year' => $year, 'blocked' => $blocked,
            'fingerprint' => $this->previewFingerprint($employee, $year, $days, $ratio, $available, $before)];
    }

    /**
     * A preview is read-only: it must never create an annual allocation as a side effect of being looked at.
     */
    private function allocationForRead(Employee $employee, int $year, bool $lock = false): ?LeaveAllocation
    {
        $type = LeaveType::where('company_id', $employee->company_id)->accountingCategory('ANNUAL')->first();
        if (! $type) {
            return null;
        }

        $allocation = LeaveAllocation::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)->where('year', $year)
            ->when($lock, fn ($query) => $query->withTrashed()->lockForUpdate())->first();

        return $allocation && ! $allocation->trashed() ? $allocation : null;
    }

    /** The exact state a confirmation is bound to, so a stale confirmation cannot post against a changed balance. */
    public function previewFingerprint(Employee $employee, int $year, int $days, array $ratio, string $available, string $annualBefore): string
    {
        return hash('sha256', implode('|', [$employee->company_id, $employee->id, $year, $days,
            (string) $ratio['hours'], (string) $ratio['minutes'], (string) $ratio['source'], $ratio['policy_id'] ?? '', $available, $annualBefore]));
    }

    /**
     * R4 finding 2: one tenant-scoped operation key is bound to one canonical request.
     *
     * The hash covers the employee, the year, the whole number of days, the reason and the key itself, so a retry that
     * changes any material parameter is refused instead of being answered with the original result or posting more.
     */
    public static function requestHash(Employee $employee, int $year, int $days, string $reason, string $sourceKey): string
    {
        return hash('sha256', implode('|', [$employee->company_id, $employee->id, $year, $days, trim($reason), $sourceKey]));
    }

    /** Confirm and post the whole operation while holding the locks that protect the preview. */
    public function convertDays(Employee $employee, int $year, User $actor, int $days, string $sourceKey, string $reason, ?string $previewFingerprint = null): array
    {
        validator(['source_key' => $sourceKey, 'reason' => $reason], [
            'source_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ])->validate();
        $requestHash = self::requestHash($employee, $year, $days, $reason, $sourceKey);

        return DB::transaction(function () use ($employee, $year, $actor, $days, $sourceKey, $reason, $previewFingerprint, $requestHash) {
            $this->lockSubject($employee);
            $date = OrgService::today($employee->company_id);

            [$posted, $missing] = $this->resolveDays($employee, $year, $days, $sourceKey, $requestHash);
            if ($missing === []) {
                ksort($posted);

                return array_values($posted);
            }

            // Lock the records themselves to cover updates from writers outside the tenant-lock protocol.
            $preview = $this->preview($employee, $year, count($missing), $date, lock: true);
            if ($previewFingerprint !== null && count($missing) === $days && ! hash_equals($preview['fingerprint'], $previewFingerprint)) {
                abort(409, 'The balance changed since this preview was confirmed. Reload the preview and confirm again.');
            }
            if ($preview['blocked'] !== []) {
                throw ValidationException::withMessages(['days' => array_column($preview['blocked'], 'code')]);
            }

            foreach ($missing as $index) {
                $posted[$index] = $this->postDay($employee, $year, $actor, $date, null, self::daySourceKey($sourceKey, $index), $reason, $requestHash);
            }
            ksort($posted);

            return array_values($posted);
        });
    }

    /**
     * Which days this request has already posted, and which are still missing.
     *
     * A day key found for another employee, or for a different canonical request, is a refusal: an operation key may not
     * be reused with changed parameters. A conversion posted before the request hash existed can only be accepted as a
     * retry when the whole request matches what it recorded (same employee, same year, same number of days).
     */
    private function resolveDays(Employee $employee, int $year, int $days, string $sourceKey, string $requestHash): array
    {
        $keys = [];
        for ($index = 1; $index <= $days; $index++) {
            $keys[$index] = self::daySourceKey($sourceKey, $index);
        }
        $rows = CompensatoryConversion::where('company_id', $employee->company_id)
            ->whereIn('source_key', array_values($keys))->get()->keyBy('source_key');

        $posted = [];
        $missing = [];
        foreach ($keys as $index => $key) {
            $row = $rows->get($key);
            if (! $row) {
                $missing[] = $index;

                continue;
            }
            abort_if((int) $row->employee_id !== (int) $employee->id, 409,
                'This operation key was already used for a different employee. Use a new key for a new request.');
            if ($row->request_hash !== null) {
                abort_unless(hash_equals((string) $row->request_hash, $requestHash), 409,
                    'This operation key was already used for a different request. Use a new key when the employee, year, days or reason change.');
            } else {
                // Posted before the request hash existed: the request may only be replayed when the whole shape matches.
                $allocationYear = LeaveAllocation::where('company_id', $employee->company_id)->whereKey($row->leave_allocation_id)->value('year');
                abort_unless((int) $allocationYear === $year && $rows->count() === $days, 409,
                    'This operation key was already used for a different request. Use a new key when the employee, year, days or reason change.');
            }
            $posted[$index] = $row;
        }

        return [$posted, $missing];
    }

    /**
     * A per-day source key that is still a valid UUID. The ledger's idempotency key is (company, source_key), and the
     * policy path validates the key as a UUID, so a suffixed string like "<uuid>:1" is not usable there.
     */
    public static function daySourceKey(string $sourceKey, int $index): string
    {
        $hash = sha1($sourceKey.':'.$index);

        return sprintf('%s-%s-5%s-8%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), substr($hash, 17, 3), substr($hash, 20, 12));
    }

    /**
     * UAT-09 / R4 finding 3: history for the HR screen, by the accounting year of the allocation each conversion fed.
     *
     * A conversion posted in December 2026 into the 2027 allocation belongs to 2027, where its days are, and it must be
     * reversible from there. Filtering by creation date hid it from both years: it was absent from 2027 and appeared in
     * 2026 against an allocation it never touched, with reversal disabled. Eligibility is therefore read from the row's
     * own allocation, and only when that allocation is the one for the requested year.
     */
    public function history(Employee $employee, int $year): array
    {
        $rows = CompensatoryConversion::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereHas('leaveAllocation', fn ($q) => $q->where('year', $year))->orderByDesc('id')->get();
        $allocations = LeaveAllocation::where('company_id', $employee->company_id)
            ->whereIn('id', $rows->pluck('leave_allocation_id')->filter()->all())->get()->keyBy('id');

        return $rows->map(function (CompensatoryConversion $row) use ($allocations, $year) {
            $allocation = $allocations->get($row->leave_allocation_id);
            $reversible = $row->reversed_at === null && $allocation !== null && (int) $allocation->year === (int) $year
                && bccomp((string) $allocation->converted_from_compensatory_days, (string) $row->leave_days_added, 12) >= 0
                && bccomp($allocation->remainingExact(), (string) $row->leave_days_added, 12) >= 0;

            return ['id' => $row->id, 'uuid' => $row->uuid, 'hours_converted' => (string) $row->hours_converted,
                'leave_days_added' => (string) $row->leave_days_added, 'ratio_hours' => (string) $row->daily_work_hours_snapshot,
                'created_at' => $row->created_at?->toIso8601String(), 'actioned_by_user_id' => $row->actioned_by_user_id,
                'year' => (int) ($allocation->year ?? $year),
                'reversed_at' => $row->reversed_at?->toIso8601String(), 'reversal_reason' => $row->reversal_reason,
                'can_reverse' => $reversible];
        })->all();
    }

    /**
     * UAT-09: safe reversal. It refuses once the converted days have been used, once the allocation no longer carries
     * them, and on a conversion that is already reversed. Nothing is recomputed from today's ratio: the conversion
     * carries the ratio it was made with.
     */
    public function reverseConversion(Employee $employee, int $conversionId, User $actor, string $reason): array
    {
        return DB::transaction(function () use ($employee, $conversionId, $actor, $reason) {
            $this->lockSubject($employee);
            $conversion = CompensatoryConversion::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
                ->lockForUpdate()->findOrFail($conversionId);
            abort_if($conversion->reversed_at !== null, 409, 'This conversion was already reversed.');
            $allocation = LeaveAllocation::where('company_id', $employee->company_id)->lockForUpdate()->findOrFail($conversion->leave_allocation_id);
            abort_if(bccomp((string) $allocation->converted_from_compensatory_days, (string) $conversion->leave_days_added, 12) < 0, 409,
                'The annual allocation no longer carries these converted days, so there is nothing safe to reverse.');
            abort_if(bccomp($allocation->remainingExact(), (string) $conversion->leave_days_added, 12) < 0, 409,
                'The converted days have already been used, so reversing this conversion would take the balance negative.');
            $balance = CompensatoryBalance::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->lockForUpdate()->firstOrFail();
            $policy = app(BalancePolicyService::class)->resolve($employee->company_id, OrgService::today($employee->company_id));

            $allocation->converted_from_compensatory_days = bcsub((string) $allocation->converted_from_compensatory_days, (string) $conversion->leave_days_added, 12);
            $allocation->save();
            $balance->converted_to_leave_hours = bcsub((string) $balance->converted_to_leave_hours, (string) $conversion->hours_converted, 12);
            $balance->save();
            $conversion->update(['reversed_at' => now(), 'reversed_by_user_id' => $actor->id, 'reversal_reason' => $reason]);

            CompensatoryLog::create(['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'type' => 'conversion_reversed',
                'hours' => $conversion->hours_converted, 'notes' => 'Reversed a compensatory conversion of '.$conversion->leave_days_added.' annual day(s): '.$reason,
                'reference_type' => CompensatoryConversion::class, 'reference_id' => $conversion->id, 'recorded_by_user_id' => $actor->id]);
            if ($policy) {
                foreach (['annual' => ['days', bcsub('0', (string) $conversion->leave_days_added, 12)],
                    'compensatory' => ['minutes', bcmul((string) $conversion->hours_converted, '60', 12)]] as $bucket => [$unit, $amount]) {
                    BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy->id,
                        'leave_allocation_id' => $bucket === 'annual' ? $allocation->id : null,
                        'source_key' => 'conversion-reverse:'.$conversion->uuid.':'.$bucket, 'kind' => 'compensatory_conversion_reversal',
                        'bucket' => $bucket, 'unit' => $unit, 'amount' => $amount, 'effective_date' => OrgService::today($employee->company_id),
                        'created_by' => $actor->id, 'reason' => $reason,
                        'metadata' => ['conversion_id' => $conversion->id, 'year' => $allocation->year]]);
                }
            }

            return ['id' => $conversion->id, 'reversed' => true, 'days_restored' => (string) $conversion->leave_days_added,
                'hours_restored' => (string) $conversion->hours_converted];
        });
    }
}
