<?php

namespace App\Http\Requests\Api\V1\Permissions;

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePermissionRequestRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['start_time', 'end_time'] as $field) {
            $value = $this->input($field);
            if (is_string($value) && preg_match('/^\d{2}:\d{2}$/D', $value)) {
                $this->merge([$field => $value.':00']);
            }
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->id();

        return [
            'employee_id' => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')
                    ->where('company_id', $tenantId)
                    ->whereNull('deleted_at'),
            ],
            'type' => ['required', 'string', Rule::in(['normal', 'deduction', 'compensatory', 'overtime', 'mixed'])],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1439'],
            'settlement_components' => ['nullable', 'array', 'min:1', 'max:4'],
            'settlement_components.*' => ['array:source,minutes'],
            'settlement_components.*.source' => ['required', 'distinct', 'in:regular,compensatory,overtime,deduction'],
            'settlement_components.*.minutes' => ['required', 'integer', 'min:1', 'max:1439'],
            'date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i:s'],
            'end_time' => ['required', 'date_format:H:i:s', 'after:start_time'],
            'duration_hours' => ['required', 'numeric', 'min:0.5'],
            'reason' => ['nullable', 'string', 'max:1000'],
            // Phase 4.1 correction: the project this permission belongs to, so a project step can resolve.
            'project_id' => [
                'nullable',
                'integer',
                Rule::exists('projects', 'id')->where('company_id', $tenantId),
            ],
            // Phase 4.1.B: alternative approvers chosen from the routing preview.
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
