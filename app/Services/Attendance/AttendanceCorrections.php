<?php

namespace App\Services\Attendance;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\AuditVisibility;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AttendanceCorrections
{
    public const ACCEPTED = ['new', 'filled', 'filled_retained', 'revised', 'revised_retained', 'unchanged'];

    public const PENDING = ['conflict', 'manual_conflict', 'omitted_value', 'reversed_combination'];

    public function __construct(private AuditLogger $audit) {}

    public function version(int $company): array
    {
        return [
            (int) DB::table('attendance_imports')->where('company_id', $company)->max('id'),
            (int) DB::table('attendance_corrections')->where('company_id', $company)->max('id'),
        ];
    }

    public function reports(int $company): Builder
    {
        return DB::table('attendance_imports as imports')
            ->leftJoin('attendance_report_overrides as report_override', 'report_override.import_id', '=', 'imports.id')
            ->where('imports.company_id', $company);
    }

    public function observations(int $company): Builder
    {
        return $this->reports($company)->join('attendance_import_rows as rows', 'rows.import_id', '=', 'imports.id')
            ->leftJoin('attendance_row_overrides as row_override', 'row_override.row_id', '=', 'rows.id')
            ->leftJoin('attendance_import_rows as original', 'original.id', '=', 'rows.original_row_id')
            ->select(['rows.id', 'rows.import_id', 'rows.identity', 'rows.source_row', 'rows.mapping_id', 'imports.revision', 'imports.created_at',
                'row_override.after_import_id', 'row_override.correction_id', 'row_override.punches'])
            ->selectRaw('coalesce(report_override.attendance_date, imports.attendance_date) as date,
                coalesce(report_override.active, true) as active,
                case when row_override.row_id is null then rows.employee_id else row_override.employee_id end as employee_id,
                coalesce(row_override.disposition, rows.outcome) as disposition,
                coalesce(rows.observation, original.observation) as observation');
    }

    public function pending(Collection $sources): array
    {
        $rows = $sources->filter(fn ($source) => $source->active && in_array($source->disposition, self::PENDING, true))->sortByDesc('id');
        $lastAccepted = $sources->filter(fn ($source) => $source->active && (in_array($source->disposition, self::ACCEPTED, true) || $source->disposition === 'accepted'))->max('id') ?? 0;
        $newest = $rows->first();
        if (! $newest || $newest->id < $lastAccepted) {
            return [];
        }

        $key = fn ($source) => array_intersect_key($this->original($source), array_flip(['clock_in', 'clock_out', 'issue']));
        $pair = $key($newest);
        $equivalent = $rows->filter(fn ($source) => $source->id >= $lastAccepted && $key($source) === $pair);

        return [[
            'id' => (int) $newest->id, 'revision' => $newest->revision, 'outcome' => $newest->disposition,
            'clock_in' => $pair['clock_in'], 'clock_out' => $pair['clock_out'],
            'equivalent' => $equivalent->count(), 'row_ids' => $equivalent->pluck('id')->all(),
        ]];
    }

    public function daySources(int $company, int $employee, string $date): Collection
    {
        return DB::query()->fromSub($this->observations($company), 'source')
            ->where('employee_id', $employee)->where('date', $date)->orderBy('id')->get();
    }

    public function rejectedPairs(int $company, string $date): Collection
    {
        return DB::query()->fromSub($this->observations($company), 'source')
            ->join('attendance_corrections as correction', 'correction.id', '=', 'source.correction_id')
            ->where('source.date', $date)->where('source.active', true)->where('source.disposition', 'rejected')
            ->whereIn('correction.action', ['reject', 'edit', 'restore'])
            ->select(['source.employee_id', 'source.observation', 'correction.decision'])->get()->groupBy('employee_id');
    }

    public function history(int $company, int $employee, string $date): array
    {
        $ids = DB::query()->fromSub($this->observations($company), 'source')->where('source.employee_id', $employee)->where('source.date', $date)
            ->join('attendance_row_overrides as linked', 'linked.row_id', '=', 'source.id')->pluck('linked.correction_id');
        $day = DB::table('attendance_days')->where(['company_id' => $company, 'employee_id' => $employee, 'attendance_date' => $date])->first();
        $manual = array_filter([$day?->manual_in_id, $day?->manual_out_id]);
        $rows = DB::table('attendance_corrections as correction')
            ->join('users as actor', 'actor.id', '=', 'correction.actor_id')
            ->where('correction.company_id', $company)
            ->where(fn ($query) => $query->where('correction.decision->day_key', $this->dayKey($employee, $date))
                ->orWhereJsonContains('correction.decision->impact', [['employee' => $employee, 'date' => $date]])
                ->orWhereIn('correction.id', [...$ids, ...$manual]))
            ->orderByDesc('correction.id')->limit(30)->get(['correction.id', 'action', 'reason', 'decision', 'correction.created_at', 'actor.name as actor']);

        return $rows->map(function ($row) use ($employee, $date) {
            $decision = json_decode($row->decision, true, flags: JSON_THROW_ON_ERROR);
            $day = collect($decision['impact'])->first(fn ($item) => $item['employee'] === $employee && $item['date'] === $date);
            unset($row->decision);

            return (array) $row + ['impact' => $day];
        })->all();
    }

    public function preview(User $actor, array $input): array
    {
        app(AttendanceIntake::class)->authorize($actor, 'attendance.import.manage');

        return $this->review($actor, $input, false);
    }

    public function apply(User $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input) {
            $intake = app(AttendanceIntake::class);
            $intake->authorize($actor, 'attendance.import.manage', true);
            $company = $actor->company_id;
            $hash = $this->digest([$actor->id, $input]);
            $existing = DB::table('attendance_corrections')->where('company_id', $company)->where('request_key', $input['request_key'])->first();
            if ($existing) {
                AttendanceWorkbook::check(hash_equals($existing->request_hash, $hash), 'idempotency_conflict', 409);

                return ['id' => $existing->id, 'replayed' => true];
            }
            AttendanceWorkbook::check(($input['state'] ?? null) === $this->version($company), 'preview_stale', 409);
            $plan = $this->review($actor, $input, true);
            AttendanceWorkbook::check(($input['action'] === 'edit' && ! isset($input['token']))
                || hash_equals($plan['token'], $input['token'] ?? ''), 'preview_stale', 409);
            AttendanceWorkbook::check($plan['ready'], 'correction_resolution');
            $reason = trim($input['reason']);
            AttendanceWorkbook::check($reason !== '', 'correction_reason');

            $id = DB::table('attendance_corrections')->insertGetId([
                'company_id' => $company, 'actor_id' => $actor->id, 'action' => $input['action'], 'request_key' => $input['request_key'],
                'request_hash' => $hash, 'reason' => $reason, 'decision' => json_encode([
                    'input' => $this->choices($input), 'impact' => $plan['impact'],
                    'day_key' => isset($input['employee'], $input['date']) ? $this->dayKey($input['employee'], $input['date']) : null,
                    'row_changes' => $plan['row_changes'], 'report_change' => $plan['report_change'], 'mapping' => $plan['mapping'],
                ], JSON_THROW_ON_ERROR), 'created_at' => now()->toIso8601String(),
            ]);
            if ($report = $plan['report_change']) {
                DB::table('attendance_report_overrides')->updateOrInsert(['import_id' => $report['id']], [
                    'active' => $report['active'], 'attendance_date' => $report['date'], 'correction_id' => $id,
                ]);
            }
            foreach ($plan['row_changes'] as $row => $change) {
                if ($row === 0) {
                    $observation = $plan['recovered'];
                    $row = DB::table('attendance_import_rows')->insertGetId([
                        'import_id' => $input['report'], 'source_row' => $observation['source_row'], 'identity' => $observation['identity'],
                        'observation' => $observation['observation'], 'outcome' => 'classification',
                    ]);
                    foreach ($plan['impact'] as &$day) {
                        if ((int) $day['projection']['source_row_id'] === 0 && $day['projection']['source_row_id'] !== null) {
                            $day['projection']['source_row_id'] = $row;
                        }
                    }
                    unset($day);
                }
                DB::table('attendance_row_overrides')->updateOrInsert(['row_id' => $row], $change + [
                    'correction_id' => $id, 'after_import_id' => null, 'punches' => null,
                ]);
            }
            if ($plan['mapping']) {
                $mapping = $plan['mapping'];
                $identity = ['company_id' => $company, 'source_kind' => 'daily_excel', 'identity' => $mapping['identity']];
                unset($mapping['identity'], $mapping['before'], $mapping['target_name'], $mapping['prior_name']);
                DB::table('attendance_mappings')->updateOrInsert($identity, $mapping + ['updated_at' => now()->toIso8601String()]);
            }
            foreach ($plan['impact'] as $day) {
                $projection = $day['projection'];
                foreach (['manual_in_id', 'manual_out_id'] as $field) {
                    if ($projection[$field] === 0) {
                        $projection[$field] = $id;
                    }
                }
                DB::table('attendance_days')->updateOrInsert([
                    'company_id' => $company, 'employee_id' => $day['employee'], 'attendance_date' => $day['date'],
                ], $projection);
            }
            $this->audit->log('attendance.correction_applied', null, null, [
                'correction_id' => $id, 'action' => $input['action'], 'affected_days' => count($plan['impact']),
            ], $actor, $reason, AuditVisibility::RESTRICTED) ?? throw new \RuntimeException('An attendance correction requires an audit record.');

            return ['id' => $id, 'replayed' => false];
        }, 3);
    }

    private function review(User $actor, array $input, bool $lock): array
    {
        $intake = app(AttendanceIntake::class);
        $company = $actor->company_id;
        $state = $this->version($company);
        $action = $input['action'];
        AttendanceWorkbook::check($action !== 'repair' || $input['clock_in'] === null || $input['clock_out'] === null
            || $input['clock_in'] <= $input['clock_out'], 'correction_pair');
        $keys = [];
        $rowChanges = [];
        $reportChange = null;
        $recovered = null;
        $mapping = null;
        $proposals = [];
        $conflicts = [];
        $sourceSets = collect();
        $edits = [];
        $register = static function (?int $employee, string $date) use (&$keys) {
            if ($employee) {
                $keys[$date][$employee] = true;
            }
        };

        if (in_array($action, ['edit', 'restore', 'approve', 'reject'], true)) {
            $date = $input['date'];
            $employee = $input['employee'];
            $intake->assertAttendanceDate($actor, $date);
            $register($employee, $date);
            $sourceSets = $this->daySources($company, $employee, $date);
            $proposals = $this->pending($sourceSets);
            if (in_array($action, ['approve', 'reject'], true)) {
                $proposal = $proposals[0] ?? null;
                AttendanceWorkbook::check($proposal && $proposal['id'] === $input['proposal'], 'proposal_superseded', 409);
                AttendanceWorkbook::check($action !== 'approve' || $proposal['outcome'] !== 'reversed_combination', 'correction_pair');
                foreach ($sourceSets as $source) {
                    if ($source->active && in_array($source->disposition, self::PENDING, true)) {
                        $chosen = in_array($source->id, $proposal['row_ids'], true);
                        $rowChanges[$source->id] = ['employee_id' => $employee,
                            'disposition' => $source->id === $proposal['id'] && $action === 'approve' ? 'accepted' : ($action === 'reject' && $chosen ? 'rejected' : 'superseded'),
                            'after_import_id' => $state[0]];
                    }
                }
            } else {
                $field = $input['field'];
                if ($action === 'restore') {
                    $previous = DB::table('attendance_corrections')->where('company_id', $company)->where('id', $input['previous'])->value('decision');
                    abort_unless($previous, 404);
                    $impact = collect(json_decode($previous, true, flags: JSON_THROW_ON_ERROR)['impact'])
                        ->first(fn ($item) => $item['employee'] === $employee && $item['date'] === $date);
                    abort_unless($impact, 404);
                    $edits[$field] = $impact['before'][$field];
                } else {
                    $edits[$field] = $input['value'];
                }
                if (($input['pending'] ?? null) === 'reject') {
                    foreach ($sourceSets as $source) {
                        if ($source->active && in_array($source->disposition, self::PENDING, true)) {
                            $rowChanges[$source->id] = ['employee_id' => $employee, 'disposition' => 'rejected'];
                        }
                    }
                }
            }
        } else {
            $report = $this->reports($company)->where('imports.id', $input['report'])->first(['imports.*',
                DB::raw('coalesce(report_override.attendance_date, imports.attendance_date) as effective_date'),
                DB::raw('coalesce(report_override.active, true) as active')]) ?? abort(404);
            AttendanceWorkbook::check((bool) $report->active, 'report_inactive', 409);
            $date = $report->effective_date;
            $reportRows = $this->observations($company)->where('imports.id', $report->id)->orderBy('rows.id')->get();
            if (in_array($action, ['reverse', 'replace', 'move'], true)) {
                $targetDate = $action === 'move' ? $input['new_date'] : $date;
                $intake->assertAttendanceDate($actor, $targetDate);
                if ($action === 'replace') {
                    $replacement = $this->reports($company)->where('imports.id', $input['replacement'])
                        ->whereRaw('coalesce(report_override.active, true)')->whereRaw('coalesce(report_override.attendance_date, imports.attendance_date) = ?', [$date])->first(['imports.id']);
                    AttendanceWorkbook::check($replacement && (int) $replacement->id !== (int) $report->id, 'replacement_report');
                    $replacements = $this->observations($company)->where('imports.id', $replacement->id)->get()->whereNotNull('employee_id');
                    AttendanceWorkbook::check($replacements->contains(fn ($row) => in_array($row->disposition, [...self::ACCEPTED, 'accepted'], true))
                        && ! $replacements->contains(fn ($row) => in_array($row->disposition, self::PENDING, true)), 'replacement_pending');
                }
                AttendanceWorkbook::check($action !== 'move' || $targetDate !== $date, 'same_report_date');
                $reportChange = ['id' => (int) $report->id, 'date' => $targetDate, 'active' => $action === 'move'];
                foreach ($reportRows as $row) {
                    $register($row->employee_id, $date);
                    if ($action === 'move') {
                        $register($row->employee_id, $targetDate);
                    }
                }
            } elseif ($action === 'withdraw') {
                $row = $reportRows->firstWhere('source_row', $input['source_row']) ?? abort(404);
                $register($row->employee_id, $date);
                $rowChanges[$row->id] = ['employee_id' => null, 'disposition' => 'superseded'];
            } else {
                [$selected, $mapping, $recovered] = $this->mapping($actor, $input, $report, $reportRows);
                foreach ($selected as $row) {
                    $register($row->employee_id, $row->date);
                    $register($input['target'], $row->date);
                    $disposition = $action === 'historical' && ! in_array($row->disposition, [...self::ACCEPTED, 'accepted', 'unmapped'], true)
                        ? $row->disposition : 'accepted';
                    $rowChanges[$row->id] = ['employee_id' => $input['target'], 'disposition' => $disposition, 'after_import_id' => $state[0],
                        'punches' => $action === 'repair' ? json_encode(['clock_in' => $input['clock_in'], 'clock_out' => $input['clock_out']], JSON_THROW_ON_ERROR) : $row->punches ?? null];
                }
            }
            if ($keys) {
                $sourceSets = DB::query()->fromSub($this->observations($company), 'source')
                    ->whereIn('date', array_keys($keys))
                    ->where(fn ($query) => $query->whereIn('employee_id', collect($keys)->flatMap(fn ($items) => array_keys($items))->unique()->all())
                        ->orWhereIn('id', array_keys($rowChanges)))->orderBy('id')->get();
                if ($recovered) {
                    $sourceSets->push((object) $recovered);
                }
            }
        }

        $eligible = [];
        $days = collect();
        if ($keys) {
            $ids = collect($keys)->flatMap(fn ($set) => array_keys($set))->unique()->sort()->values()->all();
            $eligible = DB::table('employees')->where('company_id', $company)->whereIn('id', $ids)->orderBy('id')
                ->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
            $days = DB::table('attendance_days')->where('company_id', $company)->whereIn('attendance_date', array_keys($keys))
                ->whereIn('employee_id', $ids)->get()->keyBy(fn ($day) => $this->dayKey($day->employee_id, $day->attendance_date));
        }
        if ($mapping) {
            $intake->assertEligible($company, $input['target'], $date, $lock);
        }
        $manualIds = $days->flatMap(fn ($day) => [$day->manual_in_id, $day->manual_out_id])->filter()->unique()->all();
        $manualHistory = DB::table('attendance_corrections')->where('company_id', $company)->whereIn('id', $manualIds)->pluck('decision', 'id')
            ->map(fn ($decision) => json_decode($decision, true, flags: JSON_THROW_ON_ERROR)['impact'][0]['projection']);
        if ($action === 'approve') {
            $prior = $days[$this->dayKey($input['employee'], $input['date'])] ?? null;
            $approved = $proposals[0];
            $marks = [];
            foreach (['clock_in' => 'manual_in_id', 'clock_out' => 'manual_out_id'] as $field => $mark) {
                if ($prior?->{$mark} && $approved[$field] !== null && $approved[$field] !== $prior->{$field}) {
                    $marks['overrides_'.$mark] = $prior->{$mark};
                }
            }
            if ($marks) {
                $rowChanges[$approved['id']]['punches'] = json_encode($marks, JSON_THROW_ON_ERROR);
            }
        }

        $incoming = $sourceSets->filter(fn ($row) => (isset($rowChanges[$row->id]) && in_array($action, ['recover', 'historical', 'repair'], true))
            || ($action === 'move' && (int) $row->import_id === $reportChange['id'] && $row->employee_id));
        $baseline = $sourceSets->filter(fn ($row) => ! $incoming->contains('id', $row->id))->groupBy(fn ($row) => $this->dayKey($row->employee_id, $row->date));
        $incomingGroups = $incoming->groupBy(fn ($row) => $row->import_id.':'.($rowChanges[$row->id]['employee_id'] ?? $row->employee_id));
        foreach ($incoming as $row) {
            $to = $action === 'move' ? $reportChange['date'] : $row->date;
            $employee = $rowChanges[$row->id]['employee_id'] ?? $row->employee_id;
            $others = $baseline[$this->dayKey($employee, $to)] ?? collect();
            $already = $others->first(fn ($item) => $item->active
                && ! in_array($item->disposition, ['rejected', 'superseded', ...self::PENDING], true));
            $prior = $days[$this->dayKey($employee, $to)] ?? null;
            $observation = $action === 'repair' ? ['clock_in' => $input['clock_in'], 'clock_out' => $input['clock_out']] : $this->punches($row);
            $different = ($prior && (($observation['clock_in'] !== null && $prior->clock_in !== null && $observation['clock_in'] !== $prior->clock_in)
                || ($observation['clock_out'] !== null && $prior->clock_out !== null && $observation['clock_out'] !== $prior->clock_out)));
            $sameReport = $others->contains(fn ($item) => $item->active && (int) $item->import_id === (int) $row->import_id)
                || $incomingGroups[$row->import_id.':'.$employee]->count() > 1;
            if ($sameReport || (($already || $prior?->manual_in_id || $prior?->manual_out_id) && $different)) {
                $conflicts[] = ['employee' => (int) $employee, 'date' => $to, 'row' => $row->source_row, 'duplicate' => $sameReport];
                if (($input['resolution'] ?? null) === 'keep' || $sameReport) {
                    $rowChanges[$row->id] = ['employee_id' => $employee, 'disposition' => 'rejected'];
                } elseif ($action === 'move' && ($input['resolution'] ?? null) === 'incoming'
                    && in_array($row->disposition, [...self::ACCEPTED, 'accepted'], true)) {
                    $rowChanges[$row->id] = ['employee_id' => $employee, 'disposition' => 'accepted', 'after_import_id' => $state[0], 'punches' => $row->punches];
                }
            }
        }

        $projected = $sourceSets->map(function ($row) use ($reportChange, $rowChanges) {
            $row = clone $row;
            if ($reportChange && (int) $row->import_id === $reportChange['id']) {
                $row->date = $reportChange['date'];
                $row->active = $reportChange['active'];
            }
            if ($change = $rowChanges[$row->id] ?? null) {
                $row->employee_id = $change['employee_id'];
                $row->disposition = $change['disposition'];
                $row->after_import_id = $change['after_import_id'] ?? null;
                $row->correction_id = PHP_INT_MAX;
                $row->punches = $change['punches'] ?? null;
            }

            return $row;
        })->where('active', true)->groupBy(fn ($row) => $this->dayKey($row->employee_id, $row->date));
        $impact = [];
        foreach ($keys as $affectedDate => $employees) {
            foreach (array_keys($employees) as $employee) {
                $previous = $days[$this->dayKey($employee, $affectedDate)] ?? null;
                if ($action === 'edit') {
                    AttendanceWorkbook::check($previous?->{$input['field']} === $input['current'], 'preview_stale', 409);
                }
                $receivesSource = $projected->has($this->dayKey($employee, $affectedDate));
                if ($receivesSource || isset($input['employee'])) {
                    $intake->assertEmployeeDate($eligible[$employee] ?? null, $affectedDate);
                }
                $projection = in_array($action, ['edit', 'restore', 'reject'], true)
                    ? $this->snapshot($previous)
                    : $this->project($projected[$this->dayKey($employee, $affectedDate)] ?? collect(), $previous, $manualHistory);
                if (isset($input['employee'])) {
                    foreach ($edits as $field => $value) {
                        $this->manual($projection, $field, $value);
                    }
                }
                if ($projection['clock_in'] !== null && $projection['clock_out'] !== null && $projection['clock_out'] < $projection['clock_in']) {
                    AttendanceWorkbook::check(false, 'correction_pair');
                }
                $person = $eligible[$employee] ?? null;
                $impact[] = ['employee' => (int) $employee, 'name' => $person ? trim($person->first_name.' '.$person->last_name) : null,
                    'date' => $affectedDate, 'before' => ['clock_in' => $previous?->clock_in, 'clock_out' => $previous?->clock_out],
                    'prior_source' => [$previous?->clock_in_row_id, $previous?->clock_out_row_id, $previous?->manual_in_id, $previous?->manual_out_id],
                    'projection' => $projection];
            }
        }
        $ready = (! $conflicts || isset($input['resolution'])) && (! $proposals || ! in_array($action, ['edit', 'restore'], true) || isset($input['pending']));

        return [
            'state' => $state, 'impact' => $impact, 'proposals' => $proposals, 'conflicts' => $conflicts, 'ready' => $ready,
            'row_changes' => $rowChanges, 'report_change' => $reportChange, 'recovered' => $recovered, 'mapping' => $mapping,
            'token' => $this->digest([$company, $actor->id, $state, $this->choices($input), $impact, $rowChanges, $reportChange, $mapping]),
        ];
    }

    private function mapping(User $actor, array $input, object $report, Collection $rows): array
    {
        $intake = app(AttendanceIntake::class);
        $target = $intake->assertEligible($actor->company_id, $input['target'], $report->effective_date);
        $source = $rows->firstWhere('source_row', $input['source_row']);
        $recovered = null;
        if (! $source && $input['action'] === 'recover') {
            $group = collect(json_decode($report->groups, true, flags: JSON_THROW_ON_ERROR))->firstWhere('row', $input['source_row']);
            abort_unless($group, 404);
            $source = (object) ['id' => 0, 'source_row' => $group['row'], 'import_id' => $report->id, 'employee_id' => null,
                'date' => $report->effective_date, 'active' => true, 'disposition' => 'classification',
                'identity' => hash('sha256', json_encode([AttendanceWorkbook::key($group['name']), ''], JSON_THROW_ON_ERROR)),
                'observation' => json_encode(['name' => $group['name'], 'department' => null, 'raw_in' => '', 'raw_out' => '',
                    'clock_in' => null, 'clock_out' => null, 'issue' => 'classification'], JSON_THROW_ON_ERROR)];
            $recovered = (array) $source;
        }
        abort_unless($source, 404);
        $raw = $this->original($source);
        AttendanceWorkbook::check(trim($raw['name']) !== '', 'source_name_required');
        AttendanceWorkbook::check($input['action'] === 'repair' || ! in_array($raw['issue'], ['invalid_time', 'reversed_time'], true), 'source_time_invalid');
        $current = DB::table('attendance_mappings')->where(['company_id' => $actor->company_id,
            'source_kind' => 'daily_excel', 'identity' => $source->identity])->first();
        $priorName = $current ? DB::table('employees')->where('company_id', $actor->company_id)->where('id', $current->employee_id)
            ->selectRaw("first_name || ' ' || last_name as name")->value('name') : null;
        $mapping = [
            'identity' => $source->identity, 'name' => $raw['name'], 'department' => $raw['department'], 'employee_id' => $input['target'],
            'employee_identity' => AttendanceIntake::employeeIdentity($target), 'version' => ($current->version ?? 0) + 1,
            'before' => $current ? ['employee_id' => $current->employee_id, 'version' => $current->version] : null,
            'target_name' => $target['name'], 'prior_name' => $priorName,
        ];
        $selected = match ($input['action']) {
            'prospective' => collect(),
            'historical' => $this->observations($actor->company_id)
                ->where('rows.identity', $source->identity)->whereRaw('coalesce(report_override.active, true)')->orderBy('rows.id')->get()
                ->filter(fn ($row) => ! in_array($this->original($row)['issue'], ['invalid_time', 'reversed_time', 'duplicate_identity'], true)),
            default => collect([$source]),
        };

        return [$selected, $mapping, $recovered];
    }

    private function project(Collection $sources, ?object $old, Collection $manualHistory): array
    {
        $day = ['clock_in' => null, 'clock_out' => null, 'source_row_id' => null, 'clock_in_row_id' => null, 'clock_out_row_id' => null,
            'manual_in_id' => $old?->manual_in_id, 'manual_out_id' => $old?->manual_out_id];
        foreach ($sources->sortBy(fn ($row) => [max($row->import_id, $row->after_import_id ?? 0), $row->correction_id ?? 0, $row->id]) as $source) {
            if (! in_array($source->disposition, [...self::ACCEPTED, 'accepted'], true)) {
                continue;
            }
            $raw = $this->punches($source);
            $candidate = $day;
            $candidate['source_row_id'] = $source->id;
            foreach (['clock_in', 'clock_out'] as $field) {
                if ($raw[$field] !== null) {
                    $candidate[$field] = $raw[$field];
                    $candidate[$field.'_row_id'] = $source->id;
                }
            }
            $day = $candidate;
        }
        foreach (['clock_in' => 'manual_in_id', 'clock_out' => 'manual_out_id'] as $field => $mark) {
            if ($day[$mark]) {
                $support = $sources->firstWhere('id', $day[$field.'_row_id']);
                $override = $support ? ($this->punches($support)['overrides_'.$mark] ?? null) : null;
                if ($override !== $day[$mark]) {
                    $day[$field] = $manualHistory[$day[$mark]][$field];
                    $day[$field.'_row_id'] = null;
                }
            }
        }

        return $day;
    }

    private function manual(array &$projection, string $field, ?string $value): void
    {
        $projection[$field] = $value;
        $projection[$field.'_row_id'] = null;
        $projection[$field === 'clock_in' ? 'manual_in_id' : 'manual_out_id'] = 0;
    }

    private function snapshot(?object $day): array
    {
        return [
            'clock_in' => $day?->clock_in, 'clock_out' => $day?->clock_out,
            'source_row_id' => $day?->source_row_id, 'clock_in_row_id' => $day?->clock_in_row_id, 'clock_out_row_id' => $day?->clock_out_row_id,
            'manual_in_id' => $day?->manual_in_id, 'manual_out_id' => $day?->manual_out_id,
        ];
    }

    private function punches(object $row): array
    {
        return array_replace($this->original($row), ! empty($row->punches) ? json_decode($row->punches, true, flags: JSON_THROW_ON_ERROR) : []);
    }

    private function choices(array $input): array
    {
        $choices = array_diff_key($input, array_flip(['token', 'state', 'reason', 'request_key']));
        ksort($choices);

        return $choices;
    }

    private function original(object $row): array
    {
        return json_decode($row->observation, true, flags: JSON_THROW_ON_ERROR);
    }

    private function dayKey(?int $employee, string $date): string
    {
        return $employee.':'.$date;
    }

    private function digest(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), config('app.key'));
    }
}
