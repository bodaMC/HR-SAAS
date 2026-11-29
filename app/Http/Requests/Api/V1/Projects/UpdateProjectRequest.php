<?php

namespace App\Http\Requests\Api\V1\Projects;

use App\Models\Project;
use App\Rbac\PermissionResolver;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectRequest extends FormRequest
{
    /** Coarse gate only; the exact edit.any / edit.managed decision runs under the lock in ProjectService. */
    public function authorize(): bool
    {
        return PermissionResolver::has($this->user(), 'projects.edit.any') || PermissionResolver::has($this->user(), 'projects.edit.managed');
    }

    public function rules(): array
    {
        $code = Project::withoutGlobalScopes()->where('company_id', $this->user()->company_id)->whereKey((int) $this->route('project'))->value('code');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'code' => ['sometimes', 'required', 'in:'.($code ?? '')],
            'client' => ['nullable', 'string', 'max:255'],
            'project_type' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'status' => ['prohibited'],
            'is_active' => ['prohibited'],
            'project_engineer_id' => ['prohibited'],
        ];
    }
}
