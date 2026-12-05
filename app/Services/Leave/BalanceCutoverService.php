<?php

namespace App\Services\Leave;

use App\Models\BalanceReviewItem;
use App\Models\Employee;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Support\Facades\DB;

/**
 * D16: automatic grants and settlements run only for a tenant whose cutover has been reviewed and activated, and only for employees
 * who are covered: hired after the cutover date (ordinary grants from the hire date), or with an applied opening, or explicitly reviewed.
 * Uncovered adopted employees stay actionable review items and are never granted automatically.
 */
class BalanceCutoverService
{
    public function __construct(private BalancePolicyService $policies, private AuditLogger $audit) {}

    public function cutover(int $companyId): ?object
    {
        return DB::table('balance_cutovers')->where('company_id', $companyId)->first();
    }

    /** inactive | post_cutover_hire | covered | pending */
    public function eligibility(int $companyId, Employee $employee): string
    {
        $cut = $this->cutover($companyId);
        if (! $cut) {
            return 'inactive';
        }
        if ($employee->hire_date && $employee->hire_date->toDateString() > substr((string) $cut->cutover_date, 0, 10)) {
            return 'post_cutover_hire';
        }

        return DB::table('balance_cutover_coverage')->where('company_id', $companyId)->where('employee_id', $employee->id)->exists() ? 'covered' : 'pending';
    }

    /** First year the automatic job may grant for this employee. Earlier years belong to the reviewed opening. */
    public function firstAutomaticYear(int $companyId, Employee $employee): ?int
    {
        $cut = $this->cutover($companyId);
        if (! $cut || $this->eligibility($companyId, $employee) === 'pending') {
            return null;
        }

        return (int) substr((string) $cut->cutover_date, 0, 4);
    }

    /**
     * D16: every entry point into the automatic granting engine (the nightly job or a manually triggered
     * grant/close-year run) requires a reviewed, activated cutover and an employee whose opening is covered.
     * Manual audited corrections (adjustments, qualifications, imports) are separate and stay ungated.
     */
    public function assertEngineAllowed(Employee $employee): void
    {
        abort_unless($this->cutover($employee->company_id), 409, 'Automatic accounting requires a reviewed, activated cutover.');
        abort_if($this->eligibility($employee->company_id, $employee) === 'pending', 409, 'Opening coverage is pending for this employee; review the cutover opening first.');
    }

    public function status(User $actor): array
    {
        $actor = $this->policies->authorize($actor, 'balances.policies.manage');
        $cut = $this->cutover($actor->company_id);
        $counts = ['covered' => 0, 'post_cutover_hire' => 0, 'pending' => 0];
        $pending = [];
        if ($cut) {
            foreach (Employee::where('company_id', $actor->company_id)->orderBy('id')->get() as $employee) {
                $state = $this->eligibility($actor->company_id, $employee);
                $counts[$state]++;
                if ($state === 'pending') {
                    $pending[] = ['employee_id' => $employee->id, 'uuid' => $employee->uuid, 'name' => trim($employee->first_name.' '.$employee->last_name), 'hire_date' => $employee->hire_date?->toDateString()];
                }
            }
        }

        return ['active' => (bool) $cut, 'cutover_date' => $cut ? substr((string) $cut->cutover_date, 0, 10) : null, 'activated_at' => $cut->activated_at ?? null, 'counts' => $counts, 'pending_employees' => $pending];
    }

    /** Preview, then explicitly confirm. Activation never grants anything by itself and never needs every employee to be covered. */
    public function activate(User $actor, array $data): array
    {
        $data = validator($data, ['cutover_date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($actor, $data) {
            $actor = $this->policies->authorize($actor, 'balances.policies.manage', true);
            abort_if($this->cutover($actor->company_id), 409, 'The cutover is already active for this tenant.');
            abort_unless($this->policies->requiresPolicy($actor->company_id, $data['cutover_date']), 409, 'An effective balance policy must cover the cutover date.');
            // F10: cutover validation catches unsupported expiry values already stored on the effective policy.
            $covering = $this->policies->resolve($actor->company_id, $data['cutover_date']);
            abort_if($covering && (($covering->rules['annual_carry_expiry_months'] ?? null) !== null || ($covering->rules['compensatory_expiry_months'] ?? null) !== null), 422, __('work_policies.expiry_unsupported'));
            $adopted = Employee::where('company_id', $actor->company_id)->whereDate('hire_date', '<=', $data['cutover_date'])->count();
            $covered = DB::table('balance_cutover_coverage')->where('company_id', $actor->company_id)->count();
            // R01: activation refuses a policy that still leaves approved reference rules unset, naming each one.
            $missing = $this->policies->missingApprovedRules($covering);
            $preview = ['preview' => ! ($data['confirm'] ?? false), 'cutover_date' => $data['cutover_date'], 'adopted_employees' => $adopted,
                'covered_by_opening' => $covered, 'pending_opening' => max(0, $adopted - $covered), 'missing_approved_rules' => $missing];
            if (! ($data['confirm'] ?? false)) {
                return $preview;
            }
            abort_if($missing !== [], 422, 'The effective balance policy still needs approved reference rules before cutover: '.implode(', ', $missing).'. Review and upgrade the preset first.');
            DB::table('balance_cutovers')->insert(['company_id' => $actor->company_id, 'cutover_date' => $data['cutover_date'], 'reason' => $data['reason'], 'activated_by' => $actor->id, 'activated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record('balance.cutover_activated', $actor, null, ['cutover_date' => $data['cutover_date'], 'pending_opening' => $preview['pending_opening']], $actor, $data['reason']);

            return $preview + ['activated' => true];
        });
    }

    /** Later verified additions: mark an employee covered by an applied opening, or by an explicitly reviewed start. Never duplicates grants. */
    public function cover(User $actor, Employee $subject, string $source, ?string $reason): void
    {
        $company = $actor->company_id;
        DB::table('balance_cutover_coverage')->updateOrInsert(['company_id' => $company, 'employee_id' => $subject->id],
            ['source' => $source, 'reason' => $reason, 'decided_by' => $actor->id, 'updated_at' => now(), 'created_at' => now()]);
        BalanceReviewItem::where('company_id', $company)->where('subject_key', "cutover-pending:{$subject->id}")->where('status', 'open')
            ->update(['status' => 'resolved', 'resolved_at' => now(), 'resolved_by' => $actor->id, 'resolution_note' => "Covered by $source."]);
    }

    public function review(User $actor, Employee $subject, array $data): array
    {
        $data = validator($data, ['reason' => ['required', 'string', 'min:10', 'max:1000']])->validate();

        return DB::transaction(function () use ($actor, $subject, $data) {
            $actor = $this->policies->authorize($actor, 'balances.policies.manage', true);
            $employee = Employee::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($subject->id);
            abort_unless($this->cutover($actor->company_id), 409, 'Activate the cutover first.');
            $this->cover($actor, $employee, 'reviewed_start', $data['reason']);
            $this->audit->record('balance.cutover_employee_reviewed', $employee, null, ['source' => 'reviewed_start'], $actor, $data['reason']);

            return ['employee_id' => $employee->id, 'state' => $this->eligibility($actor->company_id, $employee)];
        });
    }

    public function raisePending(Employee $employee): void
    {
        BalanceReviewItem::raise($employee->company_id, 'cutover_opening_pending', "cutover-pending:{$employee->id}", ['employee_id' => $employee->id], $employee->id);
    }
}
