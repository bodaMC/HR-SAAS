<?php

namespace App\Services\Attendance;

use App\Models\Company;
use App\Models\User;
use App\Organization\OrgService;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\AuditVisibility;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AttendanceIntake
{
    private const SOURCE = 'daily_excel';

    public function __construct(private AttendanceWorkbook $workbook, private AuditLogger $audit, private TenantContext $tenant, private AttendanceCorrections $corrections) {}

    public function authorize(User $actor, string $permission = 'attendance.view', bool $lock = false): void
    {
        if ($lock) {
            Company::withoutGlobalScopes()->whereKey($actor->company_id)->lockForUpdate()->firstOrFail();
        }
        PermissionResolver::flush();
        $fresh = User::withoutGlobalScopes()->findOrFail($actor->id);
        abort_unless($fresh->is_active && ! $fresh->trashed() && ! $fresh->isSuperAdmin()
            && $fresh->company_id === $this->tenant->id() && PermissionResolver::has($fresh, $permission), 403);
    }

    public function preview(User $actor, UploadedFile $file, string $date): array
    {
        $this->authorize($actor, 'attendance.import.manage');
        $this->validateDate($actor, $date);
        $source = $this->workbook->parse($file);
        $id = (string) Str::uuid();
        $review = $this->review($actor->company_id, $date, $source);
        DB::table('attendance_previews')->where('company_id', $actor->company_id)->where('expires_at', '<=', now()->toIso8601String())->delete();
        DB::table('attendance_previews')->insert([
            'id' => $id, 'company_id' => $actor->company_id, 'actor_id' => $actor->id,
            'attendance_date' => $date, 'source' => self::json($source), 'expires_at' => now()->addMinutes(30)->toIso8601String(),
        ]);

        return $this->previewResponse($id, $date, $source, $review);
    }

    public function refresh(User $actor, string $id): array
    {
        $this->authorize($actor, 'attendance.import.manage');
        $preview = $this->storedPreview($actor, $id);
        $source = json_decode($preview->source, true, flags: JSON_THROW_ON_ERROR);

        return $this->previewResponse($id, $preview->attendance_date, $source, $this->review($actor->company_id, $preview->attendance_date, $source));
    }

    private function previewResponse(string $id, string $date, array $source, array $review): array
    {
        return [
            'id' => $id, 'date' => $date, 'token' => $review['token'], 'revision' => $review['revision'],
            'format' => $source['format'], 'groups' => $source['groups'], 'blank' => $source['blank'],
            'coverage_gap' => $review['coverage_gap'], 'expected' => count($review['roster']),
            'same_file' => $review['already_applied'], 'rows' => array_values($review['rows']),
        ];
    }

    private function storedPreview(User $actor, string $id): object
    {
        return $this->scoped('attendance_previews', $actor->company_id)->where('actor_id', $actor->id)
            ->where('id', $id)->where('expires_at', '>', now()->toIso8601String())->first() ?? abort(404);
    }

    public function apply(User $actor, string $id, array $input): array
    {
        $company = $actor->company_id;
        $decisions = $this->decisions($input);
        $payload = hash('sha256', self::json([$actor->id, $id, $input['token'], $input['plan_token'], (bool) $input['partial'], $decisions]));

        return DB::transaction(function () use ($actor, $company, $id, $input, $decisions, $payload) {
            $this->authorize($actor, 'attendance.import.manage', true);
            $receipt = $this->scoped('attendance_apply_receipts', $company)->where('request_key', $input['request_key'])->first();
            if ($receipt) {
                AttendanceWorkbook::check(hash_equals($receipt->payload_hash, $payload), 'idempotency_conflict', 409);

                return $this->result($company, $receipt->import_id, true);
            }

            $preview = $this->storedPreview($actor, $id);
            AttendanceWorkbook::check(hash_equals($this->planToken($id, $input['token'], $decisions), $input['plan_token']), 'preview_stale', 409);
            $source = json_decode($preview->source, true, flags: JSON_THROW_ON_ERROR);
            AttendanceWorkbook::check(hash_equals($source['fingerprint'], AttendanceWorkbook::fingerprint($source['rows'])), 'preview_stale', 409);
            $date = $preview->attendance_date;
            $this->validateDate($actor, $date);
            $review = $this->review($company, $date, $source, true);
            $same = $review['same_file'];
            if ($same && ! $same->unresolved_count) {
                // A previously accepted snapshot remains an idempotent retry even after another export.
                $this->receipt($company, $input['request_key'], $payload, $same->id);

                return $this->result($company, $same->id, true);
            }
            AttendanceWorkbook::check(hash_equals($review['token'], $input['token']), 'preview_stale', 409);
            [$planned, $mapped, $unresolved, $gap] = $this->planRows($review, $decisions);
            if ($same && $unresolved >= $same->unresolved_count && $gap >= $same->coverage_gap) {
                $this->receipt($company, $input['request_key'], $payload, $same->id);

                return $this->result($company, $same->id, true);
            }
            AttendanceWorkbook::check(! $same || $same->revision === $review['revision'], 'superseded_partial', 409);
            AttendanceWorkbook::check(($unresolved === 0 && $gap === 0) || (bool) $input['partial'], 'partial_required');
            AttendanceWorkbook::check(count($mapped) > 0 || (bool) $input['partial'], 'partial_required');

            $batch = DB::table('attendance_imports')->insertGetId([
                'company_id' => $company, 'actor_id' => $actor->id, 'attendance_date' => $date, 'source_kind' => self::SOURCE,
                'format' => $source['format'], 'file_hash' => $source['hash'], 'row_fingerprint' => $source['fingerprint'],
                'revision' => $review['revision'] + 1, 'full_company' => true, 'groups' => self::json($source['groups']),
                'blank_count' => $source['blank'], 'row_count' => count($planned), 'mapped_count' => count($mapped),
                'unresolved_count' => $unresolved, 'coverage_gap' => $gap, 'created_at' => now()->toIso8601String(),
            ]);
            $originals = $same ? DB::table('attendance_import_rows')->where('import_id', $same->id)
                ->selectRaw('source_row, coalesce(original_row_id, id) as original')->pluck('original', 'source_row') : [];
            foreach ($planned as $item) {
                $this->persistRow($actor, $date, $batch, $item, $review['mappings'][$item['row']['identity']] ?? null,
                    $review['roster'][$item['employee']] ?? null, $originals[$item['number']] ?? null);
            }
            $this->audit($actor, 'attendance.import_applied', null, [
                'import_id' => $batch, 'revision' => $review['revision'] + 1, 'mapped' => count($mapped), 'unresolved' => $unresolved, 'coverage_gap' => $gap,
            ]);
            $this->receipt($company, $input['request_key'], $payload, $batch);

            return $this->result($company, $batch, false);
        }, 3);
    }

    public function plan(User $actor, string $id, array $input): array
    {
        $this->authorize($actor, 'attendance.import.manage');
        $preview = $this->storedPreview($actor, $id);
        $source = json_decode($preview->source, true, flags: JSON_THROW_ON_ERROR);
        AttendanceWorkbook::check($source['groups'] === [] || (bool) ($input['groups_confirmed'] ?? false), 'attendance_groups');
        $review = $this->review($actor->company_id, $preview->attendance_date, $source);
        AttendanceWorkbook::check(hash_equals($review['token'], $input['token']), 'preview_stale', 409);
        $decisions = $this->decisions($input);
        [$items, $mapped, $unresolved, $gap] = $this->planRows($review, $decisions);

        return [
            'token' => $this->planToken($id, $review['token'], $decisions),
            'mapped' => count($mapped), 'unresolved' => $unresolved, 'gap' => $gap,
            'rows' => array_map(fn ($item) => [
                'row' => $item['number'], 'outcome' => $item['outcome'],
                'name' => $item['row']['name'], 'employee' => $review['roster'][$item['employee']] ?? null,
                'prior_in' => $item['prior']?->clock_in, 'prior_out' => $item['prior']?->clock_out,
                'incoming_in' => $item['row']['clock_in'], 'incoming_out' => $item['row']['clock_out'],
                'effective_in' => self::advances($item['outcome']) ? $item['in'] : $item['prior']?->clock_in,
                'effective_out' => self::advances($item['outcome']) ? $item['out'] : $item['prior']?->clock_out,
            ], $items),
        ];
    }

    private function decisions(array $input): array
    {
        $choices = collect($input['decisions'])->map(fn ($row) => [
            'row' => (int) $row['row'], 'employee_id' => isset($row['employee_id']) ? (int) $row['employee_id'] : null,
            'replace' => (bool) ($row['replace'] ?? false), 'skip' => (bool) ($row['skip'] ?? false),
            'manual' => (bool) ($row['manual'] ?? false),
        ])->keyBy('row')->sortKeys()->all();
        AttendanceWorkbook::check(count($choices) === count($input['decisions']), 'invalid_decision');

        return $choices;
    }

    private function planToken(string $id, string $review, array $decisions): string
    {
        return hash_hmac('sha256', self::json([$id, $review, $decisions]), config('app.key') ?? throw new \LogicException('App key required'));
    }

    private function planRows(array $review, array $decisions): array
    {
        AttendanceWorkbook::check(! array_diff_key($decisions, $review['rows']), 'invalid_decision');

        $selections = [];
        foreach ($review['rows'] as $number => $row) {
            $choice = $decisions[$number] ?? null;
            $employee = isset($choice['employee_id']) ? (int) $choice['employee_id'] : ($row['mapped']['id'] ?? null);
            if ($choice['skip'] ?? false) {
                AttendanceWorkbook::check(! isset($choice['employee_id']) && ! $choice['replace'], 'invalid_decision');

                continue;
            }
            if ($employee !== null && $choice && isset($choice['employee_id'])) {
                $target = $review['roster'][$employee] ?? null;
                if (! $target || (! $choice['manual'] && ! self::related($row['name'], $target['name']))) {
                    throw new HttpResponseException(response()->json([
                        'code' => $target ? 'mapping_confirmation' : 'employee_ineligible', 'row' => $number,
                    ], 422));
                }
            }
            if ($row['issue'] === null && $employee !== null) {
                $selections[$number] = $employee;
            }
        }
        $duplicates = array_count_values($selections);
        $planned = [];
        $mapped = [];
        $unresolved = 0;
        foreach ($review['rows'] as $number => $row) {
            $employee = $selections[$number] ?? null;
            $prior = $employee === null ? null : ($review['days'][$employee] ?? null);
            $replace = (bool) ($decisions[$number]['replace'] ?? false);
            $incomingIn = $row['clock_in'];
            $incomingOut = $row['clock_out'];
            $change = self::change($prior, $incomingIn, $incomingOut);
            $in = $incomingIn ?? $prior?->clock_in;
            $out = $incomingOut ?? $prior?->clock_out;
            $protectedPunch = ($prior?->manual_in_id && $incomingIn !== null && $incomingIn !== $prior->clock_in)
                || ($prior?->manual_out_id && $incomingOut !== null && $incomingOut !== $prior->clock_out);
            $rejected = $prior && ($review['rejected'][$employee] ?? collect())->contains(function ($source) use ($incomingIn, $incomingOut, $prior) {
                $raw = json_decode($source->observation, true, flags: JSON_THROW_ON_ERROR);
                $decided = collect(json_decode($source->decision, true, flags: JSON_THROW_ON_ERROR)['impact'])
                    ->first(fn ($day) => $day['employee'] === $prior->employee_id && $day['date'] === $prior->attendance_date);

                return $raw['clock_in'] === $incomingIn && $raw['clock_out'] === $incomingOut && $decided
                    && $decided['projection']['clock_in'] === $prior->clock_in && $decided['projection']['clock_out'] === $prior->clock_out;
            });
            $outcome = match (true) {
                $row['issue'] !== null => $row['issue'],
                $employee === null => 'unmapped',
                $duplicates[$employee] > 1 => 'duplicate_employee',
                $rejected => 'rejected',
                $protectedPunch => 'manual_conflict',
                $in !== null && $out !== null && $out < $in => 'reversed_combination',
                $change === 'conflict' && ! $replace => 'conflict',
                default => $change,
            };
            if ($replace && ! $protectedPunch && ! $rejected) {
                AttendanceWorkbook::check($change === 'conflict' && $outcome === 'conflict', 'invalid_decision');
            }
            if ($change === 'conflict' && $replace && $outcome === 'conflict') {
                $outcome = ($incomingIn === null && $in !== null) || ($incomingOut === null && $out !== null) ? 'revised_retained' : 'revised';
            }
            $valid = $employee !== null && in_array($outcome, [...AttendanceCorrections::ACCEPTED, ...AttendanceCorrections::PENDING, 'rejected'], true);
            if ($valid) {
                $mapped[$employee] = true;
            }
            if (! in_array($outcome, ['new', 'unchanged', 'filled', 'revised', 'rejected'], true)) {
                $unresolved++;
            }
            $planned[] = compact('number', 'row', 'employee', 'prior', 'in', 'out', 'outcome', 'valid');
        }
        $gap = count(array_diff_key($review['roster'], $mapped));

        return [$planned, $mapped, $unresolved, $gap];
    }

    private function persistRow(User $actor, string $date, int $batch, array $item, ?object $mapping, ?array $person, ?int $original): void
    {
        ['number' => $number, 'row' => $row, 'employee' => $employee, 'prior' => $prior, 'in' => $in, 'out' => $out, 'outcome' => $outcome, 'valid' => $valid] = $item;
        $mappingId = null;
        $version = null;
        if ($valid) {
            $employeeIdentity = self::employeeIdentity($person);
            $new = ! $mapping || (int) $mapping->employee_id !== $employee || $mapping->employee_identity !== $employeeIdentity;
            $version = ($mapping->version ?? 0) + (int) $new;
            $identity = ['company_id' => $actor->company_id, 'source_kind' => self::SOURCE, 'identity' => $row['identity']];
            if ($new) {
                DB::table('attendance_mappings')->updateOrInsert($identity, [
                    'name' => $row['name'], 'department' => $row['department'], 'employee_id' => $employee,
                    'employee_identity' => $employeeIdentity, 'version' => $version, 'updated_at' => now()->toIso8601String(),
                ]);
            }
            $mappingId = $mapping->id ?? DB::table('attendance_mappings')->where($identity)->value('id');
            if ($new) {
                $this->audit($actor, 'attendance.mapping_confirmed',
                    $mapping ? ['employee_id' => $mapping->employee_id, 'version' => $mapping->version] : null,
                    ['mapping_id' => $mappingId, 'employee_id' => $employee, 'version' => $version]);
            }
        }

        $id = DB::table('attendance_import_rows')->insertGetId([
            'import_id' => $batch, 'source_row' => $number, 'identity' => $row['identity'],
            'original_row_id' => $original,
            'observation' => $original ? null : self::json(array_intersect_key($row, array_flip(['name', 'department', 'raw_in', 'raw_out', 'clock_in', 'clock_out', 'issue']))),
            'employee_id' => $valid ? $employee : null, 'mapping_id' => $mappingId, 'mapping_version' => $version,
            'prior_row_id' => $valid ? $prior?->source_row_id : null, 'outcome' => $outcome,
        ]);
        if (self::advances($outcome)) {
            DB::table('attendance_days')->updateOrInsert([
                'company_id' => $actor->company_id, 'employee_id' => $employee, 'attendance_date' => $date,
            ], [
                'source_row_id' => $id, 'clock_in' => $in, 'clock_out' => $out,
                'clock_in_row_id' => $row['clock_in'] === null || $prior?->manual_in_id ? $prior?->clock_in_row_id : $id,
                'clock_out_row_id' => $row['clock_out'] === null || $prior?->manual_out_id ? $prior?->clock_out_row_id : $id,
            ]);
        }
    }

    private function review(int $company, string $date, array $source, bool $lock = false): array
    {
        $rosterQuery = $this->eligible($company, $date);
        if ($lock) {
            $rosterQuery->lock('for update of employees');
        }
        $roster = $rosterQuery->orderBy('employees.id')->get()->mapWithKeys(fn ($employee) => [$employee->id => self::employee($employee)])->all();
        $names = collect($roster)->groupBy(fn ($employee) => AttendanceWorkbook::key($employee['name']));
        $keys = array_column($source['rows'], 'identity');
        $nameCounts = array_count_values(array_map(fn ($row) => AttendanceWorkbook::key($row['name']), $source['rows']));
        $keyCounts = array_count_values($keys);
        $mappings = $this->scoped('attendance_mappings', $company)->where('source_kind', self::SOURCE)
            ->whereIn('identity', $keys)->orderBy('id')->get()->keyBy('identity');
        $days = $this->scoped('attendance_days', $company)->where('attendance_date', $date)->get()->keyBy('employee_id');
        $revision = (int) $this->scoped('attendance_imports', $company)->where('attendance_date', $date)->max('revision');
        $same = $this->corrections->reports($company)->whereRaw('coalesce(report_override.active, true)')
            ->whereRaw('coalesce(report_override.attendance_date, imports.attendance_date) = ?', [$date])
            ->where('source_kind', self::SOURCE)->where('file_hash', $source['hash'])->orderByDesc('imports.id')->first(['imports.*']);
        $rows = [];
        $covered = [];
        foreach ($source['rows'] as $row) {
            $key = AttendanceWorkbook::key($row['name']);
            $mapping = $mappings[$row['identity']] ?? null;
            $row['issue'] ??= $keyCounts[$row['identity']] > 1 ? 'duplicate_identity' : null;
            $mapped = $row['issue'] === null ? ($roster[$mapping?->employee_id] ?? null) : null;
            $candidates = $names->get($key, collect())->values();
            if ($mapped) {
                $sameName = $names->get(AttendanceWorkbook::key($mapped['name']));
                $sourceDepartment = self::departmentKey($row['department'] ?? '');
                $distinguished = $sourceDepartment !== '' && $sourceDepartment === self::departmentKey($mapped['department'] ?? '')
                    && $sameName->filter(fn ($person) => self::departmentKey($person['department'] ?? '') === $sourceDepartment)->count() === 1;
                if ($mapping->employee_identity !== self::employeeIdentity($mapped) || ($sameName->count() > 1 && ! $distinguished)) {
                    $mapped = null;
                }
            }
            $departmentConflict = $row['department'] !== null && $candidates->count() === 1 && $candidates[0]['department'] !== null
                && self::departmentKey($row['department']) !== self::departmentKey($candidates[0]['department']);
            $suggestion = $row['issue'] === null && ! $mapping && $nameCounts[$key] === 1 && $candidates->count() === 1 && ! $departmentConflict ? $candidates[0] : null;
            $prior = $days[($mapped ?? $suggestion)['id'] ?? 0] ?? null;
            $change = self::change($prior, $row['clock_in'], $row['clock_out']);
            if (($prior?->manual_in_id && $row['clock_in'] !== null && $row['clock_in'] !== $prior->clock_in)
                || ($prior?->manual_out_id && $row['clock_out'] !== null && $row['clock_out'] !== $prior->clock_out)) {
                $change = 'manual_conflict';
            }
            $rows[$row['row']] = $row + [
                'mapped' => $mapped, 'suggestion' => $suggestion, 'candidates' => $row['issue'] ? [] : $candidates->take(20)->all(),
                'mapping_version' => $mapping?->version, 'prior_in' => $prior?->clock_in, 'prior_out' => $prior?->clock_out,
                'change' => $change,
            ];
            if ($mapped || $suggestion) {
                $covered[($mapped ?? $suggestion)['id']] = true;
            }
        }
        $token = hash_hmac('sha256', self::json([$company, $date, $source['hash'], $revision, $rows, array_values($roster), $this->corrections->version($company)]), config('app.key') ?? throw new \LogicException('App key required'));
        $sameFile = $same ? (bool) ! $same->unresolved_count : false;

        return [
            'rows' => $rows, 'token' => $token, 'revision' => $revision, 'roster' => $roster, 'mappings' => $mappings, 'days' => $days,
            'coverage_gap' => count(array_diff_key($roster, $covered)), 'same_file' => $same, 'already_applied' => $sameFile,
            'rejected' => $this->corrections->rejectedPairs($company, $date),
        ];
    }

    private static function change(?object $prior, ?string $in, ?string $out): string
    {
        if (! $prior) {
            return 'new';
        }
        $omits = ($in === null && $prior->clock_in !== null) || ($out === null && $prior->clock_out !== null);
        if (($in !== null && $prior->clock_in !== null && $in !== $prior->clock_in)
            || ($out !== null && $prior->clock_out !== null && $out !== $prior->clock_out)) {
            return 'conflict';
        }
        if ($omits) {
            return ($in !== null && $prior->clock_in === null) || ($out !== null && $prior->clock_out === null) ? 'filled_retained' : 'omitted_value';
        }

        return $in === $prior->clock_in && $out === $prior->clock_out ? 'unchanged' : 'filled';
    }

    private static function advances(string $outcome): bool
    {
        return in_array($outcome, ['new', 'filled', 'filled_retained', 'revised', 'revised_retained'], true);
    }

    public function daily(User $actor, ?string $date, array $filters): array
    {
        $this->authorize($actor);
        $company = $actor->company_id;
        $today = OrgService::today($company);
        $date ??= $today;
        $latest = $this->corrections->reports($company)->whereRaw('coalesce(report_override.active, true)')
            ->whereRaw('coalesce(report_override.attendance_date, imports.attendance_date) = ?', [$date])
            ->orderByDesc('imports.id')->first(['imports.*']);
        $query = $this->eligible($company, $date);
        $departments = (clone $query)->select(['departments.id', 'departments.name'])->whereNotNull('departments.id')->distinct()->orderBy('departments.name')->get();
        $this->search($query, $filters['q'] ?? '');
        if (isset($filters['department_id'])) {
            $query->where('employees.department_id', $filters['department_id']);
        }
        $pending = "'conflict','manual_conflict','omitted_value','reversed_combination'";
        $accepted = "'new','filled','filled_retained','revised','revised_retained','unchanged','accepted','rejected'";
        $source = DB::query()->fromSub($this->corrections->observations($company), 'observations')->where('date', $date)->where('active', true)
            ->whereNotNull('employee_id')->groupBy('employee_id')->select('employee_id')
            ->selectRaw("max(case when disposition in ($pending) then id else 0 end) as pending,
                max(case when disposition in ($accepted) then id else 0 end) as resolved,
                max(case when import_id = ? then 1 else 0 end) as covered", [$latest?->id ?? 0]);
        $query->leftJoin('attendance_days as day', fn ($join) => $join->on('day.employee_id', '=', 'employees.id')->where('day.company_id', $company)->where('day.attendance_date', $date))
            ->leftJoinSub($source, 'review', fn ($join) => $join->on('review.employee_id', '=', 'employees.id'));
        $status = "CASE WHEN review.pending > review.resolved THEN 'review'
            WHEN coalesce(review.covered, 0) = 0 AND day.manual_in_id IS NULL AND day.manual_out_id IS NULL THEN 'gap'
            WHEN day.clock_in IS NOT NULL AND day.clock_out IS NOT NULL THEN 'complete'
            WHEN day.clock_in IS NOT NULL OR day.clock_out IS NOT NULL OR coalesce(review.covered, 0) = 1 THEN 'missing' ELSE 'gap' END";
        $counts = (clone $query)->select([])->selectRaw("$status as status, count(*) as total")->groupByRaw($status)->pluck('total', 'status');
        if (isset($filters['status'])) {
            $query->whereRaw("($status) = ?", [$filters['status']]);
        }
        $rows = $query->selectRaw("$status as status")->addSelect(['day.clock_in', 'day.clock_out', 'day.id as day_id', 'day.manual_in_id', 'day.manual_out_id',
            'day.clock_in_row_id', 'day.clock_out_row_id'])
            ->orderBy('employees.first_name')->orderBy('employees.last_name')->orderBy('employees.id')->paginate(30);
        $rows->through(fn ($row) => self::employee($row) + [
            'status' => $row->status, 'clock_in' => $row->clock_in, 'clock_out' => $row->clock_out, 'day_id' => $row->day_id,
            'manual_in' => $row->manual_in_id !== null && $row->clock_in_row_id === null,
            'manual_out' => $row->manual_out_id !== null && $row->clock_out_row_id === null,
        ]);
        $unmapped = $latest ? DB::query()->fromSub($this->corrections->observations($company), 'source')
            ->where('import_id', $latest->id)->whereNull('employee_id')->whereNotIn('disposition', ['rejected', 'superseded'])->count() : 0;

        return [
            'date' => $date, 'today' => $today, 'timezone' => $this->tenant->get()?->timezone ?: config('app.timezone'),
            'last' => $latest ? ['created_at' => $latest->created_at, 'unresolved_count' => $unmapped, 'coverage_gap' => $latest->coverage_gap] : null,
            'counts' => $counts, 'departments' => $departments, 'rows' => $rows, 'state' => $this->corrections->version($company),
        ];
    }

    public function roster(User $actor, string $date, string $search): array
    {
        $this->authorize($actor, 'attendance.import.manage');
        $query = $this->eligible($actor->company_id, $date);
        $this->search($query, $search);

        return $query->orderBy('employees.first_name')->orderBy('employees.last_name')->orderBy('employees.id')
            ->paginate(30)->through(self::employee(...))->toArray();
    }

    public function imports(User $actor, ?string $date = null): array
    {
        $this->authorize($actor);

        return $this->history($actor->company_id)->when($date, fn ($query) => $query
            ->whereRaw('coalesce(report_override.attendance_date, imports.attendance_date) = ?', [$date]))
            ->orderByDesc('imports.id')->paginate(20)->toArray();
    }

    public function historyDetail(User $actor, int $batch): array
    {
        $this->authorize($actor);
        $summary = $this->history($actor->company_id)->where('imports.id', $batch)->first() ?? abort(404);

        $page = $this->historyRows($actor->company_id)
            ->where('rows.import_id', $batch)->orderByRaw("case when coalesce(placement.disposition, rows.outcome) in ('conflict','manual_conflict','unmapped','invalid_time','reversed_time','classification','duplicate_identity','duplicate_employee','omitted_value','reversed_combination') then 0 else 1 end")
            ->orderBy('rows.source_row')->paginate(35);
        $employees = $page->getCollection()->pluck('employee_id')->filter()->unique()->all();
        $open = DB::query()->fromSub($this->corrections->observations($actor->company_id), 'source')
            ->where('date', $summary->effective_date)->where('active', true)->whereIn('employee_id', $employees)
            ->get()->groupBy('employee_id')->flatMap(fn ($rows) => collect($this->corrections->pending($rows))->pluck('row_ids')->flatten())->all();
        $page->through(function ($row) use ($open) {
            if (in_array($row->disposition, AttendanceCorrections::PENDING, true) && ! in_array($row->id, $open, true)) {
                $row->disposition = 'superseded';
            }

            return self::evidence($row);
        });

        return ['summary' => $summary, 'date' => $summary->effective_date, 'groups' => json_decode($summary->groups, true), 'rows' => $page];
    }

    public function dayDetail(User $actor, int $employee, string $date): array
    {
        $this->authorize($actor);
        $company = $actor->company_id;
        $person = $this->eligible($company, $date)->where('employees.id', $employee)->first() ?? abort(404);

        return ['employee' => self::employee($person), 'date' => $date, 'state' => $this->corrections->version($company), 'effective' => $this->scoped('attendance_days', $company)->where('employee_id', $employee)
            ->where('attendance_date', $date)->first(['clock_in', 'clock_out', 'clock_in_row_id', 'clock_out_row_id']),
            'proposals' => $this->corrections->pending($this->corrections->daySources($company, $employee, $date)),
            'corrections' => $this->corrections->history($company, $employee, $date),
            'rows' => $this->historyRows($company)->whereRaw('case when placement.row_id is null then rows.employee_id else placement.employee_id end = ?', [$employee])
                ->whereRaw('coalesce(report_override.attendance_date, imports.attendance_date) = ?', [$date])
                ->orderByDesc('imports.revision')->paginate(20)->through(self::evidence(...))];
    }

    public function mappings(User $actor, string $search): array
    {
        $this->authorize($actor, 'attendance.import.manage');
        $query = DB::table('attendance_mappings as mapping')->where('mapping.company_id', $actor->company_id)
            ->join('employees', fn ($join) => $join->on('employees.id', '=', 'mapping.employee_id')->on('employees.company_id', '=', 'mapping.company_id'))
            ->select(['mapping.name', 'mapping.department', 'mapping.version', 'mapping.updated_at', 'employees.first_name', 'employees.last_name', 'employees.employee_number'])
            ->selectSub(DB::table('attendance_import_rows as source')->whereColumn('source.identity', 'mapping.identity')
                ->join('attendance_imports as report', 'report.id', '=', 'source.import_id')
                ->whereColumn('report.company_id', 'mapping.company_id')->orderByDesc('source.id')->limit(1)->select('source.import_id'), 'import_id')
            ->selectSub(DB::table('attendance_import_rows as source')->whereColumn('source.identity', 'mapping.identity')
                ->join('attendance_imports as report', 'report.id', '=', 'source.import_id')
                ->whereColumn('report.company_id', 'mapping.company_id')->orderByDesc('source.id')->limit(1)->select('source.source_row'), 'source_row');
        if ($search !== '') {
            $query->whereRaw("lower(mapping.name) LIKE ? ESCAPE '!'", [self::pattern($search)]);
        }

        return $query->orderBy('mapping.name')->orderBy('mapping.id')->paginate(30)->toArray();
    }

    private function eligible(int $company, string $date): Builder
    {
        return DB::table('employees')->where('employees.company_id', $company)->whereNull('employees.deleted_at')
            ->where(fn ($query) => $query->whereNull('employees.hire_date')->orWhere('employees.hire_date', '<=', $date))
            ->where(fn ($query) => $query->where('employees.termination_date', '>=', $date)
                ->orWhere(fn ($query) => $query->whereNull('employees.termination_date')->where('employees.employment_status', '!=', 'terminated')))
            ->leftJoin('departments', fn ($join) => $join->on('departments.id', '=', 'employees.department_id')->on('departments.company_id', '=', 'employees.company_id'))
            ->select(['employees.id', 'employees.first_name', 'employees.last_name', 'employees.employee_number', 'departments.name as department']);
    }

    private function search(Builder $query, string $search): void
    {
        if ($search !== '') {
            $pattern = self::pattern($search);
            $query->where(fn ($query) => $query->whereRaw("lower(employees.first_name || ' ' || employees.last_name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("lower(employees.employee_number) LIKE ? ESCAPE '!'", [$pattern]));
        }
    }

    private static function pattern(string $search): string
    {
        return '%'.strtr(AttendanceWorkbook::key($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private static function departmentKey(string $value): string
    {
        return preg_replace('/^\p{Nd}+\s+/u', '', AttendanceWorkbook::key($value));
    }

    private static function related(string $source, string $employee): bool
    {
        $a = AttendanceWorkbook::key($source);
        $b = AttendanceWorkbook::key($employee);
        $parts = fn ($value) => preg_split('/[^\p{L}\p{M}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY);

        if ($a === $b) {
            return true;
        }
        $sourceParts = $parts($a);
        $employeeParts = $parts($b);
        $minimum = min(count($sourceParts), count($employeeParts));

        return $minimum >= 2 && abs(count($sourceParts) - count($employeeParts)) === 1
            && array_slice($sourceParts, 0, $minimum) === array_slice($employeeParts, 0, $minimum);
    }

    private static function employee(object $employee): array
    {
        return ['id' => (int) $employee->id, 'name' => trim($employee->first_name.' '.$employee->last_name),
            'code' => $employee->employee_number, 'department' => $employee->department];
    }

    public static function employeeIdentity(array $employee): string
    {
        return hash('sha256', self::json([AttendanceWorkbook::key($employee['name']), self::departmentKey($employee['department'] ?? ''), $employee['code']]));
    }

    private function validateDate(User $actor, string $date): void
    {
        AttendanceWorkbook::check($date <= OrgService::today($actor->company_id), 'attendance_date_future');
    }

    public function assertAttendanceDate(User $actor, string $date): void
    {
        $this->validateDate($actor, $date);
    }

    public function assertEligible(int $company, int $employee, string $date, bool $lock = false): array
    {
        $person = $this->eligible($company, $date)->where('employees.id', $employee)
            ->when($lock, fn ($query) => $query->lock('for update of employees'))->first();
        AttendanceWorkbook::check((bool) $person, 'employee_ineligible');

        return self::employee($person);
    }

    public function assertEmployeeDate(?object $person, string $date): void
    {
        AttendanceWorkbook::check($person && ! $person->deleted_at
            && (! $person->hire_date || $person->hire_date <= $date)
            && ($person->termination_date ? $person->termination_date >= $date : $person->employment_status !== 'terminated'), 'employee_ineligible');
    }

    private function scoped(string $table, int $company): Builder
    {
        return DB::table($table)->where('company_id', $company);
    }

    private function history(int $company): Builder
    {
        return $this->corrections->reports($company)
            ->join('users as actor', fn ($join) => $join->on('actor.id', '=', 'imports.actor_id')->on('actor.company_id', '=', 'imports.company_id'))
            ->select(['imports.id', 'imports.attendance_date', 'revision', 'format', 'row_count', 'mapped_count', 'unresolved_count', 'coverage_gap', 'imports.created_at', 'groups', 'blank_count', 'actor.name as actor'])
            ->selectRaw('coalesce(report_override.attendance_date, imports.attendance_date) as effective_date, coalesce(report_override.active, true) as active')
            ->selectSub(DB::table('attendance_import_rows as candidate')->leftJoin('attendance_row_overrides as resolved', 'resolved.row_id', '=', 'candidate.id')
                ->whereColumn('candidate.import_id', 'imports.id')
                ->whereRaw("coalesce(resolved.disposition, candidate.outcome) not in ('new','unchanged','filled','filled_retained','revised','revised_retained','accepted','rejected','superseded')")
                ->selectRaw('count(*)'), 'remaining_unresolved_count');
    }

    private function historyRows(int $company): Builder
    {
        return DB::table('attendance_import_rows as rows')->join('attendance_imports as imports', 'imports.id', '=', 'rows.import_id')
            ->leftJoin('attendance_import_rows as original', 'original.id', '=', 'rows.original_row_id')
            ->leftJoin('attendance_row_overrides as placement', 'placement.row_id', '=', 'rows.id')
            ->leftJoin('attendance_report_overrides as report_override', 'report_override.import_id', '=', 'imports.id')
            ->where('imports.company_id', $company)
            ->select(['rows.id', 'rows.source_row', 'rows.outcome', 'revision', 'imports.created_at', 'rows.mapping_version', 'rows.prior_row_id'])
            ->selectRaw('coalesce(rows.observation, original.observation) as observation, coalesce(placement.disposition, rows.outcome) as disposition,
                case when placement.row_id is null then rows.employee_id else placement.employee_id end as employee_id');
    }

    private static function evidence(object $row): array
    {
        return ['id' => $row->id, 'row' => $row->source_row, 'revision' => $row->revision, 'created_at' => $row->created_at,
            'outcome' => $row->outcome, 'disposition' => $row->disposition, 'employee_id' => $row->employee_id,
            'mapping_version' => $row->mapping_version, 'prior_row_id' => $row->prior_row_id]
            + json_decode($row->observation, true, flags: JSON_THROW_ON_ERROR);
    }

    private function receipt(int $company, string $key, string $hash, int $batch): void
    {
        DB::table('attendance_apply_receipts')->insert(['company_id' => $company, 'request_key' => $key, 'payload_hash' => $hash, 'import_id' => $batch]);
    }

    private function result(int $company, int $batch, bool $replayed): array
    {
        return ['batch' => $this->history($company)->where('imports.id', $batch)->first(), 'replayed' => $replayed];
    }

    private function audit(User $actor, string $action, ?array $old, array $new): void
    {
        $this->audit->log($action, null, $old, $new, $actor, null, AuditVisibility::RESTRICTED)
            ?? throw new \RuntimeException('Attendance action requires an audit record.');
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
