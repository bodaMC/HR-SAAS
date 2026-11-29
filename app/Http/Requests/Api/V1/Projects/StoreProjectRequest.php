<?php

namespace App\Http\Requests\Api\V1\Projects;

use App\Models\Project;
use App\Rbac\PermissionResolver;
use Illuminate\Foundation\Http\FormRequest;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return PermissionResolver::has($this->user(), 'projects.create');
    }

    /** Code uniqueness (including removed tombstones) is checked under the tenant lock in ProjectService. A project name is not unique. is_active is derived from status. */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50'],
            'client' => ['nullable', 'string', 'max:255'],
            'project_type' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['nullable', 'in:draft,active'],
            'is_active' => ['prohibited'],
            'assigned_employees' => ['prohibited'],
            'project_engineer_id' => ['prohibited'],
        ];
    }
}
