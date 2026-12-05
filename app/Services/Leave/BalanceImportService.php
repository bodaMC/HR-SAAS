<?php

namespace App\Services\Leave;

use App\Models\BalanceImportBatch;
use App\Models\BalanceImportRow;
use App\Models\BalanceMovement;
use App\Models\CasualLeaveTracker;
use App\Models\CompensatoryBalance;
use App\Models\Employee;
use App\Models\LeaveAllocation;
use App\Models\LeaveRequest;
use App\Models\OvertimeTimeBalance;
use App\Models\PermissionMonthlyBalance;
use App\Models\SickLeaveTracker;
use App\Models\User;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BalanceImportService
{
    public function __construct(private BalancePolicyService $policies, private BalanceAccountingService $accounting, private BalanceAdjustmentService $adjustments, private AuditLogger $audit) {}

    public static function normalizeName(string $name): string
    {
        $name = strtr(mb_strtolower($name), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ـ' => '']);

        return preg_replace('/[\p{P}\p{S}\p{C}\s\x{064B}-\x{065F}]+/u', '', $name);
    }

    private function employeeSnapshot(Employee $employee): array
    {
        return ['uuid' => $employee->uuid, 'name' => trim($employee->first_name.' '.$employee->last_name), 'hire_date' => $employee->hire_date?->toDateString()];
    }

    private function candidates(int $companyId, BalanceImportRow $row, ?Collection $employees = null): Collection
    {
        return ($employees ?? Employee::where('company_id', $companyId)->get(['id', 'uuid', 'first_name', 'last_name', 'hire_date']))->filter(fn ($e) => self::normalizeName($e->first_name.' '.$e->last_name) === $row->normalized_name
            && (! $row->hire_date || $e->hire_date?->toDateString() === $row->hire_date->toDateString()))->values();
    }

    /** Folded, whitespace-separated tokens of a raw display name (keeps word boundaries the normalized form drops). */
    private static function nameTokens(string $name): array
    {
        $name = strtr(mb_strtolower($name), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ـ' => '']);
        $name = preg_replace('/[\x{064B}-\x{065F}]/u', '', $name);
        $name = preg_replace('/[\p{P}\p{S}\p{C}]+/u', ' ', $name);

        return array_values(array_unique(array_filter(preg_split('/\s+/u', $name))));
    }

    /**
     * F12: fuzzy suggestions for HR review only. They are displayed with a basis and score in the
     * catalog; they never match or auto-link a row. Exact-normalized employees are candidates.
     */
    private function suggestions(BalanceImportRow $row, Collection $employees): array
    {
        $rowTokens = self::nameTokens($row->source_name);
        $out = [];
        foreach ($employees as $e) {
            $tokens = self::nameTokens($e->first_name.' '.$e->last_name);
            $matched = array_values(array_intersect($rowTokens, $tokens));
            $union = count(array_unique(array_merge($rowTokens, $tokens)));
            $score = $union > 0 ? round(count($matched) / $union, 4) : 0;
            if ($score < 0.5 || count($matched) < 1) {
                continue;
            }
            $out[] = $this->employeeSnapshot($e) + [
                'basis' => 'fuzzy_name_tokens',
                'score' => $score,
                'matched_tokens' => $matched,
                'hire_date_match' => $row->hire_date ? ($e->hire_date?->toDateString() === $row->hire_date->toDateString()) : null,
            ];
        }
        usort($out, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['uuid'], $b['uuid']));

        return array_slice($out, 0, 5);
    }

    public function catalog(User $actor, ?int $id = null): array
    {
        $this->policies->authorize($actor, 'balances.import.manage');
        if (! $id) {
            return ['adapter' => 'normalized_opening_v1', 'misrconsult_xls_status' => 'requires_tenant_reviewed_mapping', 'profiles' => DB::table('balance_import_profiles')->where('company_id', $actor->company_id)->latest('id')->get(['id', 'name', 'mapping', 'mapping_hash']), 'batches' => BalanceImportBatch::where('company_id', $actor->company_id)->latest('id')->limit(100)->get()];
        }
        $batch = BalanceImportBatch::where('company_id', $actor->company_id)->findOrFail($id);
        $rows = BalanceImportRow::where('company_id', $actor->company_id)->where('batch_id', $id)->orderBy('id')->get();
        $employees = Employee::where('company_id', $actor->company_id)->get(['id', 'uuid', 'first_name', 'last_name', 'hire_date']);

        return ['batch' => $batch, 'rows' => $rows->map(function ($row) use ($employees, $actor) {
            $exact = $this->candidates($actor->company_id, $row, $employees)->map(fn ($e) => $this->employeeSnapshot($e) + ['basis' => 'exact_normalized', 'score' => 1.0])->all();
            $fuzzy = array_values(array_filter($this->suggestions($row, $employees), fn ($s) => collect($exact)->doesntContain('uuid', $s['uuid'])));

            return $row->toArray() + ['suggestions' => array_merge($exact, $fuzzy)];
        })];
    }

    public function stage(User $actor, array $data): BalanceImportBatch
    {
        $fields = ['annual_available', 'annual_used', 'annual_pending', 'annual_carried', 'casual_used', 'sick_allowance', 'sick_used', 'sick_settled_days', 'compensatory_minutes', 'overtime_minutes', 'regular_used_minutes'];
        $rules = ['adapter' => ['required', 'in:normalized_opening_v1'], 'as_of' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OrgService::today($actor->company_id)], 'year' => ['required', 'integer', 'between:2000,2100'],
            'covered_from' => ['required', 'date_format:Y-m-d', 'before_or_equal:as_of'], 'covered_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:covered_from'], 'mode' => ['required', 'in:opening,adjustment'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'current_values_confirmed' => ['required', 'accepted'], 'overtime_unpaid_confirmed' => ['sometimes', 'boolean'],
            'rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*' => ['array:source_name,hire_date,amounts'], 'rows.*.source_name' => ['required', 'string', 'min:2', 'max:200'],
            'rows.*.hire_date' => ['nullable', 'date_format:Y-m-d'], 'rows.*.amounts' => ['required', 'array:'.implode(',', $fields)]];
        foreach ($fields as $field) {
            $rules['rows.*.amounts.'.$field] = [in_array($field, ['annual_available', 'annual_used', 'annual_pending'], true) ? 'required' : 'sometimes', 'regex:/^-?\d{1,8}(\.\d{1,12})?$/'];
        }
        $data = validator($data, $rules)->validate();
        abort_unless(substr($data['as_of'], 0, 4) === (string) $data['year'] && substr($data['covered_from'], 0, 4) === (string) $data['year'] && substr($data['covered_to'], 0, 4) === (string) $data['year'], 422, 'The as-of date, covered-from and covered-to dates must all fall inside the import year.');

        return DB::transaction(function () use ($actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.import.manage', true);
            $normalized = [];
            $occurrences = [];
            foreach ($data['rows'] as $input) {
                $name = self::normalizeName($input['source_name']);
                abort_unless(mb_strlen($name) >= 2, 422, 'Each source employee name needs at least two characters.');
                $amounts = $input['amounts'];
                ksort($amounts);
                foreach ($amounts as $key => $value) {
                    $amounts[$key] = bcadd((string) $value, '0', 12);
                    abort_if(! in_array($key, ['annual_available', 'annual_carried'], true) && bccomp($amounts[$key], '0', 12) < 0, 422, 'Usage amounts cannot be negative. Only available and carried balances may be negative.');
                }
                if (array_intersect(['sick_allowance', 'sick_used', 'sick_settled_days'], array_keys($amounts))) {
                    abort_unless(count(array_intersect(['sick_allowance', 'sick_used', 'sick_settled_days'], array_keys($amounts))) === 3, 422, 'Sick opening values must explicitly distinguish allowance, usage and already-settled liability.');
                }
                foreach (['compensatory_minutes', 'overtime_minutes', 'regular_used_minutes'] as $minutes) {
                    abort_if(isset($amounts[$minutes]) && bccomp($amounts[$minutes], bcround($amounts[$minutes], 0), 12) !== 0, 422, 'Opening time sources use whole minutes.');
                }
                abort_if(isset($amounts['overtime_minutes']) && ! ($data['overtime_unpaid_confirmed'] ?? false), 422, 'Confirm the overtime opening contains only approved unpaid raw minutes.');
                $identity = hash('sha256', $name.'|'.($input['hire_date'] ?? ''));
                $hash = hash('sha256', json_encode([$data['mode'], $data['as_of'], $data['year'], $data['covered_from'], $data['covered_to'], $identity, $amounts], JSON_THROW_ON_ERROR));
                // Identical source rows may be different people; keep each pending for explicit identity review.
                $occurrences[$hash] = ($occurrences[$hash] ?? 0) + 1;
                if ($occurrences[$hash] > 1) {
                    $hash = hash('sha256', $hash.'|occurrence:'.$occurrences[$hash]);
                }
                $normalized[$hash] = ['source_name' => $input['source_name'], 'normalized_name' => $name, 'hire_date' => $input['hire_date'] ?? null, 'source_identity' => $identity, 'row_hash' => $hash, 'amounts' => $amounts];
            }
            ksort($normalized);
            $contentHash = hash('sha256', json_encode([$data['adapter'], $data['mode'], array_keys($normalized)], JSON_THROW_ON_ERROR));
            // UAT-02 (owner): a cancelled batch is not a reason to refuse the same file again. Re-staging after a
            // cancellation must produce a live batch, so only a batch that is still open or applied counts as a
            // duplicate of this content.
            if ($existing = BalanceImportBatch::where('company_id', $actor->company_id)->where('content_hash', $contentHash)->where('status', '!=', 'cancelled')->first()) {
                return $existing;
            }
            $batch = BalanceImportBatch::create(array_intersect_key($data, array_flip(['adapter', 'as_of', 'year', 'covered_from', 'covered_to', 'mode', 'reason'])) + ['content_hash' => $contentHash, 'created_by' => $actor->id, 'metadata' => ['contract_version' => 1, 'duplicates' => [], 'current_values_confirmed' => true, 'overtime_unpaid_confirmed' => $data['overtime_unpaid_confirmed'] ?? false]]);
            $duplicates = [];
            foreach ($normalized as $hash => $attributes) {
                // A row only blocks a new one while its batch is live; rows of a cancelled batch, and rows that were
                // themselves cancelled, are history and must not stop the corrected re-staging.
                if ($existing = BalanceImportRow::where('company_id', $actor->company_id)->where('row_hash', $hash)
                    ->whereNotIn('status', ['cancelled', 'reversed'])
                    ->whereNotIn('batch_id', BalanceImportBatch::where('company_id', $actor->company_id)->where('status', 'cancelled')->select('id'))
                    ->first()) {
                    $duplicates[] = ['row_id' => $existing->id, 'batch_id' => $existing->batch_id];

                    continue;
                }
                BalanceImportRow::create($attributes + ['batch_id' => $batch->id]);
            }
            $metadata = $batch->metadata;
            $metadata['duplicates'] = $duplicates;
            $batch->update(['metadata' => $metadata]);
            $rows = BalanceImportRow::where('company_id', $actor->company_id)->where('batch_id', $batch->id)->get();
            $employees = Employee::where('company_id', $actor->company_id)->get(['id', 'uuid', 'first_name', 'last_name', 'hire_date']);
            foreach ($rows as $row) {
                $mapping = DB::table('balance_legacy_mappings')->where('company_id', $actor->company_id)->where('source_identity', $row->source_identity)->where('is_ambiguous', false)->first();
                $candidates = $this->candidates($actor->company_id, $row, $employees);
                if ($mapping && $rows->where('source_identity', $row->source_identity)->count() === 1 && $candidates->count() === 1 && $candidates->first()->uuid === $mapping->employee_uuid) {
                    $row->update(['employee_uuid' => $mapping->employee_uuid, 'status' => 'matched', 'match_snapshot' => $this->employeeSnapshot($candidates->first()), 'match_reason' => 'Previously HR-confirmed mapping; current identity remains unambiguous.']);
                }
            }
            $this->audit->record('balance.import_staged', $batch, null, ['row_count' => $rows->count(), 'duplicate_count' => count($duplicates)], $actor, $data['reason']);

            return $batch;
        });
    }

    public function match(User $actor, int $rowId, array $data): BalanceImportRow
    {
        $data = validator($data, ['employee_uuid' => ['required_unless:skip,true', 'nullable', 'uuid'], 'confirm_employee_uuid' => ['required_with:employee_uuid', 'same:employee_uuid'], 'skip' => ['sometimes', 'boolean'], 'reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();

        return DB::transaction(function () use ($actor, $rowId, $data) {
            $actor = $this->policies->authorize($actor, 'balances.import.manage', true);
            $row = BalanceImportRow::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($rowId);
            abort_if($row->applied_at, 409);
            $before = $row->only(['status', 'employee_uuid']);
            if ($data['skip'] ?? false) {
                $row->update(['status' => 'skipped', 'employee_uuid' => null, 'match_snapshot' => null, 'match_reason' => $data['reason']]);
            } else {
                $employee = Employee::where('company_id', $actor->company_id)->where('uuid', $data['employee_uuid'])->firstOrFail();
                $row->update(['status' => 'matched', 'employee_uuid' => $employee->uuid, 'match_snapshot' => $this->employeeSnapshot($employee), 'match_reason' => $data['reason']]);
                $old = DB::table('balance_legacy_mappings')->where('company_id', $actor->company_id)->where('source_identity', $row->source_identity)->first();
                $ambiguous = ($old && ($old->is_ambiguous || $old->employee_uuid !== $employee->uuid)) || BalanceImportRow::where('company_id', $actor->company_id)->where('batch_id', $row->batch_id)->where('source_identity', $row->source_identity)->whereKeyNot($row->id)->exists();
                DB::table('balance_legacy_mappings')->updateOrInsert(['company_id' => $actor->company_id, 'source_identity' => $row->source_identity], ['employee_uuid' => $ambiguous ? null : $employee->uuid, 'is_ambiguous' => $ambiguous, 'confirmed_by' => $actor->id, 'reason' => $data['reason'], 'created_at' => $old?->created_at ?? now(), 'updated_at' => now()]);
            }
            $this->audit->record('balance.import_matched', $row, $before, $row->only(['status', 'employee_uuid']), $actor, $data['reason']);

            return $row;
        });
    }

    /**
     * UAT-02: reverse one applied row, restoring exactly the counters it wrote.
     *
     * Refused when a counter has moved since the import, because a later correction is someone else's reviewed decision
     * and this reversal must never erase it. Every reversal posts compensating movements with their own keys, so the
     * original movements stay immutable and the audit trail shows both sides.
     */
    /**
     * UAT-02 (owner): a row applied before snapshots existed is corrected only from evidence that was actually
     * recorded. The import wrote its annual postings under `import:{row}:{field}` and its sick settlement under
     * `import:{row}:sick-settled`, so those movements are the record of what to undo. Counter deltas were written with
     * their own keys and cannot be attributed to a row, so a row that moved a counter is refused here and goes to the
     * reviewed correction path instead. Nothing is reconstructed or guessed: if the ledger does not hold the evidence,
     * the reversal is refused.
     */
    private function reverseWithoutSnapshot(User $actor, BalanceImportRow $row, string $reason): array
    {
        $counters = array_intersect(['compensatory_minutes', 'overtime_minutes', 'regular_used_minutes'], array_keys($row->amounts ?? []));
        abort_if($counters !== [], 409, 'This row was applied before reversals were recorded and it moved a counter ('.implode(', ', $counters).'). Correct it through the reviewed balance correction, which keeps its own preview and history.');
        $movements = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', 'like', "import:{$row->id}:%")->get();
        abort_if($movements->isEmpty(), 409, 'No recorded posting exists for this row, so there is nothing to reverse from evidence. Correct it through the reviewed balance correction.');
        abort_if(BalanceMovement::where('company_id', $actor->company_id)->where('source_key', 'like', "import-legacy-reverse:{$row->id}:%")->exists(), 409, 'This row was already reversed.');
        $batch = BalanceImportBatch::where('company_id', $actor->company_id)->findOrFail($row->batch_id);
        $employee = Employee::where('company_id', $actor->company_id)->where('uuid', $row->employee_uuid)->firstOrFail();

        // R4 finding 5: the reversal has to move the live allocation, not only the ledger. The evidenced effects are the
        // annual postings the import itself recorded, so they are reversed through the same accounting service that made
        // them, in this transaction. Anything else - a counter, a sick settlement, a bucket the service cannot post - is
        // refused rather than approximated: an unsafe reversal is worse than none.
        $fields = ['allocated_days', 'carried_over_days', 'used_days', 'pending_days'];
        foreach ($movements as $movement) {
            $field = substr((string) $movement->source_key, strlen("import:{$row->id}:"));
            abort_unless($movement->bucket === 'annual' && in_array($field, $fields, true), 409,
                'This row posted an effect ('.($movement->bucket ?: 'unknown').':'.$field.') that cannot be reversed from evidence. Correct it through the reviewed balance correction.');
        }
        $allocation = LeaveAllocation::where('company_id', $actor->company_id)->where('employee_id', $employee->id)
            ->where('year', $batch->year)->lockForUpdate()->first();
        abort_if($allocation === null, 409, 'The annual allocation this row was applied to no longer exists, so its effect cannot be established. Correct it through the reviewed balance correction.');
        $policy = $this->policies->resolve($actor->company_id, $batch->as_of->toDateString());
        abort_if($policy === null, 409, 'No balance policy covers the batch date, so the reversal cannot post through the accounting service.');

        $metadata = ['batch_id' => $batch->id, 'row_id' => $row->id, 'reversal_of' => $row->id, 'derived_from_ledger' => true];
        foreach ($movements as $movement) {
            $field = substr((string) $movement->source_key, strlen("import:{$row->id}:"));
            $this->accounting->postAnnual($employee, $batch->year, $field, bcsub('0', (string) $movement->amount, 12),
                "import-legacy-reverse:{$row->id}:{$field}", 'import_reversal', $batch->as_of->toDateString(), $policy,
                $metadata + ['reversed_source_key' => $movement->source_key], $actor, $reason, notify: false);
        }
        $this->accounting->reconcileClosedYear($employee, $batch->year, notify: false);
        $before = $row->only(['status']);
        $row->update(['status' => 'reversed']);
        $this->audit->record('balance.import_reversed', $row, $before, ['status' => 'reversed', 'derived_from_ledger' => true], $actor, $reason);

        return ['row_id' => $row->id, 'reversed' => true, 'derived_from_ledger' => true, 'movements' => $movements->count()];
    }

    public function reverseRow(User $actor, int $rowId, string $reason): array
    {
        return DB::transaction(function () use ($actor, $rowId, $reason) {
            $actor = $this->policies->authorize($actor, 'balances.import.manage', true);
            $row = BalanceImportRow::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($rowId);
            abort_unless($row->applied_at, 409, 'Only an applied row can be reversed.');
            abort_if($row->status === 'reversed', 409, 'This row was already reversed.');
            if (! is_array($row->applied_snapshot)) {
                return $this->reverseWithoutSnapshot($actor, $row, $reason);
            }
            $batch = BalanceImportBatch::where('company_id', $actor->company_id)->findOrFail($row->batch_id);
            $employee = Employee::where('company_id', $actor->company_id)->where('uuid', $row->employee_uuid)->firstOrFail();
            $policy = $this->policies->resolve($actor->company_id, $batch->as_of->toDateString());
            $snapshot = $row->applied_snapshot;
            $metadata = ['batch_id' => $batch->id, 'row_id' => $row->id, 'reversal_of' => $row->id];

            $allocation = $this->accounting->allocation($employee, $batch->year);
            foreach (($snapshot['annual'] ?? []) as $field => $pair) {
                abort_unless(bccomp((string) $allocation->$field, (string) $pair['after'], 12) === 0, 409,
                    'The balance changed after this import. Review the later movement before reversing this row.');
            }
            foreach (($snapshot['annual'] ?? []) as $field => $pair) {
                $this->accounting->postAnnual($employee, $batch->year, $field, bcsub((string) $pair['before'], (string) $pair['after'], 12),
                    "import-reverse:{$row->id}:$field", 'import_reversal', $batch->as_of->toDateString(), $policy, $metadata, $actor, $reason, notify: false);
            }
            foreach (($snapshot['counters'] ?? []) as $counter) {
                $this->adjustments->adjust($employee, $actor, ['bucket' => $counter['bucket'], 'field' => $counter['field'],
                    'delta' => bcsub('0', (string) $counter['delta'], 12), 'year' => $batch->year, 'month' => $counter['month'],
                    'effective_date' => $batch->as_of->toDateString(), 'reason' => $reason, 'source_key' => (string) Str::uuid(), 'confirm' => true,
                    'evidence' => 'Reversal of import row '.$row->uuid, 'confirmed_unpaid' => $batch->metadata['overtime_unpaid_confirmed'] ?? false], permission: 'balances.import.manage');
            }
            if (($snapshot['sick_settlement']['amount'] ?? '0') !== '0') {
                $prior = BalanceMovement::where('company_id', $actor->company_id)->where('source_key', "import:{$row->id}:sick-settled")->first();
                if ($prior) {
                    BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy->id,
                        'source_key' => "import-reverse:{$row->id}:sick-settled", 'kind' => 'opening_sick_settlement_reversal', 'bucket' => 'sick', 'unit' => 'days',
                        'amount' => bcsub('0', (string) $prior->amount, 12), 'effective_date' => $batch->as_of->toDateString(), 'created_by' => $actor->id,
                        'reason' => $reason, 'metadata' => $metadata + ['tracker_id' => $snapshot['sick_settlement']['tracker_id'], 'year' => $batch->year]]);
                }
            }
            $this->accounting->reconcileClosedYear($employee, $batch->year, notify: false);
            $before = $row->only(['status']);
            $row->update(['status' => 'reversed']);
            $this->audit->record('balance.import_reversed', $row, $before, ['status' => 'reversed'], $actor, $reason);

            return ['row_id' => $row->id, 'employee_uuid' => $row->employee_uuid, 'status' => 'reversed'];
        });
    }

    /**
     * UAT-02: cancel a batch. A batch with applied rows is only cancelled after the caller explicitly confirms reversing
     * them, so no batch disappears while its postings stay in the balances.
     */
    public function cancelBatch(User $actor, int $batchId, array $data): array
    {
        $data = validator($data, ['reason' => ['required', 'string', 'min:5', 'max:1000'], 'reverse_applied' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($actor, $batchId, $data) {
            $actor = $this->policies->authorize($actor, 'balances.import.manage', true);
            $batch = BalanceImportBatch::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($batchId);
            if ($batch->status === 'cancelled') {
                return ['cancelled' => true, 'reversed' => []];
            }
            $applied = BalanceImportRow::where('company_id', $actor->company_id)->where('batch_id', $batchId)->whereNotNull('applied_at')->orderBy('id')->get();
            abort_if($applied->isNotEmpty() && ! ($data['reverse_applied'] ?? false), 409,
                'This batch has applied rows. Confirm reversing them before cancelling the batch.');
            $reversed = [];
            foreach ($applied as $row) {
                // R4 finding 6: a row that is already reversed is finished, not a reason to refuse the whole cancellation.
                // It keeps its history and its postings; only the rows still standing are reversed here.
                if ($row->status === 'reversed') {
                    continue;
                }
                $reversed[] = $this->reverseRow($actor, (int) $row->id, $data['reason']);
            }
            BalanceImportRow::where('company_id', $actor->company_id)->where('batch_id', $batchId)->whereNull('applied_at')->update(['status' => 'cancelled']);
            $batch->update(['status' => 'cancelled', 'metadata' => ($batch->metadata ?? []) + [
                'cancelled_reason' => $data['reason'], 'cancelled_by' => $actor->id, 'cancelled_at' => now()->toIso8601String()]]);
            $this->audit->record('balance.import_batch_cancelled', $batch, null, ['reversed_rows' => count($reversed)], $actor, $data['reason']);

            return ['cancelled' => true, 'reversed' => $reversed];
        });
    }

    public function apply(User $actor, int $batchId, array $data): array
    {
        $data = validator($data, ['row_ids' => ['required', 'array', 'min:1', 'max:500'], 'row_ids.*' => ['required', 'integer', 'distinct'], 'confirm' => ['sometimes', 'boolean'], 'replace_existing' => ['sometimes', 'boolean'], 'reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();

        return DB::transaction(function () use ($actor, $batchId, $data) {
            $actor = $this->policies->authorize($actor, 'balances.import.manage', true);
            $batch = BalanceImportBatch::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($batchId);
            $policy = $this->policies->resolve($actor->company_id, $batch->as_of->toDateString());
            abort_unless($policy, 409);
            $rows = BalanceImportRow::where('company_id', $actor->company_id)->where('batch_id', $batchId)->whereIn('id', $data['row_ids'])->orderBy('id')->lockForUpdate()->get();
            abort_unless($rows->count() === count($data['row_ids']), 404);
            $results = [];
            $seen = [];
            foreach ($rows as $row) {
                if ($row->applied_at) {
                    $results[] = ['row_id' => $row->id, 'already_applied' => true];

                    continue;
                }
                abort_unless($row->status === 'matched' && $row->employee_uuid, 422, 'Each applied row needs an explicitly confirmed employee identity.');
                abort_if(isset($seen[$row->employee_uuid]), 422, 'Two opening snapshots for the same employee need duplicate review.');
                $seen[$row->employee_uuid] = true;
                $employee = Employee::where('company_id', $actor->company_id)->where('uuid', $row->employee_uuid)->lockForUpdate()->firstOrFail();
                abort_unless($this->employeeSnapshot($employee) === $row->match_snapshot, 409, 'Employee identifiers changed after match review.');
                abort_if(BalanceImportRow::where('company_id', $actor->company_id)->where('batch_id', $batchId)->where('employee_uuid', $employee->uuid)->whereNotNull('applied_at')->whereKeyNot($row->id)->exists(), 409, 'This employee already has an applied row in this batch. Correct the existing row instead of adding a second one.');
                $priorOpening = BalanceImportRow::where('company_id', $actor->company_id)->where('employee_uuid', $employee->uuid)->whereNotNull('applied_at')
                    ->whereIn('batch_id', BalanceImportBatch::where('company_id', $actor->company_id)->where('year', $batch->year)->select('id'))->exists();
                abort_if($priorOpening && $batch->mode !== 'adjustment', 409, 'An adopted opening requires a separately reviewed adjustment import, not another opening.');
                $allocation = LeaveAllocation::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('year', $batch->year)->whereHas('leaveType', fn ($q) => $q->accountingCategory('ANNUAL'))->first();
                $existing = $allocation && (bccomp($allocation->allocated_days, '0', 12) !== 0 || bccomp($allocation->used_days, '0', 12) !== 0 || bccomp($allocation->pending_days, '0', 12) !== 0 || bccomp($allocation->carried_over_days, '0', 12) !== 0);
                if ($existing && ($data['confirm'] ?? false)) {
                    abort_unless($data['replace_existing'] ?? false, 409, 'Review and explicitly confirm replacing an existing aggregate snapshot.');
                }
                $liveRequests = LeaveRequest::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->whereYear('start_date', $batch->year)->whereIn('status', ['pending', 'approved'])->whereNotNull('balance_postings')->exists();
                abort_if($allocation && $liveRequests && (bccomp($allocation->used_days, $row->amounts['annual_used'], 12) !== 0 || bccomp($allocation->pending_days, $row->amounts['annual_pending'], 12) !== 0), 409, 'Reconcile original request postings before replacing their consumption or reservations.');
                $results[] = ['row_id' => $row->id, 'employee_uuid' => $employee->uuid, 'before' => $allocation?->remainingExact() ?? '0', 'after' => $row->amounts['annual_available'], 'existing' => $existing];
                if (! ($data['confirm'] ?? false)) {
                    continue;
                }
                app(BalanceCutoverService::class)->cover($actor, $employee, 'opening_import', $data['reason']);
                $allocation = $this->accounting->allocation($employee, $batch->year);
                $amounts = $row->amounts;
                $carried = $amounts['annual_carried'] ?? '0';
                $target = bcsub(bcsub(bcadd(bcadd($amounts['annual_available'], $amounts['annual_used'], 12), $amounts['annual_pending'], 12), $carried, 12), $allocation->converted_from_compensatory_days, 12);
                $metadata = ['batch_id' => $batch->id, 'row_id' => $row->id, 'as_of' => $batch->as_of->toDateString(), 'source_row_hash' => $row->row_hash];
                // UAT-02: what this row writes is recorded as it is written, so a reversal can restore exactly these values.
                $snapshot = ['annual' => [], 'counters' => [], 'sick_settlement' => null];
                foreach (['allocated_days' => $target, 'carried_over_days' => $carried, 'used_days' => $amounts['annual_used'], 'pending_days' => $amounts['annual_pending']] as $field => $value) {
                    $current = LeaveAllocation::whereKey($allocation->id)->firstOrFail();
                    $delta = bcsub($value, (string) $current->$field, 12);
                    $snapshot['annual'][$field] = ['before' => (string) $current->$field, 'after' => (string) $value];
                    $this->accounting->postAnnual($employee, $batch->year, $field, $delta, "import:{$row->id}:$field", $field === 'allocated_days' ? 'opening_balance' : 'opening_counter', $batch->as_of->toDateString(), $policy, $metadata, $actor, $data['reason'],
                        from: $field === 'allocated_days' ? $batch->covered_from->toDateString() : null, to: $field === 'allocated_days' ? $batch->covered_to->toDateString() : null);
                }
                $counterTargets = [];
                if (isset($amounts['casual_used'])) {
                    $counterTargets[] = ['casual', 'used_quota_days', $amounts['casual_used']];
                }
                if (isset($amounts['sick_used'])) {
                    $tracker = SickLeaveTracker::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('year', $batch->year)->first();
                    abort_if($tracker && BalanceMovement::where('company_id', $actor->company_id)->where('kind', 'sick_year_end_settlement')->where('metadata->tracker_id', $tracker->id)->exists(), 409, 'Use a reviewed sick correction for a year that already has settlement history.');
                    $counterTargets[] = ['sick', 'policy_threshold_days', $amounts['sick_allowance']];
                    $counterTargets[] = ['sick', 'used_sick_days', $amounts['sick_used']];
                }
                if (isset($amounts['regular_used_minutes'])) {
                    $counterTargets[] = ['regular', 'normal_used_hours', $amounts['regular_used_minutes']];
                }
                if (isset($amounts['compensatory_minutes'])) {
                    $comp = CompensatoryBalance::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->first();
                    $consumed = bcadd(bcadd((string) ($comp?->used_as_permission_hours ?? '0'), (string) ($comp?->converted_to_leave_hours ?? '0'), 12), (string) ($comp?->pending_permission_hours ?? '0'), 12);
                    $counterTargets[] = ['compensatory', 'total_earned_hours', bcadd($amounts['compensatory_minutes'], bcmul($consumed, '60', 12), 12)];
                }
                if (isset($amounts['overtime_minutes'])) {
                    $overtime = OvertimeTimeBalance::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->first();
                    $counterTargets[] = ['overtime', 'earned_minutes', bcadd($amounts['overtime_minutes'], (string) (($overtime?->used_minutes ?? 0) + ($overtime?->pending_minutes ?? 0)), 12)];
                }
                foreach ($counterTargets as [$bucket,$field,$targetValue]) {
                    $model = match ($bucket) {
                        'casual' => CasualLeaveTracker::class,'sick' => SickLeaveTracker::class,'regular' => PermissionMonthlyBalance::class,'compensatory' => CompensatoryBalance::class,'overtime' => OvertimeTimeBalance::class
                    };
                    $query = $model::where('company_id', $actor->company_id)->where('employee_id', $employee->id);
                    if (in_array($bucket, ['casual', 'sick', 'regular'], true)) {
                        $query->where('year', $batch->year);
                    }
                    if ($bucket === 'regular') {
                        $query->where('month', $batch->as_of->month);
                    }
                    $current = $query->first();
                    $before = (string) ($current?->$field ?? '0');
                    if (in_array($bucket, ['regular', 'compensatory'], true)) {
                        $before = bcmul($before, '60', 12);
                    }
                    $counterDelta = bcsub($targetValue, $before, 12);
                    $snapshot['counters'][] = ['bucket' => $bucket, 'field' => $field, 'delta' => $counterDelta, 'month' => $bucket === 'regular' ? $batch->as_of->month : null];
                    $this->adjustments->adjust($employee, $actor, ['bucket' => $bucket, 'field' => $field, 'delta' => $counterDelta, 'year' => $batch->year, 'month' => $batch->as_of->month,
                        'effective_date' => $batch->as_of->toDateString(), 'reason' => $data['reason'], 'source_key' => (string) Str::uuid(), 'confirm' => true, 'evidence' => 'Reviewed import row '.$row->uuid, 'confirmed_unpaid' => $batch->metadata['overtime_unpaid_confirmed'] ?? false], permission: 'balances.import.manage');
                }
                if (isset($amounts['sick_used'])) {
                    $tracker = SickLeaveTracker::where('company_id', $actor->company_id)->where('employee_id', $employee->id)->where('year', $batch->year)->firstOrFail();
                    abort_if(bccomp($amounts['sick_settled_days'], $tracker->total_penalty_deduction_days, 12) > 0, 422, 'Settled opening sick liability cannot exceed its evidenced accrued total.');
                    $settled = '0';
                    foreach (BalanceMovement::where('company_id', $actor->company_id)->where('kind', 'opening_sick_settlement')->where('metadata->tracker_id', $tracker->id)->get() as $prior) {
                        $settled = bcadd($settled, $prior->amount, 12);
                    }
                    BalanceMovement::create(['employee_id' => $employee->id, 'balance_policy_id' => $policy->id, 'source_key' => "import:{$row->id}:sick-settled", 'kind' => 'opening_sick_settlement', 'bucket' => 'sick', 'unit' => 'days', 'amount' => bcsub($amounts['sick_settled_days'], $settled, 12),
                        'effective_date' => $batch->as_of->toDateString(), 'created_by' => $actor->id, 'reason' => $data['reason'], 'metadata' => $metadata + ['tracker_id' => $tracker->id, 'year' => $batch->year]]);
                    $snapshot['sick_settlement'] = ['tracker_id' => $tracker->id, 'amount' => bcsub($amounts['sick_settled_days'], $settled, 12)];
                }
                $this->accounting->reconcileClosedYear($employee, $batch->year, notify: false);
                $row->update(['status' => 'applied', 'applied_at' => now(), 'applied_snapshot' => $snapshot]);
                $this->audit->record('balance.import_applied', $row, null, ['employee_uuid' => $employee->uuid, 'batch_id' => $batch->id], $actor, $data['reason']);
            }
            if ($data['confirm'] ?? false) {
                $pending = BalanceImportRow::where('company_id', $actor->company_id)->where('batch_id', $batchId)->whereNotIn('status', ['applied', 'skipped'])->exists();
                $batch->update(['status' => $pending ? 'partially_applied' : 'applied']);
            }

            return ['preview' => ! ($data['confirm'] ?? false), 'rows' => $results];
        });
    }
}
