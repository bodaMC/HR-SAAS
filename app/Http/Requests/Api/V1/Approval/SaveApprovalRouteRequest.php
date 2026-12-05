<?php

namespace App\Http\Requests\Api\V1\Approval;

use App\Approval\ApprovalRequestType;
use App\Approval\ApprovalRoutingMode;
use App\Approval\ApprovalStepCondition;
use App\Approval\ApprovalStepSource;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Phase 4.1.B: saving an approval route.
 *
 * A save is only accepted with an explicit confirmation, and only with steps that can actually be resolved:
 * a position step names a position, a designated approver names an employee, a substitute only exists where a
 * substitute is allowed, and contradictory conditions are refused instead of being stored as a dead step.
 */
class SaveApprovalRouteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->id();

        return [
            'confirm' => ['required', 'accepted'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('company_id', $tenantId)->whereNull('deleted_at')],
            'classification' => ['nullable', 'string', Rule::in(ApprovalRoutingMode::CLASSIFICATIONS)],
            'source' => ['sometimes', 'string', Rule::in(['manual', 'generated'])],
            'reminders_enabled' => ['required', 'boolean'],
            'reminder_after_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'reminder_repeat_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'substitute_exempt_leave_type_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'substitute_exempt_leave_type_ids.*' => ['integer', Rule::exists('leave_types', 'id')->where('company_id', $tenantId)],
            'steps' => ['present', 'array', 'max:10'],
            'steps.*.source' => ['required', 'string', Rule::in(ApprovalStepSource::ALL)],
            'steps.*.conditions' => ['sometimes', 'array', 'max:4'],
            'steps.*.conditions.*' => ['string', Rule::in(ApprovalStepCondition::ALL)],
            'steps.*.allow_alternative' => ['sometimes', 'boolean'],
            'steps.*.position_id' => [
                'nullable', 'integer',
                Rule::exists('org_positions', 'id')->where('company_id', $tenantId),
            ],
            'steps.*.employee_id' => [
                'nullable', 'integer',
                Rule::exists('employees', 'id')->where('company_id', $tenantId)->whereNull('deleted_at'),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $type = (string) $this->route('requestType');
            $steps = (array) $this->input('steps', []);

            if (! ApprovalRequestType::isKnown($type)) {
                $validator->errors()->add('steps', __('approvals.request_type_unknown'));

                return;
            }

            if ($type === ApprovalRequestType::EXECUTIVE_LEAVE && $steps !== []) {
                $validator->errors()->add('steps', __('approvals.executive_leave_has_no_steps'));
            }

            if ($type !== ApprovalRequestType::EXECUTIVE_LEAVE && $steps === []) {
                $validator->errors()->add('steps', __('approvals.steps_required'));
            }

            foreach ($steps as $index => $step) {
                $source = (string) ($step['source'] ?? '');

                if ($source === ApprovalStepSource::EXECUTIVE_POSITION && empty($step['position_id'])) {
                    $validator->errors()->add("steps.{$index}.position_id", __('approvals.position_required'));
                }

                if ($source === ApprovalStepSource::DESIGNATED_APPROVER && empty($step['employee_id'])) {
                    $validator->errors()->add("steps.{$index}.employee_id", __('approvals.employee_required'));
                }

                if ($source === ApprovalStepSource::SUBSTITUTE && $type !== ApprovalRequestType::LEAVE) {
                    $validator->errors()->add("steps.{$index}.source", __('approvals.substitute_not_allowed'));
                }

                $conditions = (array) ($step['conditions'] ?? [ApprovalStepCondition::ALWAYS]);
                if ($conditions === [] || ! ApprovalStepCondition::isConsistent($conditions)) {
                    $validator->errors()->add("steps.{$index}.conditions", __('approvals.conditions_invalid'));
                }
            }
        });
    }
}
