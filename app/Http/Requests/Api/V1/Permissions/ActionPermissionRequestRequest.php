<?php

namespace App\Http\Requests\Api\V1\Permissions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ActionPermissionRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'exceptional' => ['sometimes', 'boolean'],
            'step_id' => [Rule::requiredIf(fn () => $this->boolean('exceptional')), 'integer', 'min:1'],
            'comments' => ['nullable', 'string', 'max:1000'],
            'rejection_reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
