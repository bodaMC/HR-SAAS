<?php

namespace App\WorkPolicies;

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\BalanceReviewItem;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PermissionRequest;
use App\Models\PolicyPreset;
use App\Models\User;
use App\Organization\OrgService;
use App\Rbac\PermissionResolver;
use App\Services\Audit\AuditLogger;
use App\Services\Leave\BalanceAccountingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class BalancePolicyService
{
    public function __construct(private AuditLogger $audit) {}

    public function authorize(User $actor, string $permission, bool $lock = false): User
    {
        if ($lock) {
            Company::withoutGlobalScopes()->whereKey($actor->company_id)->lockForUpdate()->firstOrFail();
        }
        $fresh = User::withoutGlobalScopes()->findOrFail($actor->id);
        PermissionResolver::flush();
        abort_unless($fresh->is_active && ! $fresh->isSuperAdmin() && ! $fresh->trashed()
            && $fresh->company_id === $actor->company_id && app(TenantContext::class)->id() === $fresh->company_id
            && PermissionResolver::has($fresh, $permission), 403);

        return $fresh;
    }

    public function catalog(User $actor): array
    {
        $this->authorize($actor, 'balances.policies.view');

        return ['today' => OrgService::today($actor->company_id), 'templates' => config('balance_presets.templates'), 'version' => config('balance_presets.version'),
            'presets' => PolicyPreset::where('company_id', $actor->company_id)->orderBy('id')->get(),
            'versions' => BalancePolicy::where('company_id', $actor->company_id)->orderByDesc('effective_from')->get(),
            'open_decisions' => config('balance_presets.open_decisions'), 'existing_policy_references' => config('balance_presets.existing_policy_references')];
    }

    public function rules(array $rules): array
    {
        // Backward compatibility: payloads and stored rules written before this tenant rule existed mean "no extra non-earning statuses".
        if (! array_key_exists('entitlement_non_earning_statuses', $rules)) {
            $rules['entitlement_non_earning_statuses'] = [];
        }
        $known = array_keys(config('balance_presets.templates.general.rules'));
        $schema = ['rules' => ['required', 'array:'.implode(',', $known)]];
        foreach ($known as $key) {
            $schema['rules.'.$key] = ['present'];
        }
        foreach (['annual_first_year_days', 'annual_standard_days', 'annual_qualified_days', 'casual_cap_days', 'sick_annual_days'] as $key) {
            $schema['rules.'.$key] = ['required', 'numeric', 'min:0', 'max:365'];
        }
        foreach (['sick_excess_factor', 'compensatory_credit_factor', 'ordinary_absence_factor'] as $key) {
            $schema['rules.'.$key] = ['required', 'numeric', 'min:0', 'max:10'];
        }
        foreach (['qualification_age_years' => [1, 120], 'qualification_insurance_years' => [0, 80], 'annual_saturday_threshold_workdays' => [1, 365], 'early_service_months' => [0, 120], 'regular_minutes' => [0, 14400], 'other_permission_min_minutes' => [1, 1440]] as $key => [$min, $max]) {
            $schema['rules.'.$key] = ['required', 'integer', 'min:'.$min, 'max:'.$max];
        }
        $schema['rules.annual_carry_limit_days'] = ['nullable', 'numeric', 'min:0', 'max:12000'];
        // R4 finding 4: the approved conversion ratio has to be settable through this supported path, not only by writing
        // the row by hand. Optional and validated: a tenant that does not set it keeps the scheduled-workday behaviour.
        $schema['rules.compensatory_conversion_minutes'] = ['nullable', 'integer', 'min:1', 'max:1440'];
        // F10: expiry values are accepted nowhere downstream (carryover and worked-time crediting would halt), so
        // they are rejected here at save/activation time instead; unlimited (null) stays the only supported value.
        foreach (['annual_carry_expiry_months', 'compensatory_expiry_months'] as $key) {
            $schema['rules.'.$key] = ['present', function ($attribute, $value, $fail) {
                if ($value !== null) {
                    $fail(__('work_policies.expiry_unsupported'));
                }
            }];
        }
        foreach (['early_service_mode', 'holiday_adjacency_mode', 'insufficient_annual_mode', 'casual_cap_mode', 'ramadan_mode'] as $key) {
            $schema['rules.'.$key] = ['required', Rule::in(['disabled', 'warning', 'strict'])];
        }
        foreach (['medical_permission_enabled', 'notify_manual_adjustments', 'notify_imports', 'import_schema_confirmed'] as $key) {
            $schema['rules.'.$key] = ['required', 'boolean'];
        }
        $schema['rules.entitlement_non_earning_statuses'] = ['present', 'array', 'max:2'];
        $schema['rules.entitlement_non_earning_statuses.*'] = ['distinct', Rule::in(['on_leave', 'suspended'])];
        foreach (['eligible_payment_bases' => ['monthly', 'hourly'], 'permission_source_order' => ['regular', 'compensatory', 'overtime', 'deduction'], 'admin_deduction_units' => ['days', 'minutes'], 'reward_units' => ['currency', 'days', 'minutes']] as $key => $allowed) {
            $schema['rules.'.$key] = ['required', 'array', 'min:1', 'max:10'];
            $schema['rules.'.$key.'.*'] = ['distinct', Rule::in($allowed)];
        }
        $schema = array_replace($schema, [
            'rules.annual_grant_strategy' => ['required', Rule::in(['calendar_segments'])],
            'rules.qualification_date_basis' => ['nullable', Rule::in(['explicit_qualification_date'])],
            'rules.early_service_date_basis' => ['nullable', Rule::in(['requested_date', 'submitted_date'])],
            'rules.sick_grant_timing' => ['nullable', Rule::in(['calendar_segments', 'annual_prorated'])],
            'rules.sick_settlement_order' => ['nullable', Rule::in(['before_carryover'])],
            'rules.special_day_basis' => ['nullable', Rule::in(['working', 'calendar'])],
            'rules.overtime_minutes_basis' => ['nullable', Rule::in(['approved_unpaid_raw_minutes'])],
            'rules.mixed_component_rule' => ['nullable', Rule::in(['per_source_minimum'])],
            'rules.special_grants' => ['present', 'array', 'max:100'], 'rules.special_grants.*' => ['integer', 'min:0', 'max:365'],
            'rules.regular_durations' => ['required', 'array', 'min:1'], 'rules.regular_durations.*' => ['integer', 'min:1', 'max:1440'],
            'rules.annual_excluded_weekdays' => ['present', 'array'], 'rules.annual_excluded_weekdays.*' => ['integer', 'min:0', 'max:6'],
            'rules.permission_rates' => ['required', 'array:regular,compensatory,overtime,deduction'],
            'rules.ramadan_windows' => ['present', 'array', 'max:20'], 'rules.ramadan_windows.*' => ['array:from,to'],
            'rules.ramadan_windows.*.from' => ['required', 'date_format:Y-m-d'], 'rules.ramadan_windows.*.to' => ['required', 'date_format:Y-m-d', 'after_or_equal:rules.ramadan_windows.*.from'],
            'rules.notify_admin_awards' => ['nullable', 'boolean'],
        ]);
        foreach (['regular', 'compensatory', 'overtime', 'deduction'] as $source) {
            $schema['rules.permission_rates.'.$source] = ['required', 'numeric', 'gt:0', 'max:10'];
        }
        Validator::make(['rules' => $rules], $schema)->validate();
        foreach (['medical_permission_enabled', 'notify_manual_adjustments', 'notify_imports'] as $unsupported) {
            abort_if((bool) $rules[$unsupported], 422, 'This implementation preserves disabled independent medical permission and silent manual/import changes.');
        }

        return $rules;
    }

    /** Remove a selectable template without changing any applied policy snapshot. */
    public function removePreset(User $actor, int $id, array $data): array
    {
        $data = Validator::make($data, ['confirm' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'preview_fingerprint' => ['required_if:confirm,true', 'string']])->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $actor = $this->authorize($actor, 'balances.policies.manage', true);
            $preset = PolicyPreset::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($id);
            $versions = BalancePolicy::where('company_id', $actor->company_id)->where('policy_preset_id', $id)->count();
            $fingerprint = hash('sha256', json_encode([$preset->toArray(), $versions], JSON_THROW_ON_ERROR));
            $result = ['action' => $versions ? 'archive' : 'delete', 'policy_versions' => $versions,
                'balances_changed' => false, 'preview_fingerprint' => $fingerprint];
            if (! ($data['confirm'] ?? false)) {
                return $result + ['preview' => true];
            }
            abort_unless(hash_equals($fingerprint, $data['preview_fingerprint']), 409);
            $before = $preset->toArray();
            $this->audit->record('balance_preset.'.$result['action'], $preset, $before,
                ['is_active' => false, 'policy_versions' => $versions], $actor, $data['reason']);
            if ($versions) {
                $preset->update(['is_active' => false]);
            } else {
                $preset->delete();
            }

            return $result + ['preview' => false];
        });
    }

    /** A version stored before the default-empty non-earning rule existed is the same version when that rule is empty. */
    private function sameHash(?string $stored, array $rules, string $hash): bool
    {
        if ($stored === $hash) {
            return true;
        }
        if (($rules['entitlement_non_earning_statuses'] ?? []) !== []) {
            return false;
        }
        unset($rules['entitlement_non_earning_statuses']);
        ksort($rules);

        return $stored === hash('sha256', json_encode($rules, JSON_THROW_ON_ERROR));
    }

    public function savePreset(User $actor, ?int $id, array $data): PolicyPreset
    {
        $data = Validator::make($data, ['key' => [$id ? 'sometimes' : 'required', 'string', 'regex:/^[a-z0-9_-]{1,80}$/'],
            'name' => [$id ? 'sometimes' : 'required', 'string', 'max:255'], 'name_ar' => ['nullable', 'string', 'max:255'],
            'template_key' => ['nullable', Rule::in(array_keys(config('balance_presets.templates')))],
            'duplicate_id' => ['nullable', 'integer'], 'rules' => ['sometimes', 'array'], 'is_active' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $actor = $this->authorize($actor, 'balances.policies.manage', true);
            $preset = $id ? PolicyPreset::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($id) : new PolicyPreset;
            $before = $preset->exists ? $preset->toArray() : null;
            if (! $preset->exists) {
                $key = $data['template_key'] ?? 'general';
                $template = config('balance_presets.templates.'.$key);
                $source = isset($data['duplicate_id']) ? PolicyPreset::where('company_id', $actor->company_id)->findOrFail($data['duplicate_id']) : null;
                $key = $source?->template_key ?? $key;
                $template = config('balance_presets.templates.'.$key);
                $rules = $source?->rules ?? $template['rules'];
                $preset->fill(['key' => $data['key'], 'name' => $data['name'], 'name_ar' => $data['name_ar'] ?? null,
                    'template_key' => $key, 'template_version' => $source?->template_version ?? ($template['version'] ?? config('balance_presets.version')),
                    'base_rules' => $source?->base_rules ?? $template['rules'], 'rules' => $rules, 'created_by' => $actor->id]);
            }
            abort_if(isset($data['key']) && PolicyPreset::where('company_id', $actor->company_id)->where('key', $data['key'])->when($preset->exists, fn ($q) => $q->where('id', '!=', $preset->id))->exists(), 409);
            $preset->fill(array_intersect_key($data, array_flip(['key', 'name', 'name_ar', 'is_active'])));
            $preset->rules = $this->rules(array_replace($preset->rules, $data['rules'] ?? []));
            $preset->save();
            $this->audit->record('balance_preset.saved', $preset, $before, $preset->toArray(), $actor);

            return $preset;
        });
    }

    public function upgrade(User $actor, int $id, bool $apply): array
    {
        return DB::transaction(function () use ($actor, $id, $apply) {
            $actor = $this->authorize($actor, 'balances.policies.manage', true);
            $preset = PolicyPreset::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($id);
            $template = config('balance_presets.templates.'.$preset->template_key);
            abort_unless($template, 409);
            $merged = $preset->rules;
            $changed = $conflicts = [];
            foreach ($template['rules'] as $key => $value) {
                if (! array_key_exists($key, $merged) || (self::same($merged[$key], $preset->base_rules[$key] ?? null) && ! self::same($merged[$key], $value))) {
                    $changed[$key] = ['before' => $merged[$key] ?? null, 'after' => $value];
                    $merged[$key] = $value;
                } elseif (! self::same($merged[$key], $value) && ! self::same($value, $preset->base_rules[$key] ?? null)) {
                    $conflicts[] = $key;
                }
            }
            if ($apply) {
                $before = $preset->toArray();
                $preset->update(['rules' => $this->rules($merged), 'base_rules' => $template['rules'], 'template_version' => $template['version'] ?? config('balance_presets.version')]);
                $this->audit->record('balance_preset.upgraded', $preset, $before, $preset->toArray(), $actor);
            }

            return ['changes' => $changed, 'preserved_conflicts' => $conflicts, 'applied' => $apply];
        });
    }

    /** C5: order-insensitive, type-stable comparison for map rules so reordering is not a customization. */
    private static function same(mixed $a, mixed $b): bool
    {
        $normalize = function ($value) use (&$normalize) {
            if (! is_array($value)) {
                return is_numeric($value) && ! is_string($value) ? (string) $value : $value;
            }
            $value = array_map($normalize, $value);
            if (array_is_list($value)) {
                return $value;
            }
            ksort($value);

            return $value;
        };

        return json_encode($normalize($a)) === json_encode($normalize($b));
    }

    /** Everything that still points at one policy snapshot. Used to keep historical references intact (C2-C4). */
    /**
     * R01: the reference rules the owner has already decided. A tenant activating cutover on a policy that still
     * leaves one of these unset would silently refuse ordinary sick/special/mixed journeys later, so activation
     * names them instead. Official calendar dates and the cutover date are separate readiness inputs.
     */
    public const MANDATORY_APPROVED_RULES = ['sick_grant_timing', 'sick_settlement_order', 'special_day_basis', 'mixed_component_rule', 'overtime_minutes_basis'];

    /** @return string[] */
    public function missingApprovedRules(?BalancePolicy $policy): array
    {
        if (! $policy) {
            return ['balance_policy'];
        }
        $rules = $policy->rules;
        $missing = [];
        foreach (self::MANDATORY_APPROVED_RULES as $key) {
            if (($rules[$key] ?? null) === null || ($rules[$key] ?? '') === '') {
                $missing[] = $key;
            }
        }
        if ((int) ($rules['regular_minutes'] ?? 0) <= 0) {
            $missing[] = 'regular_minutes';
        }
        if ((int) ($rules['other_permission_min_minutes'] ?? 0) <= 0) {
            $missing[] = 'other_permission_min_minutes';
        }
        if (($rules['regular_durations'] ?? []) === []) {
            $missing[] = 'regular_durations';
        }

        return $missing;
    }

    public function attachments(BalancePolicy $policy): array
    {
        $company = $policy->company_id;

        return [
            'leave_requests' => LeaveRequest::where('company_id', $company)->where('balance_policy_id', $policy->id)->count(),
            'permission_requests' => PermissionRequest::where('company_id', $company)->where('balance_policy_id', $policy->id)->count(),
            'pending_requests' => LeaveRequest::where('company_id', $company)->where('balance_policy_id', $policy->id)->where('status', 'pending')->count()
                + PermissionRequest::where('company_id', $company)->where('balance_policy_id', $policy->id)->where('status', 'pending')->count(),
            'movements' => BalanceMovement::where('company_id', $company)->where('balance_policy_id', $policy->id)->count(),
            // R02: an imported opening balance is a balance fact that may carry no policy attribution at all, so it is
            // counted by the span it covers rather than by balance_policy_id. It is history this correction affects.
            'opening_balances' => BalanceMovement::where('company_id', $company)->where('kind', 'opening_balance')
                ->where(fn ($q) => $q->whereNull('covered_from')->orWhere('covered_from', '<=', $policy->effective_to?->toDateString() ?? '2100-12-31'))
                ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>=', $policy->effective_from->toDateString()))->count(),
            'end_service_records' => BalanceMovement::where('company_id', $company)->whereIn('kind', ['end_service_marker', 'end_service_settlement'])
                ->where(fn ($q) => $q->whereNull('covered_from')->orWhere('covered_from', '<=', $policy->effective_to?->toDateString() ?? '2100-12-31'))
                ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>=', $policy->effective_from->toDateString()))->count(),
        ];
    }

    public function resolve(int $companyId, string $date): ?BalancePolicy
    {
        return BalancePolicy::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('cancelled_at')
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))->first();
    }

    /**
     * R04: every policy version whose effective span overlaps the window, oldest first. A missed entitlement run
     * must account for the version that governed each span, not only the one in force on the as-of date.
     */
    public function effectiveVersions(int $companyId, string $from, string $to): Collection
    {
        return BalancePolicy::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('cancelled_at')
            ->where('effective_from', '<=', $to)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->orderBy('effective_from')->orderBy('id')->get();
    }

    public function coversYear(int $companyId, int $year): bool
    {
        return BalancePolicy::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('cancelled_at')->where('effective_from', '<=', "$year-12-31")
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', "$year-01-01"))->exists();
    }

    public function requiresPolicy(int $companyId, string $date): bool
    {
        return BalancePolicy::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('cancelled_at')->where('effective_from', '<=', $date)->exists();
    }

    public function apply(User $actor, int $presetId, array $data): array
    {
        $data = Validator::make($data, ['effective_from' => ['required', 'date_format:Y-m-d'], 'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['sometimes', 'boolean'], 'retrospective' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($actor, $presetId, $data) {
            $actor = $this->authorize($actor, 'balances.policies.manage', true);
            $preset = PolicyPreset::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($presetId);
            abort_unless($preset->is_active, 409);
            if ($data['effective_from'] < OrgService::today($actor->company_id)) {
                abort_unless(($data['retrospective'] ?? false) && PermissionResolver::has($actor, 'requests.correct'), 403,
                    'A historical effective date requires explicit retrospective confirmation and request correction permission.');
            }
            $rules = $this->rules($preset->rules);
            if ($this->resolve($actor->company_id, $data['effective_from'])?->rules['ramadan_windows'] !== $rules['ramadan_windows']) {
                foreach ($rules['ramadan_windows'] as $window) {
                    abort_if(PermissionRequest::where('company_id', $actor->company_id)->where('status', 'pending')->whereBetween('date', [max($data['effective_from'], $window['from']), min($data['effective_to'] ?? '2100-12-31', $window['to'])])->exists(), 409, 'Resolve pending permissions affected by corrected Ramadan dates before activating the version.');
                }
            }
            ksort($rules);
            $hash = hash('sha256', json_encode($rules, JSON_THROW_ON_ERROR));
            $same = BalancePolicy::where('company_id', $actor->company_id)->whereNull('cancelled_at')->where('effective_from', $data['effective_from'])->first();
            if ($same && $this->sameHash($same->rules_hash, $rules, $hash) && $same->effective_to?->toDateString() === ($data['effective_to'] ?? null)) {
                return ['policy' => $same, 'unchanged' => true];
            }
            abort_if($same, 409, 'Correct the existing version explicitly instead of overwriting its snapshot.');
            $next = BalancePolicy::where('company_id', $actor->company_id)->whereNull('cancelled_at')->where('effective_from', '>', $data['effective_from'])->orderBy('effective_from')->first();
            if ($next) {
                abort_unless(isset($data['effective_to']) && $data['effective_to'] < $next->effective_from->toDateString(), 422, 'A bounded historical version must end before the existing successor.');
            }
            $previous = $this->resolve($actor->company_id, $data['effective_from']);
            $impact = ['leave_requests' => LeaveRequest::where('company_id', $actor->company_id)->whereBetween('start_date', [$data['effective_from'], $data['effective_to'] ?? '2100-12-31'])->count(),
                'permission_requests' => PermissionRequest::where('company_id', $actor->company_id)->whereBetween('date', [$data['effective_from'], $data['effective_to'] ?? '2100-12-31'])->count()];
            if (! ($data['confirm'] ?? false)) {
                return ['preview' => true, 'rules' => $rules, 'impact' => $impact, 'previous_policy_id' => $previous?->id];
            }
            $previousTo = $previous?->effective_to?->toDateString();
            if ($previous) {
                $previous->update(['effective_to' => CarbonImmutable::parse($data['effective_from'])->subDay()->toDateString()]);
            }
            $policy = BalancePolicy::create(['policy_preset_id' => $preset->id, 'effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null,
                'rules' => $rules, 'rules_hash' => $hash, 'preset_version' => $preset->template_version,
                'previous_policy_id' => $previous?->id, 'previous_effective_to' => $previousTo, 'created_by' => $actor->id, 'reason' => $data['reason']]);
            foreach ($rules['special_grants'] as $event => $days) {
                if ($days > 0) {
                    LeaveType::firstOrCreate(['company_id' => $actor->company_id, 'special_event_key' => $event], ['name' => str_replace('_', ' ', ucfirst($event)), 'code' => 'SPECIAL_'.strtoupper(substr(hash('sha256', $event), 0, 12)), 'is_paid' => true, 'deducts_from_annual_balance' => false, 'is_active' => true]);
                }
            }
            $this->audit->record('balance_policy.applied', $policy, null, $policy->toArray() + ['impact' => $impact], $actor, $data['reason']);

            return ['policy' => $policy, 'unchanged' => false];
        });
    }

    public function correct(User $actor, int $id, array $data): array
    {
        $data = Validator::make($data, ['preset_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['sometimes', 'boolean'], 'retrospective' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $actor = $this->authorize($actor, 'balances.policies.manage', true);
            $old = BalancePolicy::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($id);
            if ($old->effective_from->toDateString() < OrgService::today($actor->company_id)) {
                abort_unless(($data['retrospective'] ?? false) && PermissionResolver::has($actor, 'requests.correct'), 403);
            }
            $preset = PolicyPreset::where('company_id', $actor->company_id)->findOrFail($data['preset_id']);
            abort_unless($preset->is_active, 409);
            $rules = $this->rules($preset->rules);
            ksort($rules);
            $hash = hash('sha256', json_encode($rules, JSON_THROW_ON_ERROR));
            if (! $old->cancelled_at && $this->sameHash($old->rules_hash, $rules, $hash)) {
                return ['policy' => $old, 'unchanged' => true];
            }
            if ($old->cancelled_at) {
                $replacement = BalancePolicy::where('company_id', $actor->company_id)->whereNull('cancelled_at')->where('previous_policy_id', $id)->where('effective_from', $old->effective_from)->first();
                abort_unless($replacement && $replacement->rules_hash === $hash, 409);

                return ['policy' => $replacement, 'unchanged' => true];
            }
            foreach ($rules['ramadan_windows'] as $window) {
                abort_if(PermissionRequest::where('company_id', $actor->company_id)->where('status', 'pending')->whereBetween('date', [max($old->effective_from->toDateString(), $window['from']), min($old->effective_to?->toDateString() ?? '2100-12-31', $window['to'])])->exists(), 409, 'Resolve affected pending permissions before correction.');
            }
            $impact = $this->attachments($old);
            $historical = $impact['movements'] + $impact['leave_requests'] + $impact['permission_requests']
                + $impact['opening_balances'] + $impact['end_service_records'] > 0;
            if ($historical) {
                // Only changes with an exact compensating reconciliation may be activated over existing history.
                $changed = array_keys(array_filter(self::HISTORICAL_RULES, fn ($key) => ! self::same($old->rules[$key] ?? null, $rules[$key] ?? null), ARRAY_FILTER_USE_KEY));
                abort_if($changed !== [], 409, 'This correction changes rules whose historical effect has no exact compensating reconciliation: '.implode(', ', $changed).'. Apply a new version from a future date instead.');
            }
            $activate = function (bool $confirm) use ($old, $preset, $rules, $hash, $actor, $data) {
                $old->update(['cancelled_at' => now()]);
                $replacement = BalancePolicy::create(['policy_preset_id' => $preset->id, 'effective_from' => $old->effective_from, 'effective_to' => $old->effective_to, 'rules' => $rules, 'rules_hash' => $hash, 'preset_version' => $preset->template_version,
                    'previous_policy_id' => $old->id, 'previous_effective_to' => $old->effective_to, 'created_by' => $actor->id, 'reason' => $data['reason']]);

                return [$replacement, $this->reconcileCorrection($old, $actor, $confirm, $data['reason'])];
            };
            if (! ($data['confirm'] ?? false)) {
                // Simulate the whole correction, including its compensating postings, then roll it back.
                DB::beginTransaction();
                try {
                    [, $report] = $activate(false);
                } finally {
                    DB::rollBack();
                    $old->refresh();
                }

                return ['preview' => true, 'impact' => $impact, 'previous_policy_id' => $old->id, 'rules' => $rules, 'historical_records_preserved' => true,
                    'reconciliation' => $report, 'reconciliation_required' => $historical, 'can_activate' => $report['blocked'] === [] && $impact['pending_requests'] === 0];
            }
            // Pending reservations were validated under the old snapshot. They are decided or cancelled through the audited workflow first.
            abort_if($impact['pending_requests'] > 0, 409, 'Decide or cancel pending requests attached to this version before activating its correction.');
            [$replacement, $report] = $activate(true);
            // Nothing is activated if reconciliation cannot complete: any block aborts and rolls the whole transaction back.
            abort_if($report['blocked'] !== [], 409, 'Reconciliation is blocked: '.implode(', ', $report['blocked']));
            foreach ($rules['special_grants'] as $event => $days) {
                if ($days > 0) {
                    LeaveType::firstOrCreate(['company_id' => $actor->company_id, 'special_event_key' => $event], ['name' => str_replace('_', ' ', ucfirst($event)), 'code' => 'SPECIAL_'.strtoupper(substr(hash('sha256', $event), 0, 12)), 'is_paid' => true, 'deducts_from_annual_balance' => false, 'is_active' => true]);
                }
            }
            $this->audit->record('balance_policy.corrected', $replacement, ['previous_policy_id' => $old->id], $replacement->toArray() + ['impact' => $impact, 'reconciliation' => $report], $actor, $data['reason']);

            return ['policy' => $replacement, 'unchanged' => false, 'balance_reconciliation_required' => false, 'reconciliation' => $report];
        });
    }

    /** Rules whose change alters already-posted balances. Annual entitlement rates are reconciled exactly; these are not. */
    private const HISTORICAL_RULES = ['sick_annual_days' => 1, 'sick_excess_factor' => 1, 'sick_grant_timing' => 1, 'sick_settlement_order' => 1, 'compensatory_credit_factor' => 1,
        'compensatory_expiry_months' => 1, 'ordinary_absence_factor' => 1, 'annual_carry_limit_days' => 1, 'annual_carry_expiry_months' => 1, 'regular_minutes' => 1,
        'permission_rates' => 1, 'overtime_minutes_basis' => 1, 'annual_grant_strategy' => 1];

    /**
     * Post (or preview) exact compensating annual-rate adjustments for every employee-year granted under the corrected version.
     * Uses the existing idempotent reconciliation, so original grants, requests and postings are never rewritten.
     */
    private function reconcileCorrection(BalancePolicy $old, User $actor, bool $confirm, string $reason): array
    {
        $today = OrgService::today($old->company_id);
        $pairs = [];
        $blocked = [];
        foreach (BalanceMovement::where('company_id', $old->company_id)->where('balance_policy_id', $old->id)->whereIn('kind', ['annual_grant', 'policy_rate_adjustment', 'qualification_adjustment'])->get(['employee_id', 'effective_date', 'metadata']) as $movement) {
            $pairs[$movement->employee_id.':'.($movement->metadata['year'] ?? $movement->effective_date->year)] = [$movement->employee_id, (int) ($movement->metadata['year'] ?? $movement->effective_date->year)];
        }
        // R02: imported opening balances can exist with no grant and no rate attribution. They are ownership history
        // this correction touches, so they are enumerated and, when their rate basis cannot be reconciled exactly,
        // they block activation instead of being silently absent from the impact.
        foreach (BalanceMovement::where('company_id', $old->company_id)->where('kind', 'opening_balance')
            ->where(fn ($q) => $q->whereNull('covered_from')->orWhere('covered_from', '<=', $old->effective_to?->toDateString() ?? '2100-12-31'))
            ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>=', $old->effective_from->toDateString()))
            ->get(['employee_id', 'effective_date', 'metadata', 'balance_policy_id']) as $opening) {
            $year = (int) ($opening->metadata['year'] ?? $opening->effective_date->year);
            $pairs[$opening->employee_id.':'.$year] = [$opening->employee_id, $year];
            $granted = BalanceMovement::where('company_id', $old->company_id)->where('employee_id', $opening->employee_id)
                ->where('kind', 'annual_grant')->where('metadata->year', $year)->exists();
            if (! $granted || $opening->balance_policy_id !== $old->id) {
                $blocked[] = 'opening_entitlement_rate_requires_review';
            }
        }
        ksort($pairs);
        $accounting = app(BalanceAccountingService::class);
        $rows = 0;
        foreach ($pairs as [$employeeId, $year]) {
            if ($year > (int) substr($today, 0, 4)) {
                continue;
            }
            $result = $accounting->reconcileRates(Employee::where('company_id', $old->company_id)->findOrFail($employeeId), $year < (int) substr($today, 0, 4) ? "$year-12-31" : $today, $confirm, $actor, $reason);
            $rows += count($result['rows']);
            $blocked = array_merge($blocked, $result['blocked']);
        }

        return ['employee_years' => count($pairs), 'adjustments' => $rows, 'blocked' => array_values(array_unique($blocked))];
    }

    /**
     * R03: advance grants, allocations and their adjustments can reach past a policy end with no request behind
     * them. They are enumerated here and reconciled through the existing exact compensating adjustments.
     *
     * V6 (V5-04): imported opening history carries no evidenced rate, so its post-end effect cannot be established.
     * It is never adjusted and never reported as reconciled: every affected employee-year raises a mandatory,
     * persistent review item that only a structured outcome closes. Ending the version itself stays available, and
     * history with an evidenced rate still reconciles exactly.
     */
    private function reconcileAdvances(BalancePolicy $policy, string $effectiveTo, User $actor, string $reason, bool $confirm): array
    {
        $pairs = [];
        foreach (BalanceMovement::where('company_id', $policy->company_id)->where('balance_policy_id', $policy->id)
            ->whereIn('kind', ['annual_grant', 'policy_rate_adjustment', 'qualification_adjustment'])
            ->where('covered_to', '>', $effectiveTo)->get(['employee_id', 'effective_date', 'metadata']) as $movement) {
            $year = (int) ($movement->metadata['year'] ?? $movement->effective_date->year);
            $pairs[$movement->employee_id.':'.$year] = [$movement->employee_id, $year];
        }
        ksort($pairs);
        // Opening history this version covers whose days the new end cuts into: imported, so its rate is unknown.
        $imported = [];
        foreach (BalanceMovement::where('company_id', $policy->company_id)->where('kind', 'opening_balance')
            ->where('covered_from', '<=', $effectiveTo)->where('covered_to', '>', $effectiveTo)
            ->where('covered_from', '<=', $policy->effective_to?->toDateString() ?? '9999-12-31')
            ->where('covered_to', '>=', $policy->effective_from->toDateString())
            ->get(['id', 'employee_id', 'covered_from', 'covered_to', 'amount', 'metadata', 'leave_allocation_id']) as $opening) {
            $year = (int) ($opening->metadata['year'] ?? substr((string) $opening->covered_from, 0, 4));
            $key = $opening->employee_id.':'.$year;
            $imported[$key] ??= ['employee_id' => $opening->employee_id, 'year' => $year, 'opening_movement_ids' => [],
                'imported_days' => '0', 'covered_from' => $opening->covered_from?->toDateString(), 'covered_to' => $opening->covered_to?->toDateString(),
                'allocation_id' => $opening->leave_allocation_id];
            $imported[$key]['opening_movement_ids'][] = $opening->id;
            $imported[$key]['imported_days'] = bcadd($imported[$key]['imported_days'], (string) $opening->amount, 12);
        }
        ksort($imported);
        $accounting = app(BalanceAccountingService::class);
        $rows = 0;
        $blocked = [];
        $review = [];
        $unattributed = [];
        foreach ($pairs as $key => [$employeeId, $year]) {
            $employee = Employee::where('company_id', $policy->company_id)->findOrFail($employeeId);
            // The advance covers the whole year, so the whole uncovered remainder is quantified here, not only the
            // days up to today; a successor version keeps its own spans, so only genuinely uncovered days adjust.
            // The read-only pass first: an opening whose rate belongs to another version cannot be quantified, and
            // that must become a review item rather than a refusal to end the version.
            $inspect = $accounting->reconcileRates($employee, "$year-12-31", false);
            $blocked = array_merge($blocked, array_values(array_diff($inspect['blocked'], ['opening_entitlement_rate_requires_review'])));
            if (in_array('opening_entitlement_rate_requires_review', $inspect['blocked'], true)) {
                $unattributed[$key] = true;
                $review[$key] = ($imported[$key] ?? ['employee_id' => $employeeId, 'year' => $year, 'opening_movement_ids' => [], 'imported_days' => '0'])
                    + ['policy_id' => $policy->id, 'reason' => 'opening_entitlement_rate_unattributed'];
                $review[$key]['affected_from'] = CarbonImmutable::parse($effectiveTo)->addDay()->toDateString();
                $review[$key]['affected_to'] = "$year-12-31";
                $review[$key]['bucket'] = 'annual';

                continue;
            }
            if ($inspect['rows'] !== []) {
                $result = $accounting->reconcileRates($employee, "$year-12-31", $confirm, $actor, $reason);
                $rows += count($result['rows']);
                $blocked = array_merge($blocked, array_values(array_diff($result['blocked'], ['opening_entitlement_rate_requires_review'])));
            }
            if (isset($imported[$key])) {
                $review[$key] = $imported[$key] + ['policy_id' => $policy->id, 'reason' => 'imported_opening_days_unquantified',
                    'affected_from' => CarbonImmutable::parse($effectiveTo)->addDay()->toDateString(), 'affected_to' => "$year-12-31", 'bucket' => 'annual'];
            }
        }
        // Opening-only history: no evidenced grant exists at all, so nothing is reconciled and nothing is guessed.
        foreach ($imported as $key => $detail) {
            if (isset($pairs[$key])) {
                continue;
            }
            $review[$key] = $detail + ['policy_id' => $policy->id, 'reason' => 'opening_only_history',
                'affected_from' => CarbonImmutable::parse($effectiveTo)->addDay()->toDateString(), 'affected_to' => "$year-12-31", 'bucket' => 'annual'];
        }
        ksort($review);
        $items = [];
        if ($confirm) {
            foreach ($review as $key => $detail) {
                // The high-water mark is what a later "adjusted" outcome must post beyond: an older adjustment cannot close it.
                $detail['movement_high_water'] = (int) BalanceMovement::where('company_id', $policy->company_id)->max('id');
                $items[] = BalanceReviewItem::raise($policy->company_id, 'policy_end_opening_history_review',
                    "policy-end-opening:{$policy->id}:{$key}", $detail, (int) $detail['employee_id'], (int) $detail['year'], $policy->id)->id;
            }
        }

        return ['employee_years' => count($pairs) + count(array_diff_key($imported, $pairs)), 'adjustments' => $rows,
            'blocked' => array_values(array_unique($blocked)), 'reconciled_employee_years' => count($pairs) - count($unattributed),
            'review_required' => array_values($review), 'review_items' => $items];
    }

    public function end(User $actor, int $id, array $data): array
    {
        $data = Validator::make($data, ['effective_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.OrgService::today($actor->company_id)], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['sometimes', 'boolean'], 'acknowledge_coverage_gap' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $actor = $this->authorize($actor, 'balances.policies.manage', true);
            $policy = BalancePolicy::where('company_id', $actor->company_id)->whereNull('cancelled_at')->lockForUpdate()->findOrFail($id);
            abort_unless($data['effective_to'] >= $policy->effective_from->toDateString() && (! $policy->effective_to || $data['effective_to'] <= $policy->effective_to->toDateString()), 422);
            $impact = ['leave_requests' => LeaveRequest::where('balance_policy_id', $id)->where('end_date', '>', $data['effective_to'])->where('status', 'pending')->count(),
                'permission_requests' => PermissionRequest::where('balance_policy_id', $id)->where('date', '>', $data['effective_to'])->where('status', 'pending')->count()];
            // C3: approved future requests keep their original snapshot; they are reported, not rewritten or ignored.
            $approved = ['leave_requests' => LeaveRequest::where('company_id', $actor->company_id)->where('balance_policy_id', $id)->where('end_date', '>', $data['effective_to'])->where('status', 'approved')->count(),
                'permission_requests' => PermissionRequest::where('company_id', $actor->company_id)->where('balance_policy_id', $id)->where('date', '>', $data['effective_to'])->where('status', 'approved')->count()];
            $nextDay = CarbonImmutable::parse($data['effective_to'])->addDay()->toDateString();
            $endsEarlier = ! $policy->effective_to || $data['effective_to'] < $policy->effective_to->toDateString();
            $gap = $endsEarlier && ! BalancePolicy::where('company_id', $actor->company_id)->whereNull('cancelled_at')->where('id', '!=', $id)->where('effective_from', '<=', $nextDay)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $nextDay))->exists();
            if (! ($data['confirm'] ?? false)) {
                // R03: an advance grant that reaches past the new end is quantified in the preview, using the same
                // reconciler that would compensate it. The simulated end is rolled back, so preview writes nothing.
                DB::beginTransaction();
                try {
                    $policy->update(['effective_to' => $data['effective_to']]);
                    $advance = $this->reconcileAdvances($policy->fresh(), $data['effective_to'], $actor, $data['reason'], false);
                } finally {
                    DB::rollBack();
                    $policy->refresh();
                }

                return ['preview' => true, 'impact' => $impact, 'approved_after_end' => $approved, 'coverage_gap' => $gap, 'effective_to' => $data['effective_to'],
                    'advance_reconciliation' => $advance, 'review_required' => $advance['review_required'],
                    'balance_reconciliation_required' => $advance['adjustments'] > 0 || array_sum($approved) > 0 || $advance['review_required'] !== []];
            }
            abort_if(array_sum($impact) > 0, 409, 'Resolve future pending requests before ending their policy.');
            abort_if($gap && ! ($data['acknowledge_coverage_gap'] ?? false), 409, 'Ending this version leaves dates without a balance policy. Apply a successor first or acknowledge the coverage gap.');
            $before = $policy->toArray();
            $policy->update(['effective_to' => $data['effective_to']]);
            // R03: compensation for advances that now reach past the end is posted in the same transaction. A block
            // aborts the whole end, so the version never ends with an unquantified advance.
            $advance = $this->reconcileAdvances($policy->fresh(), $data['effective_to'], $actor, $data['reason'], true);
            abort_if($advance['blocked'] !== [], 409, 'Reconcile advance history before ending this version: '.implode(', ', $advance['blocked']).'.');
            $item = array_sum($approved) > 0 ? BalanceReviewItem::raise($actor->company_id, 'policy_end_approved_after', "policy-end:{$policy->id}:{$data['effective_to']}", ['approved_after_end' => $approved, 'coverage_gap' => $gap], null, null, $policy->id) : null;
            $this->audit->record('balance_policy.ended', $policy, $before, $policy->toArray() + ['coverage_gap' => $gap, 'approved_after_end' => $approved, 'advance_reconciliation' => $advance, 'reconciliation_item_id' => $item?->id], $actor, $data['reason']);

            return ['policy' => $policy, 'coverage_gap' => $gap,
                'balance_reconciliation_required' => $item !== null || $advance['adjustments'] > 0 || $advance['review_required'] !== [],
                'advance_reconciliation' => $advance, 'review_required' => $advance['review_required'], 'review_item_ids' => $advance['review_items'],
                'reconciliation_item_id' => $item?->id];
        });
    }

    public function cancel(User $actor, int $id, string $reason): void
    {
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();
        DB::transaction(function () use ($actor, $id, $reason) {
            $actor = $this->authorize($actor, 'balances.policies.manage', true);
            $policy = BalancePolicy::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($id);
            abort_unless(! $policy->cancelled_at && $policy->effective_from->toDateString() > OrgService::today($actor->company_id), 409);
            abort_if(BalancePolicy::where('company_id', $actor->company_id)->whereNull('cancelled_at')->where('effective_from', '>', $policy->effective_from)->exists(), 409);
            // C4: a version that already owns requests, reservations or movements is history; correct it instead of cancelling it.
            $attached = $this->attachments($policy);
            abort_if(array_sum($attached) > 0, 409, 'This version already has attached requests or balance history. Correct it instead of cancelling it.');
            $policy->update(['cancelled_at' => now()]);
            if ($policy->previous_policy_id) {
                $previous = BalancePolicy::where('company_id', $actor->company_id)->findOrFail($policy->previous_policy_id);
                $previous->update(['effective_to' => $policy->previous_effective_to, 'cancelled_at' => $previous->effective_from->isSameDay($policy->effective_from) ? null : $previous->cancelled_at]);
            }
            $this->audit->record('balance_policy.cancelled', $policy, null, $policy->toArray(), $actor, $reason);
        });
    }
}
