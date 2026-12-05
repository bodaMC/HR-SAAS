<?php

namespace App\WorkPolicies;

use App\Models\BalanceReviewItem;
use App\Models\Company;
use App\Models\CompanyHoliday;
use App\Models\EmployeeOvertimeMultiplier;
use App\Models\EmployeeWorkAssignment;
use App\Models\EmployeeWorkSetting;
use App\Models\HourlyPolicy;
use App\Models\LatenessPolicy;
use App\Models\MiddayDeparturePolicy;
use App\Models\OvertimePolicy;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Organization\OrgService;
use App\Rbac\PermissionResolver;
use App\Rbac\RbacDenied;
use App\Services\Audit\AuditLogger;
use App\Services\Permissions\RamadanCalendarService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Phase 3.6 Work Policy Management: configuration, validation, effective dates, permissions and history only.
 * No attendance, settlement or payroll calculation lives here. Every write locks the tenant first, re-checks the actor and permission under the lock
 * and rolls back with its audit record. Effective-dated rows are never edited in place once effective; a change is a new version.
 */
class WorkPolicyService
{
    public const POLICIES = [
        'lateness' => [LatenessPolicy::class, 'lateness_policies'],
        'overtime' => [OvertimePolicy::class, 'overtime_policies'],
        'midday' => [MiddayDeparturePolicy::class, 'midday_departure_policies'],
        'hourly' => [HourlyPolicy::class, 'hourly_policies'],
    ];

    private const ORDERS = ['c,o,p', 'o,c,p', 'c,p', 'o,p', 'p'];

    public function __construct(private AuditLogger $audit) {}

    public static function deny(int $status, string $code, array $meta = []): RbacDenied
    {
        return new RbacDenied($status, $code, __("work_policies.$code"), [], $meta);
    }

    private function fail(string $field, string $key): never
    {
        throw ValidationException::withMessages([$field => [__("work_policies.$key")]]);
    }

    private function begin(User $actor, string $perm): User
    {
        Company::withoutGlobalScopes()->whereKey($actor->company_id)->lockForUpdate()->first();
        PermissionResolver::flush();
        $u = User::withoutGlobalScopes()->whereKey($actor->id)->first();
        PermissionResolver::flush();
        if (! $u || ! $u->is_active || $u->trashed() || $u->isSuperAdmin() || $u->company_id !== $actor->company_id || ! PermissionResolver::has($u, $perm)) {
            throw self::deny(403, 'forbidden');
        }

        return $u;
    }

    private function audited(string $action, Model $m, ?array $before, ?array $after, User $actor, ?string $reason = null): void
    {
        if ($this->audit->log($action, $m, $before, $after, $actor, $reason) === null) {
            throw new RuntimeException('Audit record could not be written; the change was rolled back.');
        }
    }

    public static function today(int $companyId): string
    {
        return OrgService::today($companyId);
    }

    // ---- value helpers ----
    private static function mins(string $hhmm): int
    {
        return ((int) substr($hhmm, 0, 2)) * 60 + (int) substr($hhmm, 3, 2);
    }

    private static function hhmm(int $m): string
    {
        return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }

    private function time(array $d, string $k, bool $required = false): ?string
    {
        $v = $d[$k] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->fail($k, 'required');
            }

