<?php

namespace App\Http\Requests\Api\V1\Leave;

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLeaveRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->id();

        return [
            'executive_leave_recording' => ['sometimes', 'boolean'],
            'special_event_date' => ['nullable', 'date_format:Y-m-d'],
            'evidence_reference' => ['nullable', 'string', 'min:3', 'max:200', 'regex:/^[\p{L}\p{N} ._\/-]+$/u'],
            'employee_id' => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')
                    ->where('company_id', $tenantId)
                    ->whereNull('deleted_at'),
            ],
            'leave_type_id' => [
                'required',
                'integer',
                Rule::exists('leave_types', 'id')
                    ->where('company_id', $tenantId)
                    ->where('is_active', true),
            ],
            'project_id' => [
                'nullable',
                'integer',
                Rule::exists('projects', 'id')
                    ->where('company_id', $tenantId)
                    ->where('is_active', true),
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'attachment_url' => ['nullable', 'string', 'max:500'],
            // Phase 4.1.B: a substitute and alternative approvers are chosen from the routing preview.
            'substitute_employee_id' => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')
                    ->where('company_id', $tenantId)
                    ->whereNull('deleted_at'),
            ],
            'alternative_approvers' => ['sometimes', 'array', 'max:10'],
            'alternative_approvers.*.step_order' => ['required', 'integer', 'min:1', 'max:20', 'distinct'],
            'alternative_approvers.*.employee_id' => [
                'required',
                'integer',
                Rule::exists('employees', 'id')
                    ->where('company_id', $tenantId)
                    ->whereNull('deleted_at'),
            ],
        ];
    }
}
