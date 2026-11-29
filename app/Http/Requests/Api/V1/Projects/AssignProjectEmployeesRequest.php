<?php

namespace App\Http\Requests\Api\V1\Projects;

use App\Rbac\PermissionResolver;
use Illuminate\Foundation\Http\FormRequest;

/** Legacy endpoint: authorization only. The body is not processed; the endpoint answers 409 with a pointer to the effective-dated API. */
class AssignProjectEmployeesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $u = $this->user();

        return PermissionResolver::has($u, 'projects.members.manage.any') || PermissionResolver::has($u, 'projects.members.manage.managed') || PermissionResolver::has($u, 'projects.members.manage.department');
    }

    public function rules(): array
    {
        return [];
    }
}
