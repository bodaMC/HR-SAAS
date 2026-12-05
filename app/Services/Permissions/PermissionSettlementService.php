<?php

namespace App\Services\Permissions;

use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\OvertimeTimeBalance;
use App\Models\PermissionMonthlyBalance;
use App\Models\PermissionRequest;
use App\Services\Leave\BalanceObligationService;
use App\Services\Workflow\RequestBalancePostings;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use App\WorkPolicies\WorkPolicyService;
use Carbon\CarbonImmutable;

class PermissionSettlementService
{
    public function __construct(private BalancePolicyService $policies, private WorkPolicyService $work, private RamadanCalendarService $ramadan) {}

    public function allowancePeriod(array $rules, string $date, ?int $companyId = null): array
    {
        $from = CarbonImmutable::parse($date)->startOfMonth()->toDateString();
        $to = CarbonImmutable::parse($date)->endOfMonth()->toDateString();
        if ($rules['ramadan_mode'] !== 'disabled') {
            $companyId ??= app(TenantContext::class)->get()?->id;
            foreach ($companyId ? $this->ramadan->windows($companyId, $rules) : array_map(fn ($w) => $w + ['status' => 'confirmed'], $rules['ramadan_windows']) as $window) {
                $first = substr($window['from'], 0, 7);
                $last = substr($window['to'], 0, 7);
                if ($first !== $last && in_array(substr($date, 0, 7), [$first, $last], true)) {
                    $from = CarbonImmutable::parse($window['from'])->startOfMonth()->toDateString();
                    $to = CarbonImmutable::parse($window['to'])->endOfMonth()->toDateString();
                }
            }
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * R05/D08: a permission that is still pending when HR confirms, corrects or cancels the Ramadan calendar must be
     * revalidated against the current calendar before it can finalize, including every settlement source and
     * retrospective request. The caller already holds the tenant lock, so a calendar change cannot land between this
     * check and the posting. Nothing is written when the request no longer qualifies: the approval aborts, the request
     * stays pending, and HR decides it on the reviewed item raised by the calendar change.
     */
    public function assertStrictRamadanStillValid(PermissionRequest $request): void
    {
        $employee = $request->employee;
        $date = $request->date->toDateString();
        $policy = $this->policies->resolve($employee->company_id, $date);
        if (! $policy) {
            return;
        }
        $effects = $this->ramadan->windowEffects($employee->company_id, $policy->rules, $date);
        $codes = array_values(array_unique(array_column($effects['blocks'], 'code')));
        abort_if($codes !== [], 409, 'The Ramadan calendar changed while this permission was pending and it no longer qualifies: '.implode(', ', $codes).'. Review the request before approving it.');
    }

    /**
     * UAT-10 A+: does the requested interval fit inside one shift the flexible schedule allows?
     *
     * The employee may start anywhere from the earliest permitted start, and a shift lasts the scheduled duration and
     * must end by the official end of the day. The interval therefore fits exactly when it is no longer than one shift,
     * starts no earlier than the earliest permitted start, and ends no later than the official end. Choosing
     * S = min(start, official_end - duration) proves the three conditions are also sufficient.
     *
     * @param  array<string, mixed>  $schedule
     */
    public static function fitsOneFlexibleShift(array $schedule, int $start, int $end): bool
    {
        $duration = (int) ($schedule['daily_minutes'] ?? 0);
        $earliest = self::minutesOf($schedule['earliest_start_time'] ?? null) ?? self::minutesOf($schedule['start_time'] ?? null);
        $officialEnd = self::minutesOf($schedule['official_end_time'] ?? null)
            ?? ($earliest !== null ? $earliest + $duration : null);
        if ($duration <= 0 || $earliest === null || $officialEnd === null) {
            return false;
        }

        return $end > $start && ($end - $start) <= $duration && $start >= $earliest && $end <= $officialEnd;
    }

    /**
     * UAT-10 (owner decision): the cap is the day, not the interval.
     *
     * Every active permission interval on the same day must fit inside ONE feasible flexible shift. The union of the
     * intervals is what has to fit: the earliest start of the day and the latest end of the day must both sit inside
     * one shift of the scheduled duration, which is exactly min(start) >= earliest, max(end) <= official end and
     * max(end) - min(start) <= duration. Checking each interval on its own would let two half-day permissions cover a
     * whole shift and still pass.
     *
     * @param  array<string, mixed>  $schedule
     * @param  array<int, array{0:int,1:int}>  $intervals
     */
    public static function fitsOneFlexibleShiftForDay(array $schedule, array $intervals): bool
    {
        $duration = (int) ($schedule['daily_minutes'] ?? 0);
        $earliest = self::minutesOf($schedule['earliest_start_time'] ?? null) ?? self::minutesOf($schedule['start_time'] ?? null);
        $officialEnd = self::minutesOf($schedule['official_end_time'] ?? null)
            ?? ($earliest !== null ? $earliest + $duration : null);
        if ($duration <= 0 || $earliest === null || $officialEnd === null || $intervals === []) {
            return false;
        }
        $first = null;
        $last = null;
        foreach ($intervals as $interval) {
            [$start, $end] = $interval;
            if ($start === null || $end === null || $end <= $start) {
                return false;
            }
            $first = $first === null ? $start : min($first, $start);
            $last = $last === null ? $end : max($last, $end);
        }

        return $first >= $earliest && $last <= $officialEnd && ($last - $first) <= $duration;
    }

    /**
     * The candidate interval together with every other active permission interval already on that day.
     *
     * @return array<int, array{0:int,1:int}>
     */
    public static function dayIntervals(Employee $employee, string $date, string $startTime, string $endTime): array
    {
        $intervals = [[self::minutesOf($startTime), self::minutesOf($endTime)]];
        $rows = PermissionRequest::where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('date', $date)
            ->whereIn('status', ['pending', 'approved'])
            ->get(['start_time', 'end_time']);
        foreach ($rows as $row) {
            $start = self::minutesOf($row->start_time);
            $end = self::minutesOf($row->end_time);
            if ($start !== null && $end !== null) {
                $intervals[] = [$start, $end];
            }
        }

        return $intervals;
    }

    /**
     * UAT-10: one implementation of the source-balance restriction, shared by the settlement preview and by the
     * pre-policy submission path. It used to live only inside the settlement preview, which is skipped when no policy
     * resolves, so the legacy calculator was the only guard for a company without an effective policy.
     */
    public static function sourceBalanceBlocked(Employee $employee, string $source, string $chargedMinutes): ?string
    {
        if ($source === 'compensatory') {
            $balance = CompensatoryBalance::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->first();

            return bccomp(bcmul($balance?->availableExact() ?? '0', '60', 12), $chargedMinutes, 12) < 0
                ? 'compensatory_balance_insufficient' : null;
        }
        if ($source === 'overtime') {
            $balance = OvertimeTimeBalance::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->first();

            return bccomp((string) ($balance?->availableMinutes() ?? 0), $chargedMinutes, 12) < 0
                ? 'permission_overtime_insufficient' : null;
        }

        return null;
    }

    /**
     * Source and charged minutes of a submission, so the shared restriction can run before any policy exists.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sourceBalanceBlockedForRequest(Employee $employee, array $data): ?string
    {
        $minutes = isset($data['duration_minutes'])
            ? (int) $data['duration_minutes']
            : (int) round(((float) ($data['duration_hours'] ?? 0)) * 60);
        $components = $data['settlement_components'] ?? null;
        if (is_array($components) && $components !== []) {
            foreach ($components as $component) {
                $code = self::sourceBalanceBlocked($employee, (string) ($component['source'] ?? ''), (string) ($component['minutes'] ?? '0'));
                if ($code !== null) {
                    return $code;
                }
            }

            return null;
        }
        $map = ['normal' => 'regular', 'compensatory' => 'compensatory', 'overtime' => 'overtime'];

        return self::sourceBalanceBlocked($employee, $map[(string) ($data['type'] ?? '')] ?? '', (string) $minutes);
    }

    private static function minutesOf(?string $time): ?int
    {
        if ($time === null || strlen($time) < 5) {
            return null;
        }

        return ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2);
    }

    public function preview(Employee $employee, array $data): ?array
    {
        $data = validator($data, ['date' => ['required', 'date_format:Y-m-d'], 'type' => ['required', 'in:normal,compensatory,overtime,deduction,mixed'],
            'start_time' => ['required', 'date_format:H:i:s'], 'end_time' => ['required', 'date_format:H:i:s', 'after:start_time'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1439'], 'duration_hours' => ['nullable', 'numeric', 'gt:0', 'lt:24'],
            'settlement_components' => ['nullable', 'array', 'min:1', 'max:4'], 'settlement_components.*' => ['array:source,minutes'],
            'settlement_components.*.source' => ['required', 'distinct', 'in:regular,compensatory,overtime,deduction'], 'settlement_components.*.minutes' => ['required', 'integer', 'min:1', 'max:1439']])->validate();
        $date = $data['date'];
        $policy = $this->policies->resolve($employee->company_id, $date);
        if (! $policy) {
            abort_if($this->policies->requiresPolicy($employee->company_id, $date), 409, 'An effective balance policy is required after cutover.');

            return null;
        }
        $rules = $policy->rules;
        $blocked = [];
        $warnings = [];
        $start = ((int) substr($data['start_time'], 0, 2)) * 60 + (int) substr($data['start_time'], 3, 2);
        $end = ((int) substr($data['end_time'], 0, 2)) * 60 + (int) substr($data['end_time'], 3, 2);
        $minutes = $data['duration_minutes'] ?? $end - $start;
        if ($minutes !== $end - $start || substr($data['start_time'], -2) !== '00' || substr($data['end_time'], -2) !== '00'
            || (isset($data['duration_hours']) && abs((float) $data['duration_hours'] * 60 - $minutes) > 0.000001)) {
            $blocked[] = ['code' => 'permission_time_mismatch'];
        }
        $context = $this->work->effectiveFor($employee->company_id, $employee->id, $date);
        if (! $context['schedule'] || ! $context['is_working_day'] || $context['is_public_holiday']) {
            $blocked[] = ['code' => 'permission_outside_schedule'];
        } elseif ($context['schedule']['attendance_type'] !== 'fixed') {
            // UAT-10 A+ (owner decision): a flexible schedule is not a dead end. The request fits when one feasible shift
            // of the scheduled duration contains it. The cap comes from the scheduled duration, never from the request.
            if (! self::fitsOneFlexibleShiftForDay($context['schedule'], self::dayIntervals($employee, $date, $data['start_time'], $data['end_time']))) {
                $blocked[] = ['code' => 'permission_outside_schedule'];
            }
        } else {
            $shiftStart = ((int) substr($context['schedule']['start_time'], 0, 2)) * 60 + (int) substr($context['schedule']['start_time'], 3, 2);
            if ($start < $shiftStart || $end > $shiftStart + $context['schedule']['daily_minutes']) {
                $blocked[] = ['code' => 'permission_outside_schedule'];
            }
        }
        if (! $employee->hire_date || $employee->hire_date->toDateString() > $date || ($employee->termination_date && $employee->termination_date->toDateString() < $date)) {
            $blocked[] = ['code' => 'permission_outside_service'];
        }
        // D08/F2/R05: one shared Ramadan computation (RamadanCalendarService::windowEffects) is used by submission, by the
        // approval revalidation and by the calendar-change hold, so the three can never disagree about a date.
        $ramadan = $this->ramadan->windowEffects($employee->company_id, $rules, $date);
        $periodFrom = $ramadan['period_from'];
        $periodTo = $ramadan['period_to'];
        $blocked = array_merge($blocked, $ramadan['blocks']);
        $warnings = array_merge($warnings, $ramadan['warnings']);
        $components = $data['settlement_components'] ?? [['source' => $data['type'] === 'normal' ? 'regular' : $data['type'], 'minutes' => $minutes]];
        if ($data['type'] === 'mixed') {
            if (! isset($data['settlement_components']) || count($components) < 2 || $rules['mixed_component_rule'] !== 'per_source_minimum') {
                $blocked[] = ['code' => 'permission_mixed_rules_unconfirmed'];
            }
        } elseif (count($components) !== 1 || $components[0]['source'] !== ($data['type'] === 'normal' ? 'regular' : $data['type'])) {
            $blocked[] = ['code' => 'permission_source_mismatch'];
        }
        if (array_sum(array_column($components, 'minutes')) !== $minutes) {
            $blocked[] = ['code' => 'permission_component_total'];
        }
        foreach ($components as &$component) {
            $source = $component['source'];
            if (! isset($rules['permission_rates'][$source])) {
                $blocked[] = ['code' => 'permission_source_mismatch'];

                continue;
            }
            $component['rate'] = $rules['permission_rates'][$source];
            $component['charged_minutes'] = bcround(bcmul((string) $component['minutes'], (string) $component['rate'], 18), 12);
            if ($source === 'regular') {
                if (! in_array($context['payment_basis'], $rules['eligible_payment_bases'], true)) {
                    $blocked[] = ['code' => 'payment_basis_ineligible'];
                }
                if (! in_array($component['minutes'], $rules['regular_durations'], true)) {
                    $blocked[] = ['code' => 'permission_regular_duration'];
                }
                $rows = PermissionMonthlyBalance::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereRaw('make_date(year, month, 1) BETWEEN ? AND ?', [substr($periodFrom, 0, 7).'-01', substr($periodTo, 0, 7).'-01'])->get();
                $occupied = '0';
                foreach ($rows as $row) {
                    $occupied = bcadd($occupied, bcmul(bcadd($row->normal_used_hours, $row->normal_pending_hours, 12), '60', 12), 12);
                }
                $slots = PermissionRequest::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereBetween('date', [$periodFrom, $periodTo])->whereIn('status', ['pending', 'approved'])->get(['type', 'settlement_components'])->filter(fn ($r) => $r->type === 'normal' || collect($r->settlement_components ?? [])->contains('source', 'regular'))->count();
                if ($slots >= intdiv((int) $rules['regular_minutes'], max(1, min($rules['regular_durations']))) || bccomp(bcadd($occupied, $component['charged_minutes'], 12), (string) $rules['regular_minutes'], 12) > 0) {
                    $blocked[] = ['code' => 'permission_allowance_exceeded'];
                }
            } else {
                if ($source === 'compensatory') {
                    if (($code = self::sourceBalanceBlocked($employee, 'compensatory', (string) $component['charged_minutes'])) !== null) {
                        $blocked[] = ['code' => $code];
                    }
                } elseif ($source === 'overtime') {
                    $balance = OvertimeTimeBalance::where('company_id', $employee->company_id)->where('employee_id', $employee->id)->first();
                    if ($rules['overtime_minutes_basis'] !== 'approved_unpaid_raw_minutes') {
                        $blocked[] = ['code' => 'permission_overtime_basis_unconfirmed'];
                    }
                    if (bccomp($component['charged_minutes'], bcround($component['charged_minutes'], 0), 12) !== 0 || bccomp((string) ($balance?->availableMinutes() ?? 0), $component['charged_minutes'], 12) < 0) {
                        $blocked[] = ['code' => 'permission_overtime_insufficient'];
                    }
                }
            }
        }
        unset($component);
        // D14: the aggregate of the non-free sources must reach the minimum; an individual non-free component may be smaller.
        $nonFree = 0;
        foreach ($components as $component) {
            if (($component['source'] ?? null) !== 'regular') {
                $nonFree += (int) $component['minutes'];
            }
        }
        if ($nonFree > 0 && $nonFree < (int) $rules['other_permission_min_minutes']) {
            $blocked[] = ['code' => 'permission_min_other'];
        }

        return ['balance_policy_id' => $policy->id, 'duration_minutes' => $minutes, 'components' => $components, 'period_from' => $periodFrom, 'period_to' => $periodTo, 'regular_minutes' => $rules['regular_minutes'], 'warnings' => $warnings, 'blocked' => $blocked];
    }

    public function postCounters(PermissionRequest $request, bool $pending): array
    {
        $postings = [];
        foreach ($request->settlement_components as $component) {
            $source = $component['source'];
            $minutes = $component['charged_minutes'];
            if ($source === 'deduction') {
                continue;
            }
            if ($source === 'regular') {
                $policy = BalancePolicy::where('company_id', $request->company_id)->findOrFail($request->balance_policy_id);
                $row = PermissionMonthlyBalance::firstOrCreate(['company_id' => $request->company_id, 'employee_id' => $request->employee_id, 'year' => $request->date->year, 'month' => $request->date->month], ['normal_allocated_hours' => bcdiv((string) $policy->rules['regular_minutes'], '60', 12)]);
                $field = $pending ? 'normal_pending_hours' : 'normal_used_hours';
            } elseif ($source === 'compensatory') {
                $row = CompensatoryBalance::where('company_id', $request->company_id)->where('employee_id', $request->employee_id)->firstOrFail();
                $field = $pending ? 'pending_permission_hours' : 'used_as_permission_hours';
            } else {
                abort_unless($source === 'overtime', 409);
                $row = OvertimeTimeBalance::where('company_id', $request->company_id)->where('employee_id', $request->employee_id)->firstOrFail();
                $field = $pending ? 'pending_minutes' : 'used_minutes';
            }
            $row = $row::whereKey($row->id)->lockForUpdate()->firstOrFail();
            $row->$field = $source === 'overtime' ? $row->$field + (int) bcround($minutes, 0) : bcadd((string) $row->$field, bcdiv($minutes, '60', 12), 12);
            $postings[] = RequestBalancePostings::save($row);
        }

        return $postings;
    }

    public function deduction(PermissionRequest $request, bool $reverse = false): void
    {
        foreach ($request->settlement_components ?? [] as $component) {
            if ($component['source'] !== 'deduction') {
                continue;
            }
            app(BalanceObligationService::class)->post($request->employee, "permission:{$request->id}:deduction".($reverse ? ':reverse' : ''), $reverse ? 'permission_deduction_reversal' : 'permission_deduction', 'deduction', 'minutes',
                $reverse ? bcsub('0', $component['charged_minutes'], 12) : $component['charged_minutes'], $request->date->toDateString(), ['request_id' => $request->id, 'year' => $request->date->year, 'payroll_period' => $request->date->format('Y-m')], BalancePolicy::where('company_id', $request->company_id)->findOrFail($request->balance_policy_id));
        }
    }
}