            return null;
        }
        if (! is_string($v) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
            $this->fail($k, 'time_invalid');
        }

        return $v;
    }

    private function int(array $d, string $k, int $min, int $max, ?int $default = null): int
    {
        $v = $d[$k] ?? $default;
        if ($v === null || $v === '') {
            $this->fail($k, 'required');
        }
        if (! is_int($v) && ! (is_string($v) && ctype_digit($v))) {
            $this->fail($k, 'number_invalid');
        }
        $v = (int) $v;
        if ($v < $min || $v > $max) {
            $this->fail($k, 'number_range');
        }

        return $v;
    }

    private function bool(array $d, string $k, bool $default): bool
    {
        return array_key_exists($k, $d) && $d[$k] !== null ? (bool) filter_var($d[$k], FILTER_VALIDATE_BOOLEAN) : $default;
    }

    private function enum(array $d, string $k, array $allowed, string $default): string
    {
        $v = $d[$k] ?? $default;
        if (! is_string($v) || ! in_array($v, $allowed, true)) {
            $this->fail($k, 'option_invalid');
        }

        return $v;
    }

    /** Decimal with at most 3 places, kept as a string so no float arithmetic ever touches it. */
    private function dec(mixed $v, string $field, string $max = '9.999'): string
    {
        $s = is_float($v) ? rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') : (is_int($v) ? (string) $v : $v);
        if (! is_string($s) || ! preg_match('/^\d{1,2}(\.\d{1,3})?$/', $s)) {
            $this->fail($field, 'decimal_invalid');
        }
        if (bccomp($s, '0', 3) <= 0 || bccomp($s, $max, 3) > 0) {
            $this->fail($field, 'multiplier_range');
        }

        return bcadd($s, '0', 3);
    }

    private function date(array $d, string $k, bool $required = true): ?string
    {
        $v = $d[$k] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->fail($k, 'required');
            }

            return null;
        }
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || Carbon::createFromFormat('Y-m-d', $v)->format('Y-m-d') !== $v) {
            $this->fail($k, 'date_invalid');
        }

        return $v;
    }

    private function range(array $d, string $today, bool $toRequired = false): array
    {
        $from = $this->date($d, 'effective_from');
        $to = $this->date($d, 'effective_to', $toRequired);
        if ($to !== null && $to < $from) {
            $this->fail('effective_to', 'dates_order');
        }

        return [$from, $to];
    }

    private function reason(array $d): ?string
    {
        $r = $d['reason'] ?? null;
        if ($r !== null && (! is_string($r) || mb_strlen($r) > 500)) {
            $this->fail('reason', 'reason_too_long');
        }

        return $r === null || trim($r) === '' ? null : trim($r);
    }

    /**
     * Places a new effective-dated version into a series (a tenant, or one employee). An overlapping earlier version that is still running is cut off the day before the
     * new one starts, but only when that does not rewrite days that already passed. Any overlap with a version that starts on or after the new start is refused.
     */
    /** Returns what the new version cut short (row id and its end date before), so a cancel can give back exactly that. */
    private function place(string $table, array $scope, string $from, ?string $to, string $today): array
    {
        $cut = ['trimmed_id' => null, 'trimmed_prev_to' => null];
        $rows = DB::table($table)->where($scope)->when(! isset($scope['employee_id']), fn ($q) => $q->whereNull('cancelled_at'))->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))->when($to !== null, fn ($q) => $q->where('effective_from', '<=', $to))->lockForUpdate()->orderBy('effective_from')->get();
        foreach ($rows as $r) {
            if ($r->effective_from >= $from) {
                $this->fail('effective_from', 'overlap');
            }
            if ($from < $today) {
                $this->fail('effective_from', 'retroactive_overlap');
            }
            DB::table($table)->where('id', $r->id)->update(['effective_to' => Carbon::parse($from)->subDay()->toDateString(), 'updated_at' => now()]);
            $cut = ['trimmed_id' => $r->id, 'trimmed_prev_to' => $r->effective_to];
        }

        return $cut;
    }

    private function employee(User $actor, mixed $id): object
    {
        $e = is_numeric($id) ? DB::table('employees')->where('company_id', $actor->company_id)->where('id', (int) $id)->whereNull('deleted_at')->first() : null;
        if (! $e) {
            throw self::deny(404, 'not_found');
        }

        return $e;
    }

    // ---- schedules ----
    /** Upcoming, active and expired follow from the tenant-local date. Cancelled (is_active false) is the only stored state. */
    private static function status(object $r): string
    {
        $today = self::today((int) $r->company_id);

        return ! $r->is_active ? 'cancelled' : ($r->effective_from > $today ? 'upcoming' : ($r->effective_to !== null && $r->effective_to < $today ? 'expired' : 'active'));
    }

    private function scheduleRow(object $r): array
    {
        $start = self::mins($r->start_time);
        $end = $start + (int) $r->daily_minutes;
        $flex = $r->attendance_type === 'flexible' && $r->earliest_start_time !== null;

        return [
            'id' => $r->id, 'name' => $r->name, 'name_ar' => $r->name_ar, 'kind' => $r->kind, 'is_default' => (bool) $r->is_default,
            'working_days' => json_decode($r->working_days, true), 'daily_minutes' => (int) $r->daily_minutes, 'start_time' => $r->start_time, 'attendance_type' => $r->attendance_type,
            'earliest_start_time' => $r->earliest_start_time, 'break_minutes' => (int) $r->break_minutes,
            // Calculated, never stored: the official end and the earliest possible departure follow from the start, the duration and the flexible window.
            'official_end_time' => self::hhmm($end), 'earliest_departure_time' => $flex ? self::hhmm(self::mins($r->earliest_start_time) + (int) $r->daily_minutes) : null,
            'effective_from' => $r->effective_from, 'effective_to' => $r->effective_to, 'is_active' => (bool) $r->is_active, 'status' => self::status($r),
        ];
    }

    public function schedules(User $actor): array
    {
        $this->readable($actor);
        $used = DB::table('employee_work_assignments')->where('company_id', $actor->company_id)->distinct()->pluck('work_schedule_id')->all();

        return ['data' => DB::table('work_schedules')->where('company_id', $actor->company_id)->orderByDesc('is_default')->orderBy('effective_from')->orderBy('id')->get()
            ->map(fn ($r) => $this->scheduleRow($r) + ['locked' => $this->scheduleLocked($r, in_array($r->id, $used, true), self::today($actor->company_id))])->all()];
    }

    private function readable(User $actor): void
    {
        if (! $actor->is_active || $actor->isSuperAdmin() || ! PermissionResolver::has($actor, 'work_policies.view')) {
            throw self::deny(403, 'forbidden');
        }
    }

    private function scheduleLocked(object $r, bool $assigned, string $today): bool
    {
        return $assigned || $r->effective_from <= $today;
    }

    private function scheduleOverlap(int $company, ?int $self, string $kind, bool $isDefault, string $from, ?string $to): void
    {
        if (! $isDefault && $kind !== 'temporary') {
            return;
        }
        $q = DB::table('work_schedules')->where('company_id', $company)->where('is_active', true)->where('kind', $kind)->when($self, fn ($x) => $x->where('id', '!=', $self))
            ->when($kind === 'standard', fn ($x) => $x->where('is_default', true))
            ->where(fn ($x) => $x->whereNull('effective_to')->orWhere('effective_to', '>=', $from))->when($to !== null, fn ($x) => $x->where('effective_from', '<=', $to));
        if ($q->lockForUpdate()->exists()) {
            $this->fail('effective_from', $kind === 'temporary' ? 'temporary_overlap' : 'default_overlap');
        }
    }

    public function saveSchedule(User $actor, ?int $id, array $d): int
    {
        return DB::transaction(function () use ($actor, $id, $d) {
            $actor = $this->begin($actor, 'work_policies.manage');
            $c = $actor->company_id;
            $today = self::today($c);
            $old = $id ? DB::table('work_schedules')->where('company_id', $c)->where('id', $id)->lockForUpdate()->first() : null;
            if ($id && ! $old) {
                throw self::deny(404, 'not_found');
            }
            if ($old && $old->is_active && $old->effective_to !== null && $old->effective_to < $today) {
                // Expired schedules are history. They need no manual deactivation and cannot be changed or cancelled.
                $this->fail(array_key_exists('is_active', $d) && ! $this->bool($d, 'is_active', true) ? 'is_active' : 'effective_to', array_key_exists('is_active', $d) && ! $this->bool($d, 'is_active', true) ? 'schedule_not_cancellable' : 'end_in_past');
            }
            $assigned = $old && DB::table('employee_work_assignments')->where('company_id', $c)->where('work_schedule_id', $id)->exists();
            $locked = $old && $this->scheduleLocked($old, $assigned, $today);
            $cur = $old ? $this->scheduleRow($old) : [];
            // Merge so that a partial update validates as a whole.
            $m = $d + $cur;
            if ($old && ($m['kind'] ?? null) !== $old->kind) {
                $this->fail('kind', 'kind_locked');
            }
            $kind = $this->enum($m, 'kind', ['standard', 'temporary'], 'standard');
            $name = trim((string) ($m['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255) {
                $this->fail('name', 'required');
            }
            $days = $m['working_days'] ?? null;
            if (! is_array($days) || $days === [] || count($days) > 7 || count(array_unique($days)) !== count($days) || array_filter($days, fn ($x) => ! is_int($x) || $x < 0 || $x > 6)) {
                $this->fail('working_days', 'days_invalid');
            }
            sort($days);
            $dur = $this->int($m, 'daily_minutes', 1, 1439);
            $start = $this->time($m, 'start_time', true);
            $type = $this->enum($m, 'attendance_type', ['fixed', 'flexible'], 'fixed');
            $earliest = $type === 'flexible' ? $this->time($m, 'earliest_start_time', true) : null;
            if ($earliest !== null && self::mins($earliest) > self::mins($start)) {
                $this->fail('earliest_start_time', 'earliest_after_start');
            }
            $break = $this->int($m, 'break_minutes', 0, 1439, 0);
            if ($break >= $dur) {
                $this->fail('break_minutes', 'break_too_long');
            }
            if (self::mins($start) + $dur > 1439) {
                $this->fail('daily_minutes', 'overnight_not_supported');
            }
            $isDefault = $kind === 'standard' && $this->bool($m, 'is_default', false);
            if ($kind === 'temporary' && ($m['is_default'] ?? false)) {
                $this->fail('is_default', 'temporary_not_default');
            }
            [$from, $to] = $this->range($m + ['effective_from' => $today], $today, $kind === 'temporary');
            $active = $this->bool($m, 'is_active', true);
            $rules = ['working_days' => $days, 'daily_minutes' => $dur, 'start_time' => $start, 'attendance_type' => $type, 'earliest_start_time' => $earliest, 'break_minutes' => $break, 'is_default' => $isDefault, 'effective_from' => $from];
            if ($locked) {
                // History protection: once a schedule has been effective or assigned, its rules never change. Only its name, its end date and its active state do.
                foreach ($rules as $k => $v) {
                    if (($cur[$k] ?? null) !== $v) {
                        $this->fail($k === 'effective_from' ? 'effective_from' : $k, 'schedule_locked');
                    }
                }
                if ($to !== null && $to < $today) {
                    $this->fail('effective_to', 'end_in_past');
                }
                if ($old->effective_to !== null && $to !== $old->effective_to && ($to === null || $to > $old->effective_to) && $old->effective_to < $today) {
                    $this->fail('effective_to', 'end_in_past');
                }
            }
            if ($old && $to !== null) {
                // Shortening a schedule must not leave an employee assigned to it beyond its end.
                $beyond = DB::table('employee_work_assignments')->where('company_id', $c)->where('work_schedule_id', $id)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $to))->exists();
                if ($beyond) {
                    $this->fail('effective_to', 'assignments_exceed');
                }
            }
            if ($old && ! $old->is_active && $active) {
                $this->fail('is_active', 'schedule_cancelled');
            }
            if (! $old && ! $active) {
                $this->fail('is_active', 'schedule_not_cancellable');
            }
            if (! $active && $old && $old->is_active) {
                // Only a schedule that has not started and has no assignments can be cancelled. Expired schedules stay as history without any manual step.
                $live = DB::table('employee_work_assignments')->where('company_id', $c)->where('work_schedule_id', $id)->exists();
                if ($old->effective_to !== null && $old->effective_to < $today) {
                    $this->fail('is_active', 'schedule_not_cancellable');
                }
                if ($old->effective_from <= $today || $live) {
                    $this->fail('is_active', 'schedule_in_use');
                }
            }
            if ($active) {
                $this->scheduleOverlap($c, $id, $kind, $isDefault, $from, $to);
            }
            $row = ['name' => $name, 'name_ar' => ($m['name_ar'] ?? null) ?: null, 'kind' => $kind, 'is_default' => $isDefault, 'working_days' => json_encode($days), 'daily_minutes' => $dur, 'start_time' => $start,
                'attendance_type' => $type, 'earliest_start_time' => $earliest, 'break_minutes' => $break, 'effective_from' => $from, 'effective_to' => $to, 'is_active' => $active, 'updated_at' => now()];
            if ($old) {
                DB::table('work_schedules')->where('id', $id)->update($row);
            } else {
                $id = DB::table('work_schedules')->insertGetId($row + ['uuid' => (string) Str::uuid(), 'company_id' => $c, 'created_by' => $actor->id, 'created_at' => now()]);
            }
            $this->audited($old ? 'work_policy.schedule.updated' : 'work_policy.schedule.created', WorkSchedule::query()->findOrFail($id), $old ? $cur : null, $this->scheduleRow(DB::table('work_schedules')->find($id)), $actor);

            return $id;
        });
    }

    // ---- versioned tenant policies ----
    private function policyRow(string $type, object $r): array
    {
        $a = (array) $r;
        unset($a['original_to'], $a['uuid'], $a['company_id'], $a['created_by'], $a['created_at'], $a['updated_at']);
        foreach (['include_morning_lateness', 'include_early_departure', 'late_stay_compensates', 'requires_authorization', 'allow_manual_reduction', 'rejected_counts_in_lateness'] as $b) {
            if (array_key_exists($b, $a)) {
                $a[$b] = (bool) $a[$b];
            }
        }
        if ($type === 'lateness') {
            $a['tiers'] = DB::table('lateness_policy_tiers')->where('lateness_policy_id', $r->id)->orderBy('from_minutes')->get(['from_minutes', 'to_minutes', 'multiplier'])
                ->map(fn ($t) => ['from_minutes' => (int) $t->from_minutes, 'to_minutes' => $t->to_minutes === null ? null : (int) $t->to_minutes, 'multiplier' => bcadd((string) $t->multiplier, '0', 3)])->all();
        }

        return $a;
    }

    public function policyVersions(User $actor, string $type): array
    {
        $this->readable($actor);
        [, $table] = self::POLICIES[$type];

        return ['data' => DB::table($table)->where('company_id', $actor->company_id)->orderByDesc('effective_from')->get()->map(fn ($r) => $this->policyRow($type, $r))->all()];
    }

    private function policyValues(string $type, array $d, string $today): array
    {
        $round = fn (string $p) => [$this->int($d, "{$p}rounding_interval_minutes", 1, 60, 15), $this->enum($d, "{$p}rounding_method", ['nearest', 'up', 'down'], 'nearest')];
        switch ($type) {
            case 'lateness':
                $allow = $this->int($d, 'allowance_minutes', 0, 10000, 0);
                $v = ['allowance_minutes' => $allow, 'include_morning_lateness' => $this->bool($d, 'include_morning_lateness', true), 'include_early_departure' => $this->bool($d, 'include_early_departure', true),
                    'late_stay_compensates' => $this->bool($d, 'late_stay_compensates', false), 'multiplier_applies_to' => $this->enum($d, 'multiplier_applies_to', ['entire', 'excess'], 'entire')];

                return [$v, $this->tiers($d['tiers'] ?? [], $allow)];
            case 'overtime':
                [$i, $m] = $round('');
                [$ci, $cm] = $round('comp_');

                return [['min_minutes' => $this->int($d, 'min_minutes', 0, 1440, 0), 'rounding_interval_minutes' => $i, 'rounding_method' => $m, 'requires_authorization' => $this->bool($d, 'requires_authorization', true),
                    'dayoff_earliest_start' => $this->time($d, 'dayoff_earliest_start'), 'holiday_earliest_start' => $this->time($d, 'holiday_earliest_start'), 'allow_manual_reduction' => $this->bool($d, 'allow_manual_reduction', true),
                    'comp_min_minutes' => $this->int($d, 'comp_min_minutes', 0, 1440, 0), 'comp_rounding_interval_minutes' => $ci, 'comp_rounding_method' => $cm], []];
            case 'midday':
                return [['settlement_order' => $this->enum($d, 'settlement_order', self::ORDERS, 'c,o,p'), 'rejected_counts_in_lateness' => $this->bool($d, 'rejected_counts_in_lateness', false)], []];
            default:
                [$i, $m] = $round('');

                return [['rounding_interval_minutes' => $i, 'rounding_method' => $m], []];
        }
    }

    /** Tiers start right after the allowance, are contiguous, never overlap, and only the last one is open ended. */
    private function tiers(mixed $t, int $allowance): array
    {
        if (! is_array($t) || count($t) > 20) {
            $this->fail('tiers', 'tiers_invalid');
        }
        $t = array_values($t);
        usort($t, fn ($a, $b) => ((int) ($a['from_minutes'] ?? 0)) <=> ((int) ($b['from_minutes'] ?? 0)));
        $out = [];
        $expect = $allowance + 1;
        foreach ($t as $i => $row) {
            $k = "tiers.$i";
            if (! is_array($row)) {
                $this->fail('tiers', 'tiers_invalid');
            }
            $from = $this->int($row, 'from_minutes', 0, 1000000);
            $to = ($row['to_minutes'] ?? null) === null || $row['to_minutes'] === '' ? null : $this->int($row, 'to_minutes', 0, 1000000);
            if ($from !== $expect) {
                $this->fail("$k.from_minutes", $i === 0 ? 'tier_start' : 'tier_gap_or_overlap');
            }
            if ($to === null && $i !== count($t) - 1) {
                $this->fail("$k.to_minutes", 'tier_open_not_last');
            }
            if ($to !== null && $to < $from) {
                $this->fail("$k.to_minutes", 'tier_range');
            }
            $out[] = ['from_minutes' => $from, 'to_minutes' => $to, 'multiplier' => $this->dec($row['multiplier'] ?? null, "$k.multiplier")];
            $expect = $to === null ? PHP_INT_MAX : $to + 1;
        }
        // Every lateness longer than the last bounded tier must still have a multiplier, so the last tier must be open ended.
        if ($out !== [] && $out[count($out) - 1]['to_minutes'] !== null) {
            $this->fail('tiers', 'tier_last_open');
        }

        return $out;
    }

    public function savePolicyVersion(User $actor, string $type, array $d): int
    {
        return DB::transaction(function () use ($actor, $type, $d) {
            $actor = $this->begin($actor, 'work_policies.manage');
            $c = $actor->company_id;
            $today = self::today($c);
            [$model, $table] = self::POLICIES[$type];
            [$from, $to] = $this->range($d, $today);
            [$vals, $tiers] = $this->policyValues($type, $d, $today);
            $before = DB::table($table)->where('company_id', $c)->orderByDesc('effective_from')->first();
            $this->place($table, ['company_id' => $c], $from, $to, $today);
            $id = DB::table($table)->insertGetId($vals + ['original_to' => $to, 'uuid' => (string) Str::uuid(), 'company_id' => $c, 'effective_from' => $from, 'effective_to' => $to, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($tiers as $t) {
                DB::table('lateness_policy_tiers')->insert($t + ['company_id' => $c, 'lateness_policy_id' => $id]);
            }
            $this->audited("work_policy.$type.version_created", $model::query()->findOrFail($id), $before ? $this->policyRow($type, $before) : null, $this->policyRow($type, DB::table($table)->find($id)), $actor, $this->reason($d));

            return $id;
        });
    }

    public function changePolicy(User $actor, string $type, int $id, string $action, array $d): void
    {
        DB::transaction(function () use ($actor, $type, $id, $action, $d) {
            $actor = $this->begin($actor, 'work_policies.manage');
            [$model, $table] = self::POLICIES[$type];
            $series = DB::table($table)->where('company_id', $actor->company_id);
            $target = (clone $series)->where('id', $id);
            $row = (clone $target)->lockForUpdate()->first();
            if (! $row) {
                throw self::deny(404, 'not_found');
            }
            if ($row->cancelled_at) {
                $this->fail('id', 'history_locked');
            }
            $reason = $this->reason($d);
            if (! $reason) {
                $this->fail('reason', 'required');
            }
            $today = self::today($actor->company_id);
            $before = $this->policyRow($type, $row);
            $restored = null;
            if ($action === 'correct') {
                [$values, $tiers] = $this->policyValues($type, $d + $before, $today);
                $target->update($values + ['updated_at' => now()]);
                if ($type === 'lateness') {
                    DB::table('lateness_policy_tiers')->where('company_id', $actor->company_id)->where('lateness_policy_id', $id)->delete();
                    foreach ($tiers as $tier) {
                        DB::table('lateness_policy_tiers')->insert($tier + ['company_id' => $actor->company_id, 'lateness_policy_id' => $id]);
                    }
                }
            } elseif ($action === 'end') {
                $end = $this->date($d, 'effective_to');
                if ($row->effective_from > $today || $end < $today || ($row->effective_to !== null && $end >= $row->effective_to)) {
                    $this->fail('effective_to', 'end_invalid');
                }
                $target->update(['original_to' => $end, 'effective_to' => $end, 'updated_at' => now()]);
            } elseif ($action === 'cancel') {
                $target->update(['cancelled_at' => now(), 'updated_at' => now()]);
                $live = (clone $series)->whereNull('cancelled_at');
                $prev = (clone $live)->where('effective_to', Carbon::parse($row->effective_from)->subDay()->toDateString())->first();
                if ($prev && ($prev->original_to === null || $prev->original_to >= $row->effective_from)) {
                    $end = $prev->original_to;
                    $next = (clone $live)->where('effective_from', '>', $row->effective_from)->min('effective_from');
                    if ($next && ($end === null || $end >= $next)) {
                        $end = Carbon::parse($next)->subDay()->toDateString();
                    }
                    (clone $series)->where('id', $prev->id)->update(['effective_to' => $end, 'updated_at' => now()]);
                    $restored = ['id' => $prev->id, 'before' => $prev->effective_to, 'after' => $end];
                }
            } else {
                throw self::deny(404, 'not_found');
            }
            $this->audited("work_policy.$type.$action", $model::query()->findOrFail($id), $before, $this->policyRow($type, $target->first()) + ['restored_predecessor' => $restored], $actor, $reason);
        });
    }

    // ---- employee assignments and settings ----
    public function assignments(User $actor, ?int $employeeId, string $q = '', int $page = 1, int $perPage = 25): array
    {
        $this->readable($actor);
        $page = max(1, min($page, 100000));
        $perPage = max(1, min($perPage, 100));
        $q = trim(mb_substr($q, 0, 60));
        $base = fn () => DB::table('employee_work_assignments as a')->join('work_schedules as s', 's.id', '=', 'a.work_schedule_id')->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->where('a.company_id', $actor->company_id)->where('e.company_id', $actor->company_id)->when($employeeId, fn ($x) => $x->where('a.employee_id', $employeeId))
            ->when($q !== '', fn ($x) => $x->where(fn ($y) => $y->where('e.first_name', 'like', "%$q%")->orWhere('e.last_name', 'like', "%$q%")->orWhere('e.employee_number', 'like', "%$q%")));
        $total = $base()->count();
        $rows = $base()->orderBy('e.first_name')->orderBy('e.id')->orderByDesc('a.effective_from')->orderBy('a.id')->offset(($page - 1) * $perPage)->limit($perPage)
            ->get(['a.id', 'a.employee_id', 'a.work_schedule_id', 'a.effective_from', 'a.effective_to', 'a.reason', 's.name as schedule_name', 's.name_ar as schedule_name_ar', 'e.first_name', 'e.last_name']);

        return ['data' => $rows->map(fn ($r) => ['id' => $r->id, 'employee_id' => $r->employee_id, 'employee_name' => trim($r->first_name.' '.$r->last_name), 'work_schedule_id' => $r->work_schedule_id, 'schedule_name' => $r->schedule_name, 'schedule_name_ar' => $r->schedule_name_ar,
            'effective_from' => $r->effective_from, 'effective_to' => $r->effective_to, 'reason' => $r->reason])->all(), 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]];
    }

    public function assign(User $actor, array $d): array
    {
        return DB::transaction(function () use ($actor, $d) {
            $actor = $this->begin($actor, 'work_policies.assignments.manage');
            $c = $actor->company_id;
            $today = self::today($c);
            $ids = $d['employee_ids'] ?? null;
            if (! is_array($ids) || $ids === [] || count($ids) > 200) {
                $this->fail('employee_ids', 'employees_required');
            }
            $ids = array_values(array_unique(array_map('intval', $ids)));
            sort($ids);
            $s = DB::table('work_schedules')->where('company_id', $c)->where('id', (int) ($d['work_schedule_id'] ?? 0))->lockForUpdate()->first();
            if (! $s) {
                $this->fail('work_schedule_id', 'schedule_invalid');
            }
            if (! $s->is_active) {
                $this->fail('work_schedule_id', 'schedule_inactive');
            }
            if ($s->kind === 'temporary') {
                // The seasonal schedule applies to every employee by itself. It is never assigned individually.
                $this->fail('work_schedule_id', 'seasonal_not_assignable');
            }
            [$from, $to] = $this->range($d, $today);
            if ($from < $s->effective_from || ($s->effective_to !== null && ($to === null || $to > $s->effective_to))) {
                $this->fail('effective_from', 'assignment_outside_schedule');
            }
            $reason = $this->reason($d);
            $created = [];
            foreach ($ids as $eid) {
                $this->employee($actor, $eid);
                $cut = $this->place('employee_work_assignments', ['company_id' => $c, 'employee_id' => $eid], $from, $to, $today);
                $id = DB::table('employee_work_assignments')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $c, 'employee_id' => $eid, 'work_schedule_id' => $s->id, 'reason' => $reason, 'effective_from' => $from, 'effective_to' => $to, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()] + $cut);
                $this->audited('work_policy.assignment.created', EmployeeWorkAssignment::query()->findOrFail($id), null, ['employee_id' => $eid, 'work_schedule_id' => $s->id, 'effective_from' => $from, 'effective_to' => $to], $actor, $reason);
                $created[] = $id;
            }

            return $created;
        });
    }

    public function endAssignment(User $actor, int $id, array $d): void
    {
        DB::transaction(function () use ($actor, $id, $d) {
            $actor = $this->begin($actor, 'work_policies.assignments.manage');
            $today = self::today($actor->company_id);
            $a = DB::table('employee_work_assignments')->where('company_id', $actor->company_id)->where('id', $id)->lockForUpdate()->first();
            if (! $a) {
                throw self::deny(404, 'not_found');
            }
            $to = $this->date($d, 'effective_to');
            if ($to < $a->effective_from || $to < $today || ($a->effective_to !== null && $to >= $a->effective_to)) {
                $this->fail('effective_to', 'end_invalid');
            }
            DB::table('employee_work_assignments')->where('id', $id)->update(['effective_to' => $to, 'updated_at' => now()]);
            $this->audited('work_policy.assignment.ended', EmployeeWorkAssignment::query()->findOrFail($id), ['effective_to' => $a->effective_to], ['effective_to' => $to], $actor, $this->reason($d));
        });
    }

    /** Minimal picker data (id, number, name). No contact, personal or pay data. */
    public function employeeOptions(User $actor, string $q): array
    {
        $this->readable($actor);
        $q = trim(mb_substr($q, 0, 60));
        $rows = DB::table('employees')->where('company_id', $actor->company_id)->whereNull('deleted_at')->where('employment_status', '!=', 'terminated')
            ->when($q !== '', fn ($x) => $x->where(fn ($y) => $y->where('first_name', 'like', "%$q%")->orWhere('last_name', 'like', "%$q%")->orWhere('employee_number', 'like', "%$q%")))
            ->orderBy('first_name')->orderBy('id')->limit(50)->get(['id', 'employee_number', 'first_name', 'last_name']);

        return ['data' => $rows->map(fn ($e) => ['id' => $e->id, 'number' => $e->employee_number, 'name' => trim($e->first_name.' '.$e->last_name)])->all()];
    }

    public function employeeSettings(User $actor, int $employeeId): array
    {
        $this->readable($actor);
        $this->employee($actor, $employeeId);
        $c = $actor->company_id;
        $out = ['payment_basis' => DB::table('employee_work_settings')->where('company_id', $c)->where('employee_id', $employeeId)->orderByDesc('effective_from')->get(['id', 'payment_basis', 'hourly_eligible_start', 'effective_from', 'effective_to', 'reason'])->all()];
        if (PermissionResolver::has($actor, 'work_policies.overtime_multiplier.view')) {
            $out['overtime_multiplier'] = DB::table('employee_overtime_multipliers')->where('company_id', $c)->where('employee_id', $employeeId)->orderByDesc('effective_from')->get(['id', 'multiplier', 'effective_from', 'effective_to', 'reason'])->map(function ($r) {
                $r->multiplier = bcadd((string) $r->multiplier, '0', 3);

                return $r;
            })->all();
        }

        return ['data' => $out];
    }

    public function setPaymentBasis(User $actor, int $employeeId, array $d): int
    {
        return DB::transaction(function () use ($actor, $employeeId, $d) {
            $actor = $this->begin($actor, 'work_policies.assignments.manage');
            $c = $actor->company_id;
            $this->employee($actor, $employeeId);
            $today = self::today($c);
            [$from, $to] = $this->range($d, $today);
            $basis = $this->enum($d, 'payment_basis', ['monthly', 'hourly'], 'monthly');
            $start = $basis === 'hourly' ? $this->time($d, 'hourly_eligible_start') : null;
            if ($basis === 'monthly' && ($d['hourly_eligible_start'] ?? null)) {
                $this->fail('hourly_eligible_start', 'hourly_only');
            }
            $before = DB::table('employee_work_settings')->where('company_id', $c)->where('employee_id', $employeeId)->orderByDesc('effective_from')->first();
            $cut = $this->place('employee_work_settings', ['company_id' => $c, 'employee_id' => $employeeId], $from, $to, $today);
            $id = DB::table('employee_work_settings')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $c, 'employee_id' => $employeeId, 'payment_basis' => $basis, 'hourly_eligible_start' => $start, 'reason' => $this->reason($d),
                'effective_from' => $from, 'effective_to' => $to, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()] + $cut);
            $this->audited('work_policy.payment_basis.set', EmployeeWorkSetting::query()->findOrFail($id), $before ? ['payment_basis' => $before->payment_basis, 'hourly_eligible_start' => $before->hourly_eligible_start, 'effective_from' => $before->effective_from] : null,
                ['employee_id' => $employeeId, 'payment_basis' => $basis, 'hourly_eligible_start' => $start, 'effective_from' => $from, 'effective_to' => $to], $actor, $this->reason($d));

            return $id;
        });
    }

    /** Financial self-modification protection: an employee-linked user never changes their own multiplier. Another authorized user must. */
    private function noSelfMultiplier(User $actor, object $emp): void
    {
        if ($emp->user_id !== null && (int) $emp->user_id === (int) $actor->id) {
            throw self::deny(403, 'self_multiplier');
        }
    }

    /**
     * Cancels an assignment, a payment basis or a multiplier that has not started yet (or starts today). It is the correction path: cancel, then enter the right value.
     * Rows that started before today are history and are never cancelled here. A version that had cut off its predecessor gives the days back.
     */
    public function cancel(User $actor, string $kind, int $id, array $d = [], ?int $employeeId = null): void
    {
        $map = [
            'assignment' => ['employee_work_assignments', 'work_policies.assignments.manage', 'work_policy.assignment.cancelled', EmployeeWorkAssignment::class],
            'basis' => ['employee_work_settings', 'work_policies.assignments.manage', 'work_policy.payment_basis.cancelled', EmployeeWorkSetting::class],
            'multiplier' => ['employee_overtime_multipliers', 'work_policies.overtime_multiplier.manage', 'work_policy.overtime_multiplier.cancelled', EmployeeOvertimeMultiplier::class],
        ];
        [$table, $perm, $action, $model] = $map[$kind];
        DB::transaction(function () use ($actor, $id, $d, $kind, $table, $perm, $action, $model, $employeeId) {
            $actor = $this->begin($actor, $perm);
            $c = $actor->company_id;
            $row = DB::table($table)->where('company_id', $c)->where('id', $id)->when($employeeId !== null, fn ($q) => $q->where('employee_id', $employeeId))->lockForUpdate()->first();
            if (! $row) {
                throw self::deny(404, 'not_found');
            }
            if ($kind === 'multiplier') {
                $this->noSelfMultiplier($actor, $this->employee($actor, $row->employee_id));
            }
            if ($row->effective_from < self::today($c)) {
                $this->fail('effective_from', 'history_locked');
            }
            $before = $kind === 'multiplier' ? ['multiplier' => bcadd((string) $row->multiplier, '0', 3), 'effective_from' => $row->effective_from, 'effective_to' => $row->effective_to] : ['effective_from' => $row->effective_from, 'effective_to' => $row->effective_to];
            $scope = ['company_id' => $c, 'employee_id' => $row->employee_id];
            $m = $model::query()->findOrFail($id);
            DB::table($table)->where('id', $id)->delete();
            $restored = null;
            // Give back only what this entry cut short: its predecessor must still end the day before, and the restored end never overlaps a later entry or passes the schedule's own end.
            $pred = $row->trimmed_id ? DB::table($table)->where($scope)->where('id', $row->trimmed_id)->lockForUpdate()->first() : null;
            if ($pred && $pred->effective_to === Carbon::parse($row->effective_from)->subDay()->toDateString()) {
                $to = $row->trimmed_prev_to;
                if ($kind === 'assignment') {
                    $end = DB::table('work_schedules')->where('company_id', $c)->where('id', $pred->work_schedule_id)->value('effective_to');
                    if ($end !== null && ($to === null || $to > $end)) {
                        $to = $end;
                    }
                }
                $originalEnd = $to;
                $next = DB::table($table)->where($scope)->where('effective_from', '>', $pred->effective_to)->min('effective_from');
                if ($next !== null && ($to === null || $to >= $next)) {
                    $to = Carbon::parse($next)->subDay()->toDateString();
                }
                if ($to === null || $to > $pred->effective_to) {
                    DB::table($table)->where('id', $pred->id)->update(['effective_to' => $to, 'updated_at' => now()]);
                    $restored = ['id' => $pred->id, 'effective_to' => $to];
                    // Carry restoration through a later entry that had cut the cancelled row.
                    if ($next !== null && $to === Carbon::parse($next)->subDay()->toDateString() && ($originalEnd === null || $originalEnd >= $next)) {
                        DB::table($table)->where($scope)->where('effective_from', $next)->where('trimmed_id', $id)
                            ->update(['trimmed_id' => $pred->id, 'trimmed_prev_to' => $originalEnd, 'updated_at' => now()]);
                    }
                }
            }
            $this->audited($action, $m, $before + ['employee_id' => $row->employee_id, 'restored_predecessor' => $restored], null, $actor, $this->reason($d));
        });
    }

    public function setMultiplier(User $actor, int $employeeId, array $d): int
    {
        return DB::transaction(function () use ($actor, $employeeId, $d) {
            $actor = $this->begin($actor, 'work_policies.overtime_multiplier.manage');
            $c = $actor->company_id;
            $emp = $this->employee($actor, $employeeId);
            $this->noSelfMultiplier($actor, $emp);
            $today = self::today($c);
            [$from, $to] = $this->range($d, $today);
            $mult = $this->dec($d['multiplier'] ?? null, 'multiplier');
            $before = DB::table('employee_overtime_multipliers')->where('company_id', $c)->where('employee_id', $employeeId)->orderByDesc('effective_from')->first();
            $cut = $this->place('employee_overtime_multipliers', ['company_id' => $c, 'employee_id' => $employeeId], $from, $to, $today);
            $id = DB::table('employee_overtime_multipliers')->insertGetId(['uuid' => (string) Str::uuid(), 'company_id' => $c, 'employee_id' => $employeeId, 'multiplier' => $mult, 'reason' => $this->reason($d),
                'effective_from' => $from, 'effective_to' => $to, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()] + $cut);
            // The audit trail is restricted like the setting itself (see AuditVisibility): only holders of audit_logs.view read it.
            $this->audited('work_policy.overtime_multiplier.set', EmployeeOvertimeMultiplier::query()->findOrFail($id), $before ? ['multiplier' => (string) $before->multiplier, 'effective_from' => $before->effective_from] : null,
                ['employee_id' => $employeeId, 'multiplier' => $mult, 'effective_from' => $from, 'effective_to' => $to], $actor, $this->reason($d));

            return $id;
        });
    }

    // ---- holidays (existing company_holidays table, extended additively) ----
    public function holidays(User $actor): array
    {
        $this->readable($actor);

        return ['data' => DB::table('company_holidays')->where('company_id', $actor->company_id)->whereNull('deleted_at')->orderBy('start_date')->get()
            ->map(fn ($h) => ['id' => $h->id, 'name' => $h->name, 'name_ar' => $h->name_ar, 'start_date' => substr((string) $h->start_date, 0, 10), 'end_date' => substr((string) $h->end_date, 0, 10), 'is_active' => (bool) $h->is_active, 'kind' => $h->kind, 'confirmation_status' => $h->confirmation_status, 'confirmed_at' => $h->confirmed_at])->all()];
    }

    /** D08: calendar readiness for the current and next year, and a preview of what a Ramadan date change would touch. */
    public function ramadanReadiness(User $actor): array
    {
        $this->readable($actor);
        $today = self::today($actor->company_id);
        $rules = app(BalancePolicyService::class)->resolve($actor->company_id, $today)?->rules;
        $svc = app(RamadanCalendarService::class);
        $year = (int) substr($today, 0, 4);
        if (! $rules) {
            return ['policy' => false, 'years' => []];
        }

        return ['policy' => true, 'mode' => $rules['ramadan_mode'], 'years' => [$year => $svc->yearStatus($actor->company_id, $rules, $year), $year + 1 => $svc->yearStatus($actor->company_id, $rules, $year + 1)], 'windows' => $svc->windows($actor->company_id, $rules)];
    }

    public function ramadanImpact(User $actor, array $d): array
    {
        $this->readable($actor);
        $old = isset($d['id']) ? DB::table('company_holidays')->where('company_id', $actor->company_id)->where('kind', 'ramadan')->where('id', $d['id'])->first() : null;
        $new = isset($d['start_date'], $d['end_date']) ? ['from' => $this->date($d, 'start_date'), 'to' => $this->date($d, 'end_date')] : null;

        return ['impact' => app(RamadanCalendarService::class)->impact($actor->company_id, $old ? ['from' => substr((string) $old->start_date, 0, 10), 'to' => substr((string) $old->end_date, 0, 10)] : null, $new)];
    }

    public function saveHoliday(User $actor, ?int $id, array $d): int
    {
        return DB::transaction(function () use ($actor, $id, $d) {
            $actor = $this->begin($actor, 'work_policies.manage');
            $c = $actor->company_id;
            // R05/D08: a calendar change and a permission approval take the same tenant lock, so a request cannot finalize
            // against a calendar that is being corrected underneath it.
            DB::table('companies')->where('id', $c)->lockForUpdate()->first();
            $old = $id ? DB::table('company_holidays')->where('company_id', $c)->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first() : null;
            if ($id && ! $old) {
                throw self::deny(404, 'not_found');
            }
            $cur = $old ? ['name' => $old->name, 'name_ar' => $old->name_ar, 'start_date' => substr((string) $old->start_date, 0, 10), 'end_date' => substr((string) $old->end_date, 0, 10), 'is_active' => (bool) $old->is_active, 'kind' => $old->kind, 'confirmation_status' => $old->confirmation_status] : [];
            $m = $d + $cur;
            $name = trim((string) ($m['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255) {
                $this->fail('name', 'required');
            }
            $nameAr = isset($m['name_ar']) ? trim((string) $m['name_ar']) : '';
            if (mb_strlen($nameAr) > 255) {
                $this->fail('name_ar', 'number_range');
            }
            $start = $this->date($m, 'start_date');
            $end = $this->date($m, 'end_date', false) ?? $start;
            $kind = $old ? $old->kind : ($m['kind'] ?? 'holiday');
            if (! in_array($kind, ['holiday', 'ramadan'], true) || ($old && isset($d['kind']) && $d['kind'] !== $old->kind)) {
                $this->fail('kind', 'invalid');
            }
            // D08: a new Ramadan entry is tentative unless HR explicitly confirms it. Dates are never presented as confirmed on their own.
            $status = $kind === 'ramadan' ? ($m['confirmation_status'] ?? 'tentative') : 'confirmed';
            if (! in_array($status, ['tentative', 'confirmed'], true)) {
                $this->fail('confirmation_status', 'invalid');
            }
            if ($kind === 'holiday' && $old && $cur['start_date'] <= self::today($c)) {
                // A holiday that has started is part of past results (leave days, future attendance checks). Its dates and active state are fixed; only the names can change.
                if ($start !== $cur['start_date'] || $end !== $cur['end_date']) {
                    $this->fail('start_date', 'holiday_started');
                }
                if (array_key_exists('is_active', $d) && ! $this->bool($d, 'is_active', true)) {
                    $this->fail('is_active', 'holiday_started');
                }
            }
            if ($end < $start) {
                $this->fail('end_date', 'dates_order');
            }
            if (DB::table('company_holidays')->where('company_id', $c)->where('name', $name)->where('start_date', $start)->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                $this->fail('name', 'holiday_exists');
            }
            if ($kind === 'ramadan') {
                if (Carbon::parse($start)->diffInDays(Carbon::parse($end)) + 1 > 31) {
                    $this->fail('end_date', 'dates_order');
                }
                if (DB::table('company_holidays')->where('company_id', $c)->where('kind', 'ramadan')->where('is_active', true)->whereNull('deleted_at')->when($id, fn ($q) => $q->where('id', '!=', $id))->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists() && $this->bool($m, 'is_active', true)) {
                    $this->fail('start_date', 'holiday_exists');
                }
            }
            $row = ['name' => $name, 'name_ar' => $nameAr === '' ? null : $nameAr, 'start_date' => $start, 'end_date' => $end, 'days_count' => (int) Carbon::parse($start)->diffInDays(Carbon::parse($end)) + 1, 'year' => (int) substr($start, 0, 4),
                'is_active' => $this->bool($m, 'is_active', true), 'updated_at' => now(), 'kind' => $kind, 'confirmation_status' => $status];
            if ($status === 'confirmed' && (! $old || $old->confirmation_status !== 'confirmed') && $kind === 'ramadan') {
                $row += ['confirmed_at' => now(), 'confirmed_by' => $actor->id];
            }
            if ($old) {
                DB::table('company_holidays')->where('id', $id)->update($row);
            } else {
                $id = DB::table('company_holidays')->insertGetId($row + ['uuid' => (string) Str::uuid(), 'company_id' => $c, 'created_at' => now()]);
            }
            $this->audited($old ? 'work_policy.holiday.updated' : 'work_policy.holiday.created', CompanyHoliday::withoutGlobalScopes()->findOrFail($id), $old ? $cur : null, ['name' => $name, 'start_date' => $start, 'end_date' => $end, 'is_active' => $row['is_active'], 'kind' => $kind, 'confirmation_status' => $status], $actor);
            if ($kind === 'ramadan') {
                // Prior approvals and settlements are never rewritten. The change is reviewed and recorded for HR.
                $ramadan = app(RamadanCalendarService::class);
                $oldSpan = $old && $cur['is_active'] ? ['from' => $cur['start_date'], 'to' => $cur['end_date']] : null;
                $newSpan = $row['is_active'] ? ['from' => $start, 'to' => $end] : null;
                $impact = $ramadan->impact($c, $oldSpan, $newSpan);
                if ($impact['pending_permission_requests'] + $impact['approved_permission_requests'] > 0) {
                    BalanceReviewItem::raise($c, 'ramadan_calendar_change_impact', "ramadan-change:$id:".now()->format('YmdHis'), ['holiday_id' => $id, 'impact' => $impact, 'from' => $start, 'to' => $end, 'status' => $status]);
                }
                // R05/D08: every pending request the correction touches gets its own item naming that request, so the hold is
                // reviewable one request at a time. Approval revalidates against this calendar and refuses while it applies.
                foreach ($this->affectedPendingPermissions($c, array_values(array_filter([$oldSpan, $newSpan]))) as $pending) {
                    BalanceReviewItem::raise($c, 'ramadan_calendar_change_impact', "ramadan-request:{$pending->id}:$id",
                        ['holiday_id' => $id, 'permission_request_id' => (int) $pending->id, 'employee_id' => (int) $pending->employee_id, 'date' => substr((string) $pending->date, 0, 10), 'from' => $start, 'to' => $end, 'status' => $status]);
                }
            }

            return $id;
        });
    }

    public function context(User $actor): array
    {
        $this->readable($actor);
        $protected = DB::getDriverName() === 'pgsql' && DB::selectOne("select 1 as ok from pg_constraint where conname = 'employee_work_assignments_no_overlap'") !== null;

        return ['data' => ['today' => self::today($actor->company_id), 'db_overlap_protection' => $protected]];
    }

    // ---- what applied on a date (read model for future attendance processing) ----
    public function resolve(User $actor, int $employeeId, string $date): array
    {
        $this->readable($actor);
        $this->employee($actor, $employeeId);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || Carbon::createFromFormat('Y-m-d', $date)->format('Y-m-d') !== $date) {
            $this->fail('date', 'date_invalid');
        }
        $c = $actor->company_id;
        $out = $this->effectiveFor($c, $employeeId, $date);
        if ($out['payment_basis'] !== 'hourly' && PermissionResolver::has($actor, 'work_policies.overtime_multiplier.view')) {
            $m = DB::table('employee_overtime_multipliers')->where('company_id', $c)->where('employee_id', $employeeId)->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))->first();
            $out['overtime_multiplier'] = $m ? bcadd((string) $m->multiplier, '0', 3) : '1.000';
        }

        return ['data' => $out];
    }

    /** Internal accounting context; contains no salary or financial multiplier. */
    public function effectiveFor(int $c, int $employeeId, string $date): array
    {
        abort_unless(DB::table('employees')->where('company_id', $c)->where('id', $employeeId)->whereNull('deleted_at')->exists(), 404);
        $on = fn (string $t, array $w = []) => DB::table($t)->where('company_id', $c)->where($w)->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date));
        // Precedence (kept simple, no engine): 1 tenant seasonal schedule, 2 ordinary individual assignment, 3 tenant default.
        // A schedule counts only if it is not cancelled and covers the date. Expired schedules keep resolving for the dates they covered.
        $valid = fn ($r) => $r && $r->is_active && $r->effective_from <= $date && ($r->effective_to === null || $r->effective_to >= $date);
        $byAssignment = fn () => DB::table('employee_work_assignments as a')->join('work_schedules as s', 's.id', '=', 'a.work_schedule_id')->where('a.company_id', $c)->where('s.company_id', $c)
            ->where('a.employee_id', $employeeId)->where('a.effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('a.effective_to')->orWhere('a.effective_to', '>=', $date))
            ->orderBy('a.id')->get(['s.*'])->first($valid);
        $byTenant = fn (array $w) => DB::table('work_schedules')->where('company_id', $c)->where($w)->where('is_active', true)->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderBy('id')->get()->first($valid);
        $sch = null;
        $source = null;
        foreach ([['temporary', fn () => $byTenant(['kind' => 'temporary'])], ['assignment', $byAssignment], ['default', fn () => $byTenant(['kind' => 'standard', 'is_default' => true])]] as [$src, $fn]) {
            if ($sch = $fn()) {
                $source = $src;
                break;
            }
        }
        $basis = $on('employee_work_settings', ['employee_id' => $employeeId])->first();
        $hourly = $basis && $basis->payment_basis === 'hourly';
        $pol = fn (string $t) => ($r = $on(self::POLICIES[$t][1])->whereNull('cancelled_at')->first()) ? $this->policyRow($t, $r) : null;
        $out = [
            'employee_id' => $employeeId, 'date' => $date,
            'schedule' => $sch ? $this->scheduleRow($sch) + ['source' => $source] : null,
            'is_working_day' => $sch ? in_array((int) Carbon::parse($date)->dayOfWeek, json_decode($sch->working_days, true), true) : null,
            'is_public_holiday' => DB::table('company_holidays')->where('company_id', $c)->whereNull('deleted_at')->where('kind', 'holiday')->where('is_active', true)->where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists(),
            'payment_basis' => $basis ? $basis->payment_basis : 'monthly', 'hourly_eligible_start' => $hourly ? $basis->hourly_eligible_start : null,
            'lateness' => $hourly ? null : $pol('lateness'), 'overtime' => $hourly ? null : $pol('overtime'), 'midday' => $pol('midday'), 'hourly' => $hourly ? $pol('hourly') : null,
        ];

        return $out;
    }

    /**
     * R05: the pending permission requests a Ramadan calendar change can affect, identified by exact request so each
     * one is held and reviewed individually rather than as an aggregate count.
     *
     * @param  list<array{from:string,to:string}>  $spans
     */
    private function affectedPendingPermissions(int $companyId, array $spans): Collection
    {
        if ($spans === []) {
            return collect();
        }

        return DB::table('permission_requests')->where('company_id', $companyId)->where('status', 'pending')
            ->where(function ($q) use ($spans) {
                foreach ($spans as $span) {
                    $q->orWhereBetween('date', [$span['from'], $span['to']]);
                }
            })->orderBy('id')->get(['id', 'employee_id', 'date']);
    }
}
